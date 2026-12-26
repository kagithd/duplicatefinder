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

test('folder draft collects distinct hash groups across pages and saves only an explicit non-executable revision', async () => {
    const calls = []
    const hash = n => String(n).repeat(64)
    const member = (id, owner, folder, name, candidateHash) => ({ id, candidateHash,
        indexOwner: owner, indexPath: `/${owner}/files/${folder}/${name}`, owner, accessUser: owner,
        path: `/${owner}/files/${folder}/${name}`, nodeId: id + 100, storageId: `home::${owner}`,
        etag: `etag-${id}`, size: 42, mtime: 10, availability: 'available', integrity: 'not_checked', hashStatus: 'indexed_unverified' })
    const first = member(1, 'alice', 'SofortUpload', 'a.jpg', hash('a'))
    const firstKeep = member(2, 'bob', 'handy', 'a.jpg', hash('a'))
    const second = member(3, 'alice', 'SofortUpload', 'b.jpg', hash('b'))
    const secondKeep = member(4, 'bob', 'handy', 'b.jpg', hash('b'))
    const page = (source, kept, nextCursor) => ({ items: [{ fileId: source.nodeId, path: source.indexPath,
        size: source.size, indexStatus: 'indexed', appRef: source.id, sourceObserved: source,
        peerStatus: 'indexed_page_complete', peers: [{ ...kept, sameFileId: false }] }], nextCursor })
    const pages = [page(first, firstKeep, 101), page(second, secondKeep, null)]
    pages[0].items[0].peers.push({ ...firstKeep, id: 5, indexPath: '/bob/files/handy/alias.jpg', sameFileId: false })
    const sfc = compiler.parseComponent(fs.readFileSync('src/components/ReviewFolderInventory.vue', 'utf8'))
    const code = babel.transformSync(sfc.script.content, { babelrc: false, configFile: false,
        plugins: ['@babel/plugin-transform-modules-commonjs'] }).code
    const mod = { exports: {} }
    new Function('require', 'module', 'exports', code)(name => {
        if (name === '@nextcloud/router') return { generateUrl: value => value }
        if (name === '@nextcloud/axios') return {
            get: async (url, options) => {
                calls.push(['GET', url, options.params])
                return { data: pages[options.params.cursor === 0 ? 0 : 1] }
            },
            post: async (url, body) => {
                calls.push(['POST', url, body])
                return { data: { batchId: 'a'.repeat(32), revision: 1, folder: body.payload.folder,
                    preferredFolders: body.payload.preferredFolders, navigation: body.payload.navigation,
                    pairs: body.payload.pairs.map(pair => ({
                        sourceRef: pair.sourceRef, keepRef: pair.keepRef, source: pair.expectedSource, kept: pair.expectedKeep,
                    })), creator: 'admin', createdAt: 1, recordSha256: hash('c'), executable: false } }
            },
        }
        return require(name)
    }, mod, mod.exports)
    const component = mod.exports.default
    Object.assign(component, compiler.compileToFunctions(sfc.template.content))
    const vm = new Vue({ ...component, methods: { ...component.methods, t: (_, text) => text } }).$mount()
    document.body.append(vm.$el)
    vm.folder = '/alice/files/SofortUpload'; vm.preferredFolder = '/bob/files/handy'
    vm.start(); await tick()
    assert.equal(vm.preferredPairs().length, 1)
    await vm.collectFolder(); await tick()
    assert.equal(vm.selectedPairs.length, 2)
    assert.equal(vm.collectScanned, 2)
    assert.equal(vm.collectEligible, 2)
    assert.equal(vm.collectUnresolved, 0)
    assert.equal(vm.collectEnd, true)
    assert.equal(vm.selectedPairs[0].expectedKeep.sameFileId, undefined)
    let checkMembers = null
    vm.$on('add-byte-checks', members => { checkMembers = members })
    vm.$el.querySelector('[data-folder-draft-check]').click()
    assert.deepEqual(checkMembers.map(member => member.id), [1, 2, 3, 4])
    vm.$el.querySelector('[data-save-folder-batch]').click(); await tick()
    const posts = calls.filter(call => call[0] === 'POST')
    assert.equal(posts.length, 1)
    assert.equal(posts[0][1], '/apps/duplicatefinder/api/review/folder-batches')
    assert.deepEqual(posts[0][2].payload.pairs.map(pair => [pair.sourceRef, pair.keepRef]), [[1, 2], [3, 4]])
    assert.equal(JSON.stringify(posts[0][2].payload.preferredFolders), JSON.stringify(['/bob/files/handy']))
    assert.equal(vm.batchRecord.executable, false)
    assert.equal(vm.batchRecord.navigation.listingEnd, true)
    assert.equal(vm.$el.querySelectorAll('[data-saved-folder-pair]').length, 2)
    let preparedPair = null
    vm.$on('prepare-pair', pair => { preparedPair = pair })
    vm.$el.querySelector('[data-prepare-saved-pair]').click()
    assert.deepEqual(JSON.parse(JSON.stringify(preparedPair)), { sourceRef: 1, keepRef: 2,
        fileId: first.nodeId, path: first.indexPath })
    assert.equal(vm.$el.querySelector('[data-save-folder-batch]').disabled, true)
    vm.resetCollect(vm.collectScope)
    vm.selectedPairs = Array.from({ length: 99 }, (_, index) => ({ sourceRef: 1000 + index,
        expectedSource: { ...first, nodeId: 1000 + index }, expectedKeep: firstKeep }))
    vm.draftFolder = vm.activeFolder; vm.draftPreferredFolder = vm.preferredFolder; vm.batchSaved = false
    await vm.collectFolder(); await tick()
    assert.equal(vm.selectedPairs.length, 100)
    assert.equal(vm.collectLimit, true)
    assert.equal(vm.collectCursor, 101)
    vm.batchSaved = true; vm.discardBatch()
    assert.equal(vm.collectCursor, 101)
    await vm.collectFolder(); await tick()
    assert.equal(vm.selectedPairs.length, 1)
    assert.equal(vm.selectedPairs[0].sourceRef, 3)
    assert.equal(vm.collectEnd, true)
    vm.discardBatch(); await tick()
    vm.batchRecord = { ...vm.batchRecord, navigation: { nextFileId: 101, filesExamined: 1,
        preferredCandidates: 1, withoutPreferredCandidate: 0, listingEnd: false } }
    await tick()
    vm.$el.querySelector('[data-continue-folder]').click(); await tick()
    assert.equal(vm.collectCursor, 101)
    assert.equal(vm.collectScanned, 1)
    assert.equal(calls.filter(call => call[0] === 'GET').at(-1)[2].cursor, 101)
    vm.$destroy(); vm.$el.remove()
})
