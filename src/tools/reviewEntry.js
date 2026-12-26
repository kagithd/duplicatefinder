/** Only the server-issued admin flag may expose the cross-user review entry. */
export function isAdminReviewAvailable(doc = typeof document === 'undefined' ? null : document) {
	const element = doc?.getElementById('initial-state-duplicatefinder-admin_review_available')
	const encoded = element?.value || element?.getAttribute('value')
	if (!encoded || typeof atob !== 'function') {
		return false
	}
	try {
		return JSON.parse(atob(encoded)) === true
	} catch (error) {
		return false
	}
}
