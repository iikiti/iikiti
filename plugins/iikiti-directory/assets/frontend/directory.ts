/**
 * Progressive-enhancement frontend runtime for composable iikiti-directory blocks:
 * `directory_facets`, `directory_table`, `directory_grid`, `directory_map`, and
 * `directory_submission_form`.
 *
 * Security invariants:
 * - Zero `innerHTML` string interpolation (DOM APIs + `textContent` only).
 * - Validates internal hrefs (`startsWith('/') && !startsWith('//')`).
 * - Checks CMP consent API before loading external map tiles.
 */

export interface DirState {
	q: string;
	sort: string;
	page: number;
	limit: number;
	bbox: string | null;
	filters: Record<string, string[]>;
}

export interface DirItem {
	id: number;
	title: string;
	slug: string;
	path: string | null;
	latitude: number | null;
	longitude: number | null;
	updatedAt: string;
}

export interface DirFacetBucket {
	value: string;
	label: string;
	count: number;
}

export interface DirQueryResponse {
	items: DirItem[];
	total: number;
	page: number;
	limit: number;
	totalPages: number;
	facets?: Record<string, DirFacetBucket[]>;
	mapProviderConfig?: Record<string, unknown>;
}

interface BootstrapField {
	name?: string;
	id?: string;
	label?: string;
	type?: string;
	required?: boolean;
	options?: Array<string | { value: string; label: string }>;
}

interface BootstrapResponse {
	profileSlug: string;
	profileTitle: string;
	submissionToken: string;
	uploadsAllowed: boolean;
	fields: BootstrapField[];
}

const stateBus = new Map<string, DirState>();

export function isSafeInternalPath(path: string | null | undefined): path is string {
	return typeof path === 'string' && path.startsWith('/') && !path.startsWith('//');
}

export function buildQueryParams(state: DirState): URLSearchParams {
	const params = new URLSearchParams();
	if (state.q) params.set('q', state.q);
	if (state.sort) params.set('sort', state.sort);
	params.set('page', String(state.page));
	params.set('limit', String(state.limit));
	if (state.bbox) params.set('bbox', state.bbox);
	for (const [key, values] of Object.entries(state.filters)) {
		for (const val of values) {
			params.append(`f[${key}][]`, val);
		}
	}
	return params;
}

function getOrCreateState(slug: string, defaultLimit = 20): DirState {
	let st = stateBus.get(slug);
	if (!st) {
		const params = new URLSearchParams(window.location.search);
		const filters: Record<string, string[]> = {};
		params.forEach((value, key) => {
			const m = /^f\[([a-zA-Z0-9_]+)\](?:\[\])?$/.exec(key);
			if (m) {
				filters[m[1]] = [...(filters[m[1]] ?? []), value];
			}
		});
		st = {
			q: params.get('q') ?? '',
			sort: params.get('sort') ?? 'newest',
			page: Math.max(1, Number(params.get('page') ?? 1) || 1),
			limit: Math.max(1, Math.min(100, defaultLimit)),
			bbox: params.get('bbox'),
			filters,
		};
		stateBus.set(slug, st);
	}
	return st;
}

function readConfig(el: HTMLElement): Record<string, unknown> {
	const script = el.querySelector<HTMLScriptElement>('script[data-iikiti-directory-config]');
	if (!script?.textContent) return {};
	try {
		return JSON.parse(script.textContent) as Record<string, unknown>;
	} catch {
		return {};
	}
}

function formatDate(raw: string): string {
	const d = new Date(raw);
	if (Number.isNaN(d.getTime())) {
		return raw;
	}
	try {
		return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(d);
	} catch {
		return d.toISOString().slice(0, 10);
	}
}

function createTitleNode(item: DirItem): Node {
	if (isSafeInternalPath(item.path)) {
		const a = document.createElement('a');
		a.href = item.path;
		a.textContent = item.title;
		return a;
	}
	return document.createTextNode(item.title);
}

