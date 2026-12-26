const assert = require('node:assert/strict')
const { test } = require('node:test')
const fs = require('node:fs')
const { JSDOM } = require('jsdom')
const compiler = require('vue-template-compiler')
const babel = require('@babel/core')
const dom = new JSDOM('<html><body></body></html>')
global.window = dom.window; global.document = dom.window.document; global.navigator = dom.window.navigator
const Vue = require('vue/dist/vue.common.js')
Vue.config.productionTip = false; Vue.config.devtools = false
const tick = async () => { await Promise.resolve(); await Vue.nextTick(); await Promise.resolve(); await Vue.nextTick() }

test('folder page stays read-only and shows cross-user copies without interpreting aliases as copies', async () => {
    const calls = []
    const pages = [
        { items: [{ fileId: 7, owner: 'alice', path: '/alice/files/SofortUpload/<img>.jpg', size: 12, indexStatus: 'indexed', appRef: 4,
            sourceObserved: { id: 4, indexPath: '/alice/files/SofortUpload/<img>.jpg', nodeId: 7, availability: 'available' },
            peerStatus: 'indexed_page_complete', peers: [
                { id: 5, indexOwner: 'bob', indexPath: '/bob/files/handy/<script>.jpg', nodeId: 8, sameFileId: false, availability: 'available' },
                { id: 6, indexOwner: 'alice', indexPath: '/alice/files/shared/<img>.jpg', nodeId: 7, sameFileId: true, availability: 'available' },
            ] }], nextCursor: 7 },
        { items: [{ fileId: 9, owner: 'alice', path: '/alice/files/SofortUpload/unique.jpg', size: 3,
            indexStatus: 'missing', appRef: null, peerStatus: 'not_checked', peers: [] }], nextCursor: null },
    ]
    const sfc = compiler.parseComponent(fs.readFileSync('src/components/ReviewFolderInventory.vue', 'utf8'))
    const code = babel.transformSync(sfc.script.content, { babelrc: false, configFile: false,
        plugins: ['@babel/plugin-transform-modules-commonjs'] }).code
    const mod = { exports: {} }
    new Function('require', 'module', 'exports', code)(name => {
        if (name === '@nextcloud/router') return { generateUrl: value => value }
        if (name === '@nextcloud/axios') return { get: async (url, options) => {
            calls.push([url, options.params]); return { data: pages[calls.length - 1] }
        } }
        return require(name)
    }, mod, mod.exports)
    const component = mod.exports.default
    Object.assign(component, compiler.compileToFunctions(sfc.template.content))
    const vm = new Vue({ ...component, methods: { ...component.methods, t: (_, text) => text } }).$mount()
    document.body.append(vm.$el)
    assert.equal(calls.length, 0)
    vm.folder = '/alice/files/SofortUpload'; vm.preferredFolder = '/bob/files/handy'
    vm.start(); await tick()
    assert.equal(calls[0][0], '/apps/duplicatefinder/api/review/folder-inventory')
    assert.deepEqual(calls[0][1], { owner: 'alice', folder: '/alice/files/SofortUpload', cursor: 0, pageSize: 10 })
    assert.equal(vm.independentPeers(vm.items[0]).length, 1)
    assert.equal(vm.preferred(vm.items[0].peers[0]), true)
    assert.deepEqual(vm.preferredCheckMembers().map(member => member.id), [4, 5])
    assert.equal(vm.$el.querySelector('img,script'), null)
    let opened = null
    vm.$on('open-reference', value => { opened = value })
    let prepared = null
    vm.$on('prepare-pair', value => { prepared = value })
    let checks = null
    vm.$on('add-byte-checks', value => { checks = value })
    vm.$el.querySelector('[data-folder-batch-check]').click()
    assert.deepEqual(checks.map(member => member.id), [4, 5])
    vm.$el.querySelector('[data-prepare-pair]').click()
    assert.deepEqual(prepared, { sourceRef: 4, keepRef: 5, fileId: 7, path: '/alice/files/SofortUpload/<img>.jpg' })
    vm.$el.querySelector('[data-folder-file] > button').click()
    assert.equal(opened, 4)
    await vm.load(7); await tick()
    assert.equal(calls[1][1].cursor, 7)
    assert.match(vm.$el.textContent, /Keep this file/)
    assert.equal(vm.$el.querySelector('[data-folder-file] button'), null)
    vm.$destroy(); vm.$el.remove()
})
