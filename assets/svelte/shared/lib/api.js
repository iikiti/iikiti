/**
 * Lightweight API client for the admin SPA.
 *
 * Sends requests with the X-AUTH-TOKEN header injected on page load.
 * Handles Hydra pagination for list endpoints.
 */
export class ApiClient {
	/**
	 * @param {string} token
	 * @param {string} baseUrl
	 * @param {boolean} debug
	 * @param {string} siteHost
	 * @param {string} siteScheme
	 */
	constructor(token, baseUrl = '/api', debug = false, siteHost = '', siteScheme = 'https') {
		this.token = token;
		this.baseUrl = baseUrl;
		this.debug = debug;
		this.siteHost = siteHost;
		this.siteScheme = siteScheme;
	}

	/**
	 * @param {*} body
	 * @param {string|null} [siteHostOverride] `null` keeps the client default;
	 *   an empty string suppresses the site-host headers for that request.
	 */
	getHeaders(body = null, siteHostOverride = null) {
		const headers = { 'X-AUTH-TOKEN': this.token };
		const siteHost = siteHostOverride ?? this.siteHost;
		if (siteHost) {
			headers['X-SITE-HOST'] = siteHost;
			headers['X-SITE-SCHEME'] = this.siteScheme;
		}
		if (typeof FormData === 'undefined' || !(body instanceof FormData)) {
			headers['Content-Type'] = 'application/json';
		}

		return headers;
	}

	/**
	 * Clears the expired API token and redirects to the API host login page on
	 * Sudo Mode 403 responses while validating that `reauthUrl` is root-relative
	 * and stays on the API origin.
	 *
	 * @param {{reauthUrl?: unknown}} body
	 */
	handleReauthenticationRequired(body) {
		this.token = '';
		if (typeof window === 'undefined' || typeof window.location?.assign !== 'function') {
			return;
		}
		const rawPath = typeof body?.reauthUrl === 'string' && /^\/(?![/\\])/.test(body.reauthUrl)
			? body.reauthUrl
			: '/login';
		const apiOrigin = new URL(this.baseUrl, window.location.href).origin;
		let target = new URL(rawPath, apiOrigin);
		if (target.origin !== apiOrigin) {
			target = new URL('/login', apiOrigin);
		}
		if (this.siteHost && !target.searchParams.has('siteHost')) {
			target.searchParams.set('siteHost', this.siteHost);
		}
		window.location.assign(target.href);
	}

	/**
	 * Performs an authenticated request and returns `{ status, headers, data }`,
	 * supporting conditional `If-None-Match` / `304 Not Modified` responses.
	 *
	 * @param {string} path
	 * @param {RequestInit & { siteHostOverride?: string|null }} [options]
	 * @returns {Promise<{ status: number, ok: boolean, headers: Headers, data: any }>}
	 */
	async requestWithResponse(path, options = {}) {
		const { siteHostOverride = null, headers: extraHeaders = {}, ...fetchOptions } = options;
		const normalizedPath = path.startsWith('/') ? path : `/${path}`;
		const url = `${this.baseUrl}${normalizedPath}`;
		const headers = {
			...this.getHeaders(fetchOptions.body ?? null, siteHostOverride),
			...extraHeaders,
		};

		const response = await fetch(url, {
			...fetchOptions,
			headers,
		});

		if (response.status === 304) {
			return { status: 304, ok: true, headers: response.headers, data: null };
		}

		let data = null;
		const contentType = response.headers.get('content-type') || '';
		if (contentType.includes('json')) {
			try {
				data = await response.json();
			} catch {
				data = null;
			}
		}

		if (response.status === 403 && (data?.code === 'reauthentication_required' || data?.error === 'reauthentication_required')) {
			this.handleReauthenticationRequired(data);
		}
		if (response.status === 403 && data?.code === 'impersonation_read_only') {
			data = { ...data, readOnlyImpersonation: true };
		}

		return { status: response.status, ok: response.ok, headers: response.headers, data };
	}