function renderPagination(nav: HTMLElement, slug: string, data: DirQueryResponse): void {
	nav.replaceChildren();
	if (data.total <= 0) return;

	const start = (data.page - 1) * data.limit + 1;
	const end = Math.min(data.total, data.page * data.limit);
	const summary = document.createElement('span');
	summary.textContent = `Showing ${start}–${end} of ${data.total} listings`;
	nav.appendChild(summary);

	if (data.totalPages <= 1) return;

	const state = getOrCreateState(slug, data.limit);
	const prev = document.createElement('button');
	prev.type = 'button';
	prev.textContent = 'Previous';
	prev.disabled = data.page <= 1;
	prev.addEventListener('click', () => {
		state.page = Math.max(1, data.page - 1);
		void refreshDirectory(slug);
	});
	nav.appendChild(prev);

	const maxPages = Math.min(data.totalPages, 7);
	for (let p = 1; p <= maxPages; p++) {
		const btn = document.createElement('button');
		btn.type = 'button';
		btn.textContent = String(p);
		if (p === data.page) {
			btn.setAttribute('aria-current', 'page');
			btn.disabled = true;
		}
		btn.addEventListener('click', () => {
			state.page = p;
			void refreshDirectory(slug);
		});
		nav.appendChild(btn);
	}

	const next = document.createElement('button');
	next.type = 'button';
	next.textContent = 'Next';
	next.disabled = data.page >= data.totalPages;
	next.addEventListener('click', () => {
		state.page = Math.min(data.totalPages, data.page + 1);
		void refreshDirectory(slug);
	});
	nav.appendChild(next);
}

function setLoadingState(slug: string, loading: boolean): void {
	document.querySelectorAll<HTMLElement>(`[data-directory-slug="${CSS.escape(slug)}"]`).forEach((el) => {
		el.setAttribute('aria-busy', loading ? 'true' : 'false');
	});
}

async function refreshDirectory(slug: string): Promise<void> {
	const state = getOrCreateState(slug);
	const params = buildQueryParams(state);
	const url = `/api/directory/public/${encodeURIComponent(slug)}/query?${params.toString()}`;

	setLoadingState(slug, true);
	try {
		const resp = await fetch(url, { headers: { Accept: 'application/json' } });
		if (!resp.ok) {
			window.dispatchEvent(new CustomEvent('iikiti:directory:error', {
				detail: { slug, message: `Unable to load listings (HTTP ${resp.status}).` },
			}));
			return;
		}
		const data = (await resp.json()) as DirQueryResponse;
		window.dispatchEvent(new CustomEvent('iikiti:directory:state', { detail: { slug, state, data } }));
	} catch {
		window.dispatchEvent(new CustomEvent('iikiti:directory:error', {
			detail: { slug, message: 'Network error while loading listings.' },
		}));
	} finally {
		setLoadingState(slug, false);
	}
}

