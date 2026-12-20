/**
 * Validates admin/editor navigation URLs returned by reference resolvers,
 * allowing only SPA hash links (`#/...`) or single-slash root-relative paths.
 * Returns null for unsafe or external schemes (`javascript:`, `data:`, `//...`).
 *
 * @param {unknown} rawUrl
 * @returns {string | null}
 */
export function sanitizeAdminHref(rawUrl) {
	if (typeof rawUrl !== 'string') {
		return null;
	}
	const trimmed = rawUrl.trim();
	if (!trimmed) {
		return null;
	}
	if (trimmed.startsWith('#/')) {
		return trimmed;
	}
	if (/^\/(?![/\\])/.test(trimmed)) {
		return trimmed;
	}
	return null;
}
