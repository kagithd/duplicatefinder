const assert = require('node:assert/strict')
const { test } = require('node:test')
const fs = require('node:fs')
const { JSDOM } = require('jsdom')
const compiler = require('vue-template-compiler')
const babel = require('@babel/core')
const dom = new JSDOM('<!doctype html><html><body></body></html>')
global.window = dom.window; global.document = dom.window.document; global.navigator = dom.window.navigator
const Vue = require('vue/dist/vue.common.js')
Vue.config.productionTip = false; Vue.config.devtools = false
const tick = async () => { await Promise.resolve(); await Vue.nextTick(); await Promise.resolve(); await Vue.nextTick() }

test('admin report view renders exact paths as text and makes only read requests', async () => {
    const calls = []
    const id = 'review-20260101T000000Z-aaaaaaaa-r3-abcdefgh'
    const file = (ref, path) => ({ appRef: ref, owner: 'owner', accessUser: 'recipient', path,
        nodeId: ref, size: 12, imageChecks: [], manualAssessment: { status: 'content_visible' }, contentEvidenceUsability: 'historical' })
    const report = { schemaVersion: 1, state: 'review_artifact', executable: false, planId: 'a'.repeat(32),
        revision: 3, artifactSha256: 'b'.repeat(64), limitations: ['no_execution_authorization'], actions: [{
            removeRef: 2, source: file(2, '/recipient/files/<img src=x onerror=alert(1)>'),
            kept: file(1, '/owner/files/kept.jpg'), sourceCurrentMetadata: { status: 'unchanged' },
            keptCurrentMetadata: { status: 'unchanged' }, byteAudit: {
                source: { current: { status: 'read' } }, kept: { current: { status: 'read' } },
                bytesMatchedDuringAudit: true }, proposedDestination: '/owner/files/quarantine',
            destinationStatus: 'not_checked', blockers: ['explicit_approval_missing'], indexedRoutesComplete: true,
            indexedRoutes: [{ appRef: 2, relation: 'proposed_removal', accessUser: 'recipient',
                indexOwner: 'owner', indexPath: '/recipient/files/<script>bad</script>',
                path: '/recipient/files/source.jpg', nodeId: 2 }],
        }] }
    const sfc = compiler.parseComponent(fs.readFileSync('src/components/ReviewActionReports.vue', 'utf8'))
    const code = babel.transformSync(sfc.script.content, { babelrc: false, configFile: false,
        plugins: ['@babel/plugin-transform-modules-commonjs'] }).code
    const mod = { exports: {} }
    new Function('require', 'module', 'exports', code)(name => {
        if (name === '@nextcloud/router') return { generateUrl: value => value }
        if (name === '@nextcloud/axios') return { get: async url => {
            calls.push(url)
            return { data: url.endsWith('/action-reports') ? { items: [{ reportId: id }], nextCursor: null } : report }
        } }
        return require(name)
    }, mod, mod.exports)
    const component = mod.exports.default
    Object.assign(component, compiler.compileToFunctions(sfc.template.content))
    const vm = new Vue({ ...component, methods: { ...component.methods, t: (_, text) => text } }).$mount()
    document.body.append(vm.$el)
    vm.$el.querySelector('button').click(); await tick()
    vm.$el.querySelector('ul button').click(); await tick()
    assert.deepEqual(calls, ['/apps/duplicatefinder/api/review/action-reports',
        '/apps/duplicatefinder/api/review/action-reports/' + id])
    assert.match(vm.$el.textContent, /<img src=x onerror=alert\(1\)>/)
    assert.match(vm.$el.textContent, /<script>bad<\/script>/)
    assert.equal(vm.$el.querySelector('img,script'), null)
    assert.match(vm.$el.textContent, /This exact plan revision has not been approved/)
    vm.$destroy(); vm.$el.remove()
})