	async request(path, options = {}) {
		const normalizedPath = typeof path === 'string' && this.baseUrl && path.startsWith(`${this.baseUrl}/`)
			? path.slice(this.baseUrl.length)
			: path;
		const headers = {
			...this.getHeaders(options.body, options.siteHost ?? null),
			...options.headers,
		};
		// `siteHost` is a client-side routing hint, not a fetch option.
		const { siteHost: _siteHost, ...fetchOptions } = options;
		if (typeof FormData !== 'undefined' && options.body instanceof FormData) {
			delete headers['Content-Type'];
		}

		const response = await fetch(`${this.baseUrl}${normalizedPath}`, {
			...fetchOptions,
			headers,
		});

		if (!response.ok) {
			const body = await response.json().catch(() => ({}));
			if (response.status === 403 && body?.code === 'reauthentication_required') {
				this.handleReauthenticationRequired(body);
			}
			const err = new Error(
				body?.code === 'impersonation_read_only'
					? '403: Read-only View As session — mutations are disabled.'
					: `${response.status}: ${body.error ?? body.title ?? response.statusText}`,
			);
			err.status = response.status;
			err.code = body?.code ?? null;
			err.body = body;
			throw err;
		}

		if (response.status === 204) {
			return null;
		}

		// Accept any JSON flavour (application/json, application/ld+json,
		// application/hal+json, …) so JSON-LD API responses are parsed too.
		if (response.headers.get('content-type')?.includes('json')) {
			return response.json();
		}

		return response.text();
	}

	/** @param {string} path */
	get(path, options = {}) {
		return this.request(path, { ...options, method: 'GET' });
	}

	/** @param {string} path */
	post(path, body = undefined, options = {}) {
		return this.request(path, {
			...options,
			method: 'POST',
			body: body === undefined || typeof body === 'string' || (typeof FormData !== 'undefined' && body instanceof FormData)
				? body
				: JSON.stringify(body),
		});
	}

	/** @param {string} path */
	put(path, body = undefined, options = {}) {
		return this.request(path, {
			...options,
			method: 'PUT',
			body: body === undefined || typeof body === 'string' || (typeof FormData !== 'undefined' && body instanceof FormData)
				? body
				: JSON.stringify(body),
		});
	}

	/** @param {string} path */
	patch(path, body = undefined, options = {}) {
		return this.request(path, {
			...options,
			method: 'PATCH',
			body: body === undefined || typeof body === 'string' || (typeof FormData !== 'undefined' && body instanceof FormData)
				? body
				: JSON.stringify(body),
		});
	}

	/** @param {string} path */
	delete(path, options = {}) {
		return this.request(path, { ...options, method: 'DELETE' });
	}

	/**
	 * Opens an authenticated streaming response (for example, server-sent events).
	 * The token remains in the request header and is never added to the URL.
	 *
	 * @param {string} path
	 * @param {{signal?: AbortSignal, headers?: Record<string,string>, lastEventId?: string|number}} [options]
	 * @returns {Promise<ReadableStreamDefaultReader<Uint8Array>>}
	 */
	async openStream(path, options = {}) {
		const headers = {
			'X-AUTH-TOKEN': this.token,
			Accept: 'text/event-stream',
			...options.headers,
		};
		if (this.siteHost) {
			headers['X-SITE-HOST'] = this.siteHost;
			headers['X-SITE-SCHEME'] = this.siteScheme;
		}
		if (options.lastEventId != null) {
			headers['Last-Event-ID'] = String(options.lastEventId);
		}
		const response = await fetch(`${this.baseUrl}${path}`, {
			method: 'GET',
			headers,
			signal: options.signal,
			cache: 'no-store',
		});
		if (!response.ok) {
			const body = await response.json().catch(() => ({}));
			if (response.status === 403 && body?.code === 'reauthentication_required') {
				this.handleReauthenticationRequired(body);
			}
			const error = new Error(`${response.status}: ${body.error ?? response.statusText}`);
			error.status = response.status;
			throw error;
		}
		if (!response.body) {
			throw new Error('Streaming responses are not supported by this browser.');
		}

		return response.body.getReader();
	}

	parsePaged(data, fallbackPage = 1) {
		const members = data['hydra:member'] ?? data.members ?? data.member ?? data;
		const total = data['hydra:totalItems'] ?? data.totalItems ?? members.length;
		const perPage = data['hydra:itemsPerPage'] ?? data.itemsPerPage ?? 25;
		const view = data['hydra:view'] ?? data.view;
		let page = view?.['hydra:page'] ?? view?.page ?? data.page ?? fallbackPage;
		const viewId = view?.['@id'];
		if (typeof viewId === 'string' && viewId.includes('?')) {
			const query = viewId.split('?')[1] ?? '';
			const parsed = Number(new URLSearchParams(query).get('page'));
			if (Number.isInteger(parsed) && parsed > 0) {
				page = parsed;
			}
		}

		return {
			members,
			totalItems: total,
			itemsPerPage: perPage,
			currentPage: page,
		};
	}