function mountFacets(el: HTMLElement): void {
	const cfg = readConfig(el);
	const slug = String(cfg.directorySlug ?? '');
	if (!slug) return;
	const state = getOrCreateState(slug);

	const searchInput = el.querySelector<HTMLInputElement>('input[name="q"]');
	const sortSelect = el.querySelector<HTMLSelectElement>('select[name="sort"]');
	const resetBtn = el.querySelector<HTMLButtonElement>('[data-iikiti-dir-reset]');
	const resetBboxBtn = el.querySelector<HTMLButtonElement>('[data-iikiti-dir-reset-bbox]');
	const groupsEl = el.querySelector<HTMLElement>('[data-iikiti-dir-facet-groups]');

	if (searchInput) {
		searchInput.value = state.q;
		let timer: ReturnType<typeof setTimeout> | null = null;
		searchInput.addEventListener('input', () => {
			if (timer) clearTimeout(timer);
			timer = setTimeout(() => {
				state.q = searchInput.value.trim();
				state.page = 1;
				void refreshDirectory(slug);
			}, 250);
		});
	}

	if (sortSelect) {
		sortSelect.value = state.sort;
		sortSelect.addEventListener('change', () => {
			state.sort = sortSelect.value;
			state.page = 1;
			void refreshDirectory(slug);
		});
	}

	resetBboxBtn?.addEventListener('click', () => {
		state.bbox = null;
		state.page = 1;
		resetBboxBtn.hidden = true;
		void refreshDirectory(slug);
	});

	resetBtn?.addEventListener('click', () => {
		state.q = '';
		state.sort = 'newest';
		state.page = 1;
		state.bbox = null;
		state.filters = {};
		if (searchInput) searchInput.value = '';
		if (sortSelect) sortSelect.value = 'newest';
		if (resetBboxBtn) resetBboxBtn.hidden = true;
		void refreshDirectory(slug);
	});

	window.addEventListener('iikiti:directory:state', (ev) => {
		const detail = (ev as CustomEvent<{ slug: string; state: DirState; data: DirQueryResponse }>).detail;
		if (detail.slug !== slug) return;
		if (resetBboxBtn) {
			resetBboxBtn.hidden = !detail.state.bbox;
		}
		if (!groupsEl || !detail.data.facets) return;
		groupsEl.replaceChildren();
		for (const [facetKey, buckets] of Object.entries(detail.data.facets)) {
			if (buckets.length === 0) continue;
			const fieldset = document.createElement('fieldset');
			const legend = document.createElement('legend');
			legend.textContent = facetKey;
			fieldset.appendChild(legend);
			for (const bucket of buckets) {
				const label = document.createElement('label');
				const checkbox = document.createElement('input');
				checkbox.type = 'checkbox';
				checkbox.value = bucket.value;
				checkbox.checked = (state.filters[facetKey] ?? []).includes(bucket.value);
				checkbox.addEventListener('change', () => {
					const existing = new Set(state.filters[facetKey] ?? []);
					if (checkbox.checked) existing.add(bucket.value);
					else existing.delete(bucket.value);
					state.filters[facetKey] = Array.from(existing);
					state.page = 1;
					void refreshDirectory(slug);
				});
				label.appendChild(checkbox);
				label.appendChild(document.createTextNode(` ${bucket.label} (${bucket.count})`));
				fieldset.appendChild(label);
			}
			groupsEl.appendChild(fieldset);
		}
	});
}

function mountTable(el: HTMLElement): void {
	const cfg = readConfig(el);
	const slug = String(cfg.directorySlug ?? '');
	const pageSize = Number(cfg.pageSize ?? 20) || 20;
	const tbody = el.querySelector<HTMLElement>('[data-iikiti-dir-rows]');
	const status = el.querySelector<HTMLElement>('[data-iikiti-dir-status]');
	const pagination = el.querySelector<HTMLElement>('[data-iikiti-dir-pagination]');
	if (!slug || !tbody) return;

	getOrCreateState(slug, pageSize);

	window.addEventListener('iikiti:directory:error', (ev) => {
		const detail = (ev as CustomEvent<{ slug: string; message: string }>).detail;
		if (detail.slug !== slug || !status) return;
		status.setAttribute('role', 'alert');
		status.textContent = detail.message;
		tbody.replaceChildren();
	});

	window.addEventListener('iikiti:directory:state', (ev) => {
		const detail = (ev as CustomEvent<{ slug: string; data: DirQueryResponse }>).detail;
		if (detail.slug !== slug) return;
		tbody.replaceChildren();
		if (status) {
			status.setAttribute('role', 'status');
			status.textContent = detail.data.items.length === 0 ? 'No matching listings found.' : '';
		}
		for (const item of detail.data.items) {
			const tr = document.createElement('tr');
			const tdTitle = document.createElement('td');
			tdTitle.appendChild(createTitleNode(item));
			const tdDate = document.createElement('td');
			const time = document.createElement('time');
			time.dateTime = item.updatedAt;
			time.textContent = formatDate(item.updatedAt);
			tdDate.appendChild(time);
			tr.appendChild(tdTitle);
			tr.appendChild(tdDate);
			tbody.appendChild(tr);
		}
		if (pagination) {
			renderPagination(pagination, slug, detail.data);
		}
	});
}

