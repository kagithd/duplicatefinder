const assert = require('node:assert/strict')
const { test } = require('node:test')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

const root = path.resolve(__dirname, '../..')
const components = path.join(root, 'src/components')
const reviewFiles = [path.join(root, 'src/Review.vue'), ...fs.readdirSync(components)
    .filter(name => /^Review.*\.vue$/.test(name))
    .map(name => path.join(components, name))]

test('German catalog covers literal strings in the review workflow', () => {
    const json = JSON.parse(fs.readFileSync(path.join(root, 'l10n/de.json'), 'utf8')).translations
    let registered
    vm.runInNewContext(fs.readFileSync(path.join(root, 'l10n/de.js'), 'utf8'), {
        OC: { L10N: { register: (app, strings) => {
            assert.equal(app, 'duplicatefinder')
            registered = strings
        } } },
    })
    assert.ok(registered, 'de.js must register the catalog')

    const missing = []
    const inconsistent = []
    for (const file of reviewFiles) {
        const source = fs.readFileSync(file, 'utf8')
        for (const match of source.matchAll(/\bt\('duplicatefinder',\s*'((?:[^'\\]|\\.)*)'/g)) {
            const key = match[1]
            if (!Object.hasOwn(json, key)) missing.push(`${path.basename(file)}: ${key}`)
            else if (registered[key] !== json[key]) inconsistent.push(`${path.basename(file)}: ${key}`)
        }
    }
    assert.deepEqual(missing, [], 'all displayed review strings need a German entry')
    assert.deepEqual(inconsistent, [], 'the browser and JSON catalogs must agree')
})