	/**
	 * Extracts items from an API Platform response, handling both Hydra
	 * collection wrapping (hydra:member) and direct items-array responses.
	 *
	 * @returns {any[]}
	 */
	extractItems(data) {
		if (data && typeof data === 'object' && data['hydra:member']) {
			const member = data['hydra:member'][0];
			// Wrapped resource: { items: [...] } inside the Hydra member,
			// or the member array itself if items are returned directly.
			return member?.items ?? data['hydra:member'];
		}

		if (data && typeof data === 'object' && Array.isArray(data.member)) {
			return data.member;
		}

		if (data && typeof data === 'object' && Array.isArray(data.items)) {
			return data.items;
		}

		return Array.isArray(data) ? data : [];
	}

	async getMenu() {
		const data = await this.request('/admin/menu');
		return this.extractItems(data);
	}

	async getScreens() {
		const data = await this.request('/admin/screens');
		return this.extractItems(data);
	}

	async getResources() {
		const data = await this.request('/admin/resources');
		return this.extractItems(data);
	}

	async getUsers(params) {
		const query = new URLSearchParams(params || {}).toString();
		const path = query ? `/admin/users?${query}` : '/admin/users';
		const data = await this.request(path);
		return this.parsePaged(data, Number(params?.page) || 1);
	}

	async getUser(id) {
		return this.request(`/admin/users/${id}`);
	}

	async getUserGroups(params) {
		const query = new URLSearchParams(params || {}).toString();
		const path = query ? `/admin/user-groups?${query}` : '/admin/user-groups';
		const data = await this.request(path);
		return this.parsePaged(data);
	}

	async getUserGroup(id) {
		return this.request(`/admin/user-groups/${id}`);
	}

	async createUserGroup(data) {
		return this.request('/admin/user-groups', {
			method: 'POST',
			body: JSON.stringify(data),
		});
	}

	async updateUserGroup(id, data) {
		return this.request(`/admin/user-groups/${id}`, {
			method: 'PUT',
			body: JSON.stringify(data),
		});
	}

	async deleteUserGroup(id) {
		await this.request(`/admin/user-groups/${id}`, { method: 'DELETE' });
	}

	async getRoles() {
		const data = await this.request('/admin/roles');
		return data['hydra:member'] ?? data.member ?? data;
	}

	async getRole(id) {
		return this.request(`/admin/roles/${id}`);
	}

	async updateRole(id, data) {
		return this.request(`/admin/roles/${id}`, {
			method: 'PUT',
			body: JSON.stringify(data),
		});
	}

	async getSiteGroups(params) {
		const query = new URLSearchParams(params || {}).toString();
		const path = query ? `/admin/site-groups?${query}` : '/admin/site-groups';
		const data = await this.request(path);
		return this.parsePaged(data);
	}

	async getSiteGroup(id) {
		return this.request(`/admin/site-groups/${id}`);
	}

	async createSiteGroup(data) {
		return this.request('/admin/site-groups', {
			method: 'POST',
			body: JSON.stringify(data),
		});
	}

	async updateSiteGroup(id, data) {
		return this.request(`/admin/site-groups/${id}`, {
			method: 'PUT',
			body: JSON.stringify(data),
		});
	}

	async deleteSiteGroup(id) {
		await this.request(`/admin/site-groups/${id}`, { method: 'DELETE' });
	}

	async getAuditLogs(params) {
		const query = new URLSearchParams(params || {}).toString();
		const path = query ? `/admin/audit-logs?${query}` : '/admin/audit-logs';
		const data = await this.request(path);
		return this.parsePaged(data, Number(params?.page) || 1);
	}

	async getAuditLog(id) {
		return this.request(`/admin/audit-logs/${id}`);
	}

	buildAuditLogExportUrl(params = {}) {
		const query = new URLSearchParams(
			Object.entries(params).filter(([, v]) => v !== null && v !== undefined && v !== ''),
		).toString();
		return `${this.baseUrl}/admin/audit-logs/export${query ? `?${query}` : ''}`;
	}

	async getUserGroupMembers(groupId, params = {}) {
		const query = new URLSearchParams(params).toString();
		return this.request(`/admin/user-groups/${groupId}/members${query ? `?${query}` : ''}`);
	}

	async addUserGroupMembers(groupId, userIds) {
		return this.request(`/admin/user-groups/${groupId}/members`, {
			method: 'POST',
			body: JSON.stringify({ userIds }),
		});
	}

	async removeUserGroupMember(groupId, userId) {
		return this.request(`/admin/user-groups/${groupId}/members/${userId}`, { method: 'DELETE' });
	}

	async getSiteIntranetConfig(siteId) {
		return this.request(`/admin/sites/${siteId}/intranet`);
	}