function mountGrid(el: HTMLElement): void {
	const cfg = readConfig(el);
	const slug = String(cfg.directorySlug ?? '');
	const pageSize = Number(cfg.pageSize ?? 12) || 12;
	const cards = el.querySelector<HTMLElement>('[data-iikiti-dir-cards]');
	const status = el.querySelector<HTMLElement>('[data-iikiti-dir-status]');
	const pagination = el.querySelector<HTMLElement>('[data-iikiti-dir-pagination]');
	if (!slug || !cards) return;

	getOrCreateState(slug, pageSize);

	window.addEventListener('iikiti:directory:error', (ev) => {
		const detail = (ev as CustomEvent<{ slug: string; message: string }>).detail;
		if (detail.slug !== slug || !status) return;
		status.setAttribute('role', 'alert');
		status.textContent = detail.message;
		cards.hidden = true;
		cards.replaceChildren();
	});

	window.addEventListener('iikiti:directory:state', (ev) => {
		const detail = (ev as CustomEvent<{ slug: string; data: DirQueryResponse }>).detail;
		if (detail.slug !== slug) return;
		cards.replaceChildren();
		if (detail.data.items.length === 0) {
			cards.hidden = true;
			if (status) {
				status.setAttribute('role', 'status');
				status.textContent = 'No matching listings found.';
			}
		} else {
			cards.hidden = false;
			if (status) {
				status.setAttribute('role', 'status');
				status.textContent = '';
			}
			for (const item of detail.data.items) {
				const article = document.createElement('article');
				article.className = 'iikiti-dir-card';
				article.setAttribute('role', 'listitem');
				const h3 = document.createElement('h3');
				h3.appendChild(createTitleNode(item));
				article.appendChild(h3);
				cards.appendChild(article);
			}
		}
		if (pagination) {
			renderPagination(pagination, slug, detail.data);
		}
	});
}

function hasMapConsent(): boolean {
	const api = (window as unknown as { iikiti?: { consent?: { isAllowed?: (cat: string, svc?: string) => boolean } } }).iikiti?.consent;
	if (!api || typeof api.isAllowed !== 'function') {
		return false;
	}
	return api.isAllowed('functional', 'osm_tiles');
}

