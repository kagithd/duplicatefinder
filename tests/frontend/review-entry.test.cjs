const assert = require('node:assert/strict')
const { test } = require('node:test')

const modulePromise = import('../../src/tools/reviewEntry.js')
const doc = value => ({ getElementById: () => value === null ? null : { value } })
const encoded = value => Buffer.from(JSON.stringify(value)).toString('base64')

test('admin review entry requires an explicit server-issued true flag', async () => {
	const { isAdminReviewAvailable } = await modulePromise
	assert.equal(isAdminReviewAvailable(doc(encoded(true))), true)
	assert.equal(isAdminReviewAvailable(doc(encoded(false))), false)
	assert.equal(isAdminReviewAvailable(doc(encoded('true'))), false)
	assert.equal(isAdminReviewAvailable(doc('invalid')), false)
	assert.equal(isAdminReviewAvailable(doc(null)), false)
})