	async updateSiteIntranetConfig(siteId, config) {
		return this.request(`/admin/sites/${siteId}/intranet`, {
			method: 'PUT',
			body: JSON.stringify(config),
		});
	}

	async getPageAccessPolicy(pageId) {
		return this.request(`/admin/pages/${pageId}/access`);
	}

	async updatePageAccessPolicy(pageId, policy) {
		return this.request(`/admin/pages/${pageId}/access`, {
			method: 'PUT',
			body: JSON.stringify(policy),
		});
	}

	async getFolderAccessPolicy(folderId) {
		return this.request(`/admin/dam/folders/${folderId}/access`);
	}

	async updateFolderAccessPolicy(folderId, policy) {
		return this.request(`/admin/dam/folders/${folderId}/access`, {
			method: 'PUT',
			body: JSON.stringify(policy),
		});
	}

	async getApplications(params) {
		const query = new URLSearchParams(params || {}).toString();
		const path = query ? `/applications?${query}` : '/applications';
		const data = await this.request(path);
		return this.parsePaged(data);
	}

	async getSites(params) {
		const query = new URLSearchParams(params || {}).toString();
		const path = query ? `/sites?${query}` : '/sites';
		const data = await this.request(path);
		return this.parsePaged(data);
	}

	/* ------------------------------------------------------------------ */
	/* Firewall                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Resolves a firewall scope to its request path and optional host override.
	 * Global scope uses admin routes; site scope uses `/site/{siteId}/...` and
	 * sends `X-SITE-HOST` so the site is resolved for the request.
	 *
	 * @param {'global'|'site'} scope
	 * @param {string|number|null} siteId
	 * @returns {{ base: string, siteHost: string|null }}
	 */
	firewallScope(scope, siteId = null) {
		if (scope === 'site') {
			if (siteId === null || siteId === undefined || siteId === '') {
				throw new Error('A site id is required for site-scoped firewall requests.');
			}
			return { base: `/site/${encodeURIComponent(String(siteId))}/security/firewall`, siteHost: this.siteHost || null };
		}

		// Global admin routes are host-independent: an empty override suppresses
		// the client's default X-SITE-HOST so admin calls never resolve a site.
		return { base: '/admin/security/firewall', siteHost: '' };
	}

	/** Builds a firewall request path for a scope plus optional sub-path and id. */
	firewallPath(scope, siteId, subPath = '', id = null) {
		const { base, siteHost } = this.firewallScope(scope, siteId);
		const idPart = id === null || id === undefined ? '' : `/${encodeURIComponent(String(id))}`;

		return { path: `${base}${subPath}${idPart}`, siteHost };
	}

	/**
	 * Unwraps an API Platform collection into a plain array. Handles Hydra
	 * (`hydra:member`), JSON-LD/plain `member`, `{ items: [...] }`, and bare arrays.
	 *
	 * @returns {any[]}
	 */
	unwrapCollection(data) {
		return this.extractItems(data);
	}

	/** Sends a firewall-scoped request, applying the scope's host override. */
	firewallRequest(scope, siteId, subPath, { id = null, method, body, query } = {}) {
		const { path, siteHost } = this.firewallPath(scope, siteId, subPath, id);
		const suffix = query ? `?${new URLSearchParams(query).toString()}` : '';
		return this.request(`${path}${suffix}`, {
			method,
			body: body === undefined ? undefined : JSON.stringify(body),
			siteHost,
		});
	}

	// Application & site protection policy ---------------------------------

	/** @param {string|number} applicationId */
	async getFirewallApplicationPolicy(applicationId) {
		return this.request(`/admin/applications/${encodeURIComponent(String(applicationId))}/firewall/policy`);
	}

	/** @param {string|number} applicationId @param {object} payload */
	async updateFirewallApplicationPolicy(applicationId, payload) {
		return this.request(`/admin/applications/${encodeURIComponent(String(applicationId))}/firewall/policy`, {
			method: 'PUT',
			body: JSON.stringify(payload),
		});
	}

	/** @param {string|number} siteId */
	async getFirewallSiteProtection(siteId) {
		return this.firewallRequest('site', siteId, '/protection', { method: 'GET' });
	}

	/** @param {string|number} siteId @param {object} payload */
	async updateFirewallSiteProtection(siteId, payload) {
		return this.firewallRequest('site', siteId, '/protection', { method: 'PUT', body: payload });
	}

	// IP rules & import -----------------------------------------------------