function mountMap(el: HTMLElement): void {
	const cfg = readConfig(el);
	const slug = String(cfg.directorySlug ?? '');
	const fallbackList = el.querySelector<HTMLElement>('[data-iikiti-dir-map-list]');
	const mapStatus = el.querySelector<HTMLElement>('[data-iikiti-dir-map-status]');
	const enableBtn = el.querySelector<HTMLButtonElement>('[data-iikiti-dir-map-enable]');
	const toggleBtn = el.querySelector<HTMLButtonElement>('[data-iikiti-dir-map-toggle]');
	const canvas = el.querySelector<HTMLElement>('[data-iikiti-dir-map-canvas]');
	const fallback = el.querySelector<HTMLElement>('[data-iikiti-dir-map-fallback]');
	if (!slug) return;

	let latestItems: DirItem[] = [];
	let mergedCfg: Record<string, unknown> = { ...cfg };
	let mapMounted = false;

	const activateMap = async (userInitiated: boolean): Promise<void> => {
		if (!canvas || !fallback) return;
		if (!userInitiated && !hasMapConsent()) return;
		try {
			fallback.hidden = true;
			canvas.hidden = false;
			if (!mapMounted) {
				const mod = await import('./map-leaflet');
				mod.mountLeafletMap(canvas, slug, mergedCfg, latestItems);
				mapMounted = true;
			}
			if (toggleBtn) {
				toggleBtn.hidden = false;
				toggleBtn.textContent = 'Switch to list view';
			}
			canvas.focus();
		} catch {
			canvas.hidden = true;
			fallback.hidden = false;
			if (mapStatus) {
				mapStatus.setAttribute('role', 'alert');
				mapStatus.textContent = 'Unable to load interactive map right now.';
			}
		}
	};

	window.addEventListener('iikiti:directory:state', (ev) => {
		const detail = (ev as CustomEvent<{ slug: string; data: DirQueryResponse }>).detail;
		if (detail.slug !== slug) return;
		latestItems = detail.data.items;
		if (detail.data.mapProviderConfig) {
			mergedCfg = { ...cfg, ...detail.data.mapProviderConfig };
		}
		if (fallbackList) {
			fallbackList.replaceChildren();
			const geoItems = detail.data.items.filter((i) => i.latitude !== null && i.longitude !== null);
			if (mapStatus) {
				mapStatus.setAttribute('role', 'status');
				mapStatus.textContent = geoItems.length === 0 ? 'No geocoded listings match the current filters.' : '';
			}
			for (const item of geoItems) {
				const li = document.createElement('li');
				li.appendChild(createTitleNode(item));
				li.appendChild(document.createTextNode(` (${item.latitude?.toFixed(4)}, ${item.longitude?.toFixed(4)})`));
				fallbackList.appendChild(li);
			}
		}
		if (!mapMounted && hasMapConsent()) {
			void activateMap(false);
		}
	});

	window.addEventListener('iikiti:directory:bbox', (ev) => {
		const detail = (ev as CustomEvent<{ slug: string; bbox: string | null }>).detail;
		if (detail.slug !== slug) return;
		const state = getOrCreateState(slug);
		state.bbox = detail.bbox;
		state.page = 1;
		void refreshDirectory(slug);
	});

	enableBtn?.addEventListener('click', () => {
		void activateMap(true);
	});

	toggleBtn?.addEventListener('click', () => {
		if (!canvas || !fallback) return;
		const showingMap = !canvas.hidden;
		canvas.hidden = showingMap;
		fallback.hidden = !showingMap;
		toggleBtn.textContent = showingMap ? 'Switch to map view' : 'Switch to list view';
	});
}