	/** @returns {Promise<any[]>} */
	async getFirewallIpRules(scope, siteId = null) {
		const data = await this.firewallRequest(scope, siteId, '/ip-rules', { method: 'GET' });
		return this.unwrapCollection(data);
	}

	async createFirewallIpRule(scope, siteId, payload) {
		return this.firewallRequest(scope, siteId, '/ip-rules', { method: 'POST', body: payload });
	}

	async updateFirewallIpRule(scope, siteId, id, payload) {
		return this.firewallRequest(scope, siteId, '/ip-rules', { id, method: 'PUT', body: payload });
	}

	async deleteFirewallIpRule(scope, siteId, id) {
		await this.firewallRequest(scope, siteId, '/ip-rules', { id, method: 'DELETE' });
	}

	/** Global scope only. @param {Array<object>} items */
	async importFirewallIpRules(items) {
		return this.request('/admin/security/firewall/ip-rules/import', {
			method: 'POST',
			body: JSON.stringify({ items }),
		});
	}

	// Active bans ----------------------------------------------------------

	/** @returns {Promise<any[]>} */
	async getFirewallBans(scope, siteId = null) {
		const data = await this.firewallRequest(scope, siteId, '/bans', { method: 'GET' });
		return this.unwrapCollection(data);
	}

	/** Global scope only (manual ban). @param {object} payload */
	async createFirewallBan(payload) {
		return this.request('/admin/security/firewall/bans', {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	async deleteFirewallBan(scope, siteId, id) {
		await this.firewallRequest(scope, siteId, '/bans', { id, method: 'DELETE' });
	}

	// Bot catalog & automations -------------------------------------------

	/** @returns {Promise<any[]>} */
	async getFirewallBotCatalog() {
		const data = await this.request('/admin/security/firewall/bots/catalog');
		return this.unwrapCollection(data);
	}

	/** @returns {Promise<any[]>} */
	async getFirewallAutomations(scope, siteId = null) {
		const data = await this.firewallRequest(scope, siteId, '/automations', { method: 'GET' });
		return this.unwrapCollection(data);
	}

	async createFirewallAutomation(scope, siteId, payload) {
		return this.firewallRequest(scope, siteId, '/automations', { method: 'POST', body: payload });
	}

	async updateFirewallAutomation(scope, siteId, id, payload) {
		return this.firewallRequest(scope, siteId, '/automations', { id, method: 'PUT', body: payload });
	}

	async deleteFirewallAutomation(scope, siteId, id) {
		await this.firewallRequest(scope, siteId, '/automations', { id, method: 'DELETE' });
	}

	// Events & simulation --------------------------------------------------

	/** @returns {Promise<any[]>} */
	async getFirewallEvents(scope, siteId = null) {
		const data = await this.firewallRequest(scope, siteId, '/events', { method: 'GET' });
		return this.unwrapCollection(data);
	}

	/**
	 * @param {'global'|'site'} scope
	 * @param {string|number|null} [siteId]
	 * @param {Record<string, string|number>} [params]
	 */
	async getFirewallVisitors(scope, siteId = null, params = {}) {
		const query = new URLSearchParams(
			Object.fromEntries(
				Object.entries(params || {})
					.filter(([, v]) => v !== null && v !== undefined && v !== '')
					.map(([k, v]) => [k, String(v)]),
			),
		).toString();
		const suffix = query ? `/visitors?${query}` : '/visitors';
		const data = await this.firewallRequest(scope, siteId, suffix, { method: 'GET' });
		const pageNum = Number(params?.page) || 1;
		return this.parsePaged(data, pageNum);
	}

	async simulateFirewallRequest(scope, siteId, payload) {
		return this.firewallRequest(scope, siteId, '/simulate', { method: 'POST', body: payload });
	}

	// WAF rules & packs ----------------------------------------------------

	/** @param {string|number} siteId */
	async getFirewallWafPolicy(siteId) {
		return this.firewallRequest('site', siteId, '/policy', { method: 'GET' });
	}

	/** @param {string|number} siteId @param {Array<object>} rules */
	async updateFirewallWafPolicy(siteId, rules) {
		return this.firewallRequest('site', siteId, '/policy', { method: 'PUT', body: { rules } });
	}

	/** @returns {Promise<any[]>} */
	async getFirewallRulePacks() {
		const data = await this.request('/admin/security/firewall/packs');
		return this.unwrapCollection(data);
	}

	async activateFirewallRulePack(id, version) {
		return this.request(`/admin/security/firewall/packs/${encodeURIComponent(String(id))}/activate`, {
			method: 'POST',
			body: JSON.stringify({ version }),
		});
	}

	/* ------------------------------------------------------------------ */
	/* Digital Assets (DAM)                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * @param {string | URLSearchParams | Record<string, any>} [params]
	 */
	async getDigitalAssets(params = '') {
		let query = '';
		if (typeof params === 'string') {
			query = params.replace(/^\?/, '');
		} else if (params instanceof URLSearchParams) {
			query = params.toString();
		} else if (params && typeof params === 'object') {
			query = new URLSearchParams(
				Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== ''),
			).toString();
		}
		const path = query ? `/admin/assets?${query}` : '/admin/assets';
		return this.request(path);
	}

	async getDigitalAssetSites() {
		return this.request('/admin/assets/sites');
	}

	/**
	 * @param {string|number} id
	 * @param {string|null} [locale]
	 */
	async getDigitalAsset(id, locale = null) {
		const suffix = locale ? `?locale=${encodeURIComponent(locale)}` : '';
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}${suffix}`);
	}

	/**
	 * @param {string|number} id
	 * @param {Record<string, any>} payload
	 * @param {string|null} [locale]
	 */
	async updateDigitalAsset(id, payload, locale = null) {
		const suffix = locale ? `?locale=${encodeURIComponent(locale)}` : '';
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}${suffix}`, {
			method: 'PUT',
			body: JSON.stringify(payload),
		});
	}

	/**
	 * @param {string|number} id
	 * @param {boolean} [force=false]
	 */
	async deleteDigitalAsset(id, force = false) {
		const suffix = force ? '?force=1' : '?force=0';
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}${suffix}`, {
			method: 'DELETE',
		});
	}

	/** @param {string|number} id */
	async reprocessDigitalAsset(id) {
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}/reprocess`, {
			method: 'POST',
		});
	}

	/** @param {Record<string, any>} payload */
	async createDigitalAssetUri(payload) {
		return this.request('/admin/assets/uri', {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	/**
	 * @param {string|number} id
	 * @param {Record<string, any>} payload
	 */
	async createDigitalAssetSignedUrl(id, payload) {
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}/signed-url`, {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	/** @param {Record<string, any>} payload */
	async bulkDigitalAssetAction(payload) {
		return this.request('/admin/assets/bulk', {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	/** @param {{ checksum?: string, dhash?: string, phash?: string, maxDistance?: number, siteIds?: Array<string|number> }} payload */
	async checkDigitalAssetDuplicate(payload) {
		return this.request('/admin/assets/check-duplicate', {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	/**
	 * @param {string|number} id
	 * @param {{ maxDistance?: number, limit?: number }} [params]
	 */
	async getSimilarDigitalAssets(id, params = {}) {
		const qs = new URLSearchParams();
		if (params.maxDistance !== undefined) qs.set('maxDistance', String(params.maxDistance));
		if (params.limit !== undefined) qs.set('limit', String(params.limit));
		const suffix = qs.toString() ? `?${qs.toString()}` : '';
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}/similar${suffix}`);
	}

	/** @param {string|number} id */
	async getDigitalAssetEdits(id) {
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}/edits`);
	}

	/**
	 * @param {string|number} id
	 * @param {{ variantKey: string, label: string, recipe: Record<string, any> }} payload
	 */
	async saveDigitalAssetEdit(id, payload) {
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}/edits`, {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	/**
	 * @param {string|number} id
	 * @param {string} variantKey
	 */
	async deleteDigitalAssetEdit(id, variantKey) {
		return this.request(
			`/admin/assets/${encodeURIComponent(String(id))}/edits/${encodeURIComponent(variantKey)}`,
			{ method: 'DELETE' },
		);
	}

	/**
	 * @param {string|number} id
	 * @param {{ title: string, recipe: Record<string, any>, visibility?: string, siteIds?: Array<string|number>, folderId?: string|number|null }} payload
	 */
	async saveDigitalAssetEditAsNew(id, payload) {
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}/edits/save-as-asset`, {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	/** @param {string|number} id */
	async getDigitalAssetUsage(id) {
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}/usage`);
	}

	/** @param {string|number} id */
	async getDigitalAssetVersions(id) {
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}/versions`);
	}

	/**
	 * @param {string|number} id
	 * @param {FormData} formData
	 */
	async replaceDigitalAsset(id, formData) {
		return this.request(`/admin/assets/${encodeURIComponent(String(id))}/replace`, {
			method: 'POST',
			body: formData,
		});
	}

	/**
	 * @param {string|number} id
	 * @param {number|string} versionNumber
	 * @param {Record<string, any>} [payload]
	 */
	async rollbackDigitalAssetVersion(id, versionNumber, payload = {}) {
		return this.request(
			`/admin/assets/${encodeURIComponent(String(id))}/versions/${encodeURIComponent(String(versionNumber))}/rollback`,
			{
				method: 'POST',
				body: JSON.stringify(payload),
			},
		);
	}

	/**
	 * Uploads a digital asset with upload progress tracking via `XMLHttpRequest`
	 * (falling back to `fetch` when XHR is unavailable).
	 *
	 * @param {FormData} formData
	 * @param {(percent: number) => void} [onProgress]
	 * @param {AbortSignal} [signal]
	 * @returns {Promise<any>}
	 */
	uploadDigitalAssetWithProgress(formData, onProgress, signal) {
		if (typeof XMLHttpRequest === 'undefined') {
			return this.request('/admin/assets/upload', {
				method: 'POST',
				body: formData,
				signal,
			}).then((result) => {
				onProgress?.(100);
				return result;
			});
		}

		return new Promise((resolve, reject) => {
			if (signal?.aborted) {
				const abortErr = new Error('Upload cancelled');
				abortErr.name = 'AbortError';
				reject(abortErr);
				return;
			}

			const xhr = new XMLHttpRequest();
			xhr.open('POST', `${this.baseUrl}/admin/assets/upload`, true);
			xhr.withCredentials = true;

			const headers = this.getHeaders(formData);
			delete headers['Content-Type'];
			for (const [key, value] of Object.entries(headers)) {
				if (value !== undefined && value !== null) {
					xhr.setRequestHeader(key, String(value));
				}
			}

			const onAbort = () => {
				xhr.abort();
			};
			if (signal) {
				signal.addEventListener('abort', onAbort, { once: true });
			}

			const cleanup = () => {
				if (signal) {
					signal.removeEventListener('abort', onAbort);
				}
			};

			xhr.upload.onprogress = (event) => {
				if (event.lengthComputable && event.total > 0) {
					const pct = Math.min(100, Math.round((event.loaded / event.total) * 100));
					onProgress?.(pct);
				}
			};

			xhr.onload = () => {
				cleanup();
				let body = {};
				try {
					body = xhr.responseText ? JSON.parse(xhr.responseText) : {};
				} catch {
					body = {};
				}
				if (xhr.status >= 200 && xhr.status < 300) {
					onProgress?.(100);
					resolve(body);
				} else {
					if (xhr.status === 403 && body?.code === 'reauthentication_required') {
						this.handleReauthenticationRequired(body);
					}
					const err = new Error(
						body?.code === 'impersonation_read_only'
							? '403: Read-only View As session — mutations are disabled.'
							: `${xhr.status}: ${body.error ?? body.title ?? xhr.statusText}`,
					);
					err.status = xhr.status;
					err.code = body?.code ?? null;
					err.body = body;
					reject(err);
				}
			};

			xhr.onerror = () => {
				cleanup();
				reject(new Error('Network error while uploading asset.'));
			};

			xhr.onabort = () => {
				cleanup();
				const abortErr = new Error('Upload cancelled');
				abortErr.name = 'AbortError';
				reject(abortErr);
			};

			xhr.send(formData);
		});
	}

	// Folders --------------------------------------------------------------

	async getAssetFolders() {
		const data = await this.request('/admin/assets/folders');
		return data?.folders ?? this.extractItems(data);
	}

	async createAssetFolder(payload) {
		return this.request('/admin/assets/folders', {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	async updateAssetFolder(id, payload) {
		return this.request(`/admin/assets/folders/${encodeURIComponent(String(id))}`, {
			method: 'PUT',
			body: JSON.stringify(payload),
		});
	}

	async deleteAssetFolder(id) {
		return this.request(`/admin/assets/folders/${encodeURIComponent(String(id))}`, {
			method: 'DELETE',
		});
	}

	// Collections ----------------------------------------------------------

	async getAssetCollections() {
		const data = await this.request('/admin/assets/collections');
		return data?.collections ?? this.extractItems(data);
	}

	async createAssetCollection(payload) {
		return this.request('/admin/assets/collections', {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	async updateAssetCollection(id, payload) {
		return this.request(`/admin/assets/collections/${encodeURIComponent(String(id))}`, {
			method: 'PUT',
			body: JSON.stringify(payload),
		});
	}

	async deleteAssetCollection(id) {
		return this.request(`/admin/assets/collections/${encodeURIComponent(String(id))}`, {
			method: 'DELETE',
		});
	}

	async addAssetsToCollection(collectionId, assetIds) {
		return this.request(`/admin/assets/collections/${encodeURIComponent(String(collectionId))}/items`, {
			method: 'POST',
			body: JSON.stringify({ assetIds }),
		});
	}

	async removeAssetFromCollection(collectionId, assetId) {
		return this.request(
			`/admin/assets/collections/${encodeURIComponent(String(collectionId))}/items/${encodeURIComponent(String(assetId))}`,
			{ method: 'DELETE' },
		);
	}

	// Tags -----------------------------------------------------------------

	async getAssetTags() {
		const data = await this.request('/admin/assets/tags');
		return data?.tags ?? this.extractItems(data);
	}

	async createAssetTag(payload) {
		return this.request('/admin/assets/tags', {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	async updateAssetTag(id, payload) {
		return this.request(`/admin/assets/tags/${encodeURIComponent(String(id))}`, {
			method: 'PUT',
			body: JSON.stringify(payload),
		});
	}

	async deleteAssetTag(id) {
		return this.request(`/admin/assets/tags/${encodeURIComponent(String(id))}`, {
			method: 'DELETE',
		});
	}

	async getReferenceImpact(targetType, targetId, action = 'inspect', { limit = 50, offset = 0, allSites = false } = {}) {
		const params = new URLSearchParams({
			targetType: String(targetType),
			targetId: String(targetId),
			action: String(action),
			limit: String(limit),
			offset: String(offset),
		});
		if (allSites) {
			params.set('allSites', '1');
		}
		return this.request(`/admin/references/impact?${params.toString()}`);
	}

	async getOutgoingReferences(sourceType, sourceId, { brokenOnly = false } = {}) {
		const params = new URLSearchParams({
			sourceType: String(sourceType),
			sourceId: String(sourceId),
			brokenOnly: brokenOnly ? '1' : '0',
		});
		return this.request(`/admin/references/outgoing?${params.toString()}`);
	}

	async getBrokenReferences({ sourceType = '', targetType = '', reason = '', page = 1, limit = 50 } = {}) {
		const params = new URLSearchParams({
			page: String(page),
			limit: String(limit),
		});
		if (sourceType) params.set('sourceType', sourceType);
		if (targetType) params.set('targetType', targetType);
		if (reason) params.set('reason', reason);
		return this.request(`/admin/references/broken?${params.toString()}`);
	}

	async getReferenceCounts(items) {
		return this.request('/admin/references/counts', {
			method: 'POST',
			body: JSON.stringify({ items }),
		});
	}

	async rebuildReferences({ sourceType = '' } = {}) {
		return this.request('/admin/references/rebuild', {
			method: 'POST',
			body: JSON.stringify(sourceType ? { sourceType } : {}),
		});
	}

	async getPermissionMatrix({ siteId = '', userId = '', search = '', objectType = '' } = {}) {
		const params = new URLSearchParams();
		if (siteId !== '' && siteId !== null && siteId !== undefined) params.set('siteId', String(siteId));
		if (userId !== '' && userId !== null && userId !== undefined) params.set('userId', String(userId));
		if (search) params.set('search', search);
		if (objectType) params.set('objectType', objectType);
		const qs = params.toString();
		return this.request(`/admin/security/permissions/matrix${qs ? `?${qs}` : ''}`);
	}

	async explainAccess(payload) {
		return this.request('/admin/security/permissions/explain', {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	async searchPermissionObjects({ objectType = 'page', siteId = 0, search = '' } = {}) {
		const params = new URLSearchParams({
			objectType: String(objectType),
			siteId: String(siteId ?? 0),
		});
		if (search) params.set('search', search);
		return this.request(`/admin/security/permissions/objects?${params.toString()}`);
	}

	async getImpersonationStatus() {
		return this.request('/admin/security/impersonation/status');
	}

	async startImpersonation(payload) {
		return this.request('/admin/security/impersonation/start', {
			method: 'POST',
			body: JSON.stringify(payload),
		});
	}

	async exitImpersonation() {
		return this.request('/admin/security/impersonation/exit', {
			method: 'POST',
		});
	}

	async getImpersonationSessions(limit = 50) {
		return this.request(`/admin/security/impersonation/sessions?limit=${encodeURIComponent(String(limit))}`);
	}

	async revokeImpersonationSession(id) {
		return this.request(`/admin/security/impersonation/sessions/${encodeURIComponent(String(id))}/revoke`, {
			method: 'POST',
		});
	}
}

export class ApiError extends Error {
	constructor(status, statusText, body) {
		super(`${status}: ${body?.title ?? statusText}`);
		this.name = 'ApiError';
		this.status = status;
		this.body = body;
	}
}