function mountSubmissionForm(el: HTMLElement): void {
	const cfg = readConfig(el);
	const form = el.querySelector<HTMLFormElement>('[data-iikiti-dir-intake-form]');
	const fieldsEl = el.querySelector<HTMLElement>('[data-iikiti-dir-intake-fields]');
	const submitBtn = el.querySelector<HTMLButtonElement>('[data-iikiti-dir-intake-submit]');
	const statusEl = el.querySelector<HTMLElement>('[data-iikiti-dir-intake-status]');
	const tokenEl = el.querySelector<HTMLElement>('[data-iikiti-dir-intake-token]');
	if (!form || !fieldsEl || !statusEl) return;

	const bootstrapUrl = String(cfg.bootstrapUrl ?? '');
	if (bootstrapUrl) {
		void (async () => {
			try {
				const resp = await fetch(bootstrapUrl, { headers: { Accept: 'application/json' } });
				if (!resp.ok) {
					fieldsEl.replaceChildren();
					statusEl.setAttribute('role', 'alert');
					statusEl.textContent = 'This submission form is currently unavailable.';
					return;
				}
				const data = (await resp.json()) as BootstrapResponse;
				fieldsEl.replaceChildren();

				const tokenInput = document.createElement('input');
				tokenInput.type = 'hidden';
				tokenInput.name = '_iikiti_form_token';
				tokenInput.value = data.submissionToken ?? '';
				fieldsEl.appendChild(tokenInput);

				for (const field of data.fields ?? []) {
					const name = String(field.name ?? field.id ?? '');
					if (!name) continue;
					const fieldType = String(field.type ?? 'text');
					if (fieldType === 'file' && !data.uploadsAllowed) continue;

					const wrap = document.createElement('div');
					wrap.className = 'iikiti-dir-intake__field';
					const id = `dir-field-${data.profileSlug}-${name}`;
					const label = document.createElement('label');
					label.htmlFor = id;
					label.textContent = String(field.label ?? name) + (field.required ? ' *' : '');
					wrap.appendChild(label);

					if (fieldType === 'textarea') {
						const ta = document.createElement('textarea');
						ta.id = id;
						ta.name = name;
						ta.required = Boolean(field.required);
						wrap.appendChild(ta);
					} else if (fieldType === 'select') {
						const sel = document.createElement('select');
						sel.id = id;
						sel.name = name;
						sel.required = Boolean(field.required);
						for (const optDef of field.options ?? []) {
							const opt = document.createElement('option');
							if (typeof optDef === 'string') {
								opt.value = optDef;
								opt.textContent = optDef;
							} else {
								opt.value = optDef.value;
								opt.textContent = optDef.label;
							}
							sel.appendChild(opt);
						}
						wrap.appendChild(sel);
					} else {
						const input = document.createElement('input');
						input.id = id;
						input.name = name;
						input.type = ['text', 'email', 'number', 'url', 'date', 'checkbox', 'file'].includes(fieldType) ? fieldType : 'text';
						input.required = Boolean(field.required);
						wrap.appendChild(input);
					}
					fieldsEl.appendChild(wrap);
				}

				if (submitBtn) submitBtn.disabled = false;
			} catch {
				fieldsEl.replaceChildren();
				statusEl.setAttribute('role', 'alert');
				statusEl.textContent = 'Network error loading submission form.';
			}
		})();
	}

	form.addEventListener('submit', async (e) => {
		e.preventDefault();
		if (submitBtn) {
			submitBtn.disabled = true;
			submitBtn.setAttribute('aria-busy', 'true');
		}
		if (tokenEl) {
			tokenEl.hidden = true;
			tokenEl.replaceChildren();
		}
		try {
			const formData = new FormData(form);
			const resp = await fetch(String(cfg.submitUrl ?? form.action), {
				method: 'POST',
				body: formData,
				headers: { Accept: 'application/json' },
			});
			const json = (await resp.json().catch(() => ({}))) as { message?: string; ownerEditToken?: string; ownerEditExpiresAt?: string; error?: string };
			if (resp.ok) {
				statusEl.setAttribute('role', 'status');
				statusEl.textContent = json.message ?? 'Your listing has been created as a draft and submitted for editorial review.';
				if (json.ownerEditToken && tokenEl) {
					tokenEl.hidden = false;
					const note = document.createElement('p');
					note.textContent = 'Save this one-time owner-edit token to update your listing later:';
					const code = document.createElement('code');
					code.textContent = json.ownerEditToken;
					tokenEl.appendChild(note);
					tokenEl.appendChild(code);
				}
				form.reset();
			} else {
				statusEl.setAttribute('role', 'alert');
				statusEl.textContent = json.error ?? json.message ?? 'Unable to submit listing.';
			}
		} catch {
			statusEl.setAttribute('role', 'alert');
			statusEl.textContent = 'Network error submitting listing.';
		} finally {
			if (submitBtn) {
				submitBtn.disabled = false;
				submitBtn.setAttribute('aria-busy', 'false');
			}
		}
	});
}

export function initDirectories(): void {
	const slugs = new Set<string>();
	document.querySelectorAll<HTMLElement>('[data-iikiti-directory-widget]').forEach((el) => {
		const widget = el.dataset.iikitiDirectoryWidget;
		const slug = el.dataset.directorySlug;
		if (slug) slugs.add(slug);
		if (widget === 'facets') mountFacets(el);
		else if (widget === 'table') mountTable(el);
		else if (widget === 'grid') mountGrid(el);
		else if (widget === 'map') mountMap(el);
		else if (widget === 'submission_form') mountSubmissionForm(el);
	});
	slugs.forEach((slug) => void refreshDirectory(slug));
}

if (typeof document !== 'undefined') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initDirectories);
	} else {
		initDirectories();
	}
}
