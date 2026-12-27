/**
 * Lazy-loaded Leaflet map adapter for `directory_map` (only loaded after visitor consent).
 * Bundles Leaflet locally with zero external script/CSS CDN dependencies; raster tiles
 * default to OpenStreetMap over HTTPS and respect site-configured provider settings.
 */

import L from 'leaflet';

export interface DirectoryMapItem {
	id: number;
	title: string;
	slug: string;
	path: string | null;
	latitude: number | null;
	longitude: number | null;
}

interface DirectoryStateEventDetail {
	slug: string;
	data?: {
		items?: DirectoryMapItem[];
	};
}

const DEFAULT_TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
const DEFAULT_ATTRIBUTION = '© OpenStreetMap contributors';
const DEFAULT_ASSET_BASE = '/plugin-assets/iikiti-directory/dist/leaflet';

export function resolveSafeTileUrl(raw: unknown): string {
	if (typeof raw !== 'string') {
		return DEFAULT_TILE_URL;
	}
	const trimmed = raw.trim();
	if (!trimmed.startsWith('https://')) {
		return DEFAULT_TILE_URL;
	}
	try {
		const probe = trimmed.replace(/\{[zxsy]\}/g, '0');
		const parsed = new URL(probe);
		if (parsed.protocol !== 'https:' || parsed.username !== '' || parsed.password !== '') {
			return DEFAULT_TILE_URL;
		}
		return trimmed;
	} catch {
		return DEFAULT_TILE_URL;
	}
}

export function resolveSafeAssetBase(raw: unknown): string {
	if (typeof raw !== 'string') {
		return DEFAULT_ASSET_BASE;
	}
	const trimmed = raw.trim().replace(/\/+$/, '');
	if (!trimmed.startsWith('/') || trimmed.startsWith('//')) {
		return DEFAULT_ASSET_BASE;
	}
	return trimmed;
}

export function stripHtml(raw: unknown): string {
	if (typeof raw !== 'string') {
		return DEFAULT_ATTRIBUTION;
	}
	const cleaned = raw.replace(/<[^>]*>/g, '').trim();
	return cleaned !== '' ? cleaned.slice(0, 200) : DEFAULT_ATTRIBUTION;
}

export function resolveCenter(raw: unknown): [number, number] {
	if (Array.isArray(raw) && raw.length >= 2) {
		const lat = Number(raw[0]);
		const lng = Number(raw[1]);
		if (Number.isFinite(lat) && Number.isFinite(lng) && lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180) {
			return [lat, lng];
		}
	}
	return [39.8283, -98.5795];
}

export function resolveZoom(raw: unknown): number {
	const zoom = Number(raw);
	if (!Number.isFinite(zoom)) {
		return 10;
	}
	return Math.max(1, Math.min(19, Math.round(zoom)));
}

function isSafeInternalPath(path: string | null): path is string {
	return typeof path === 'string' && path.startsWith('/') && !path.startsWith('//');
}

function ensureLeafletStylesheet(assetBase: string): void {
	if (typeof document === 'undefined') return;
	const href = `${assetBase}/leaflet.css`;
	if (document.querySelector(`link[data-iikiti-leaflet-css="${href}"]`)) {
		return;
	}
	const link = document.createElement('link');
	link.rel = 'stylesheet';
	link.href = href;
	link.dataset.iikitiLeafletCss = href;
	document.head.appendChild(link);
}

function buildPopupElement(item: DirectoryMapItem): HTMLElement {
	const wrapper = document.createElement('div');
	wrapper.className = 'iikiti-dir-map__popup';
	if (isSafeInternalPath(item.path)) {
		const anchor = document.createElement('a');
		anchor.href = item.path;
		anchor.textContent = item.title;
		wrapper.appendChild(anchor);
	} else {
		const strong = document.createElement('strong');
		strong.textContent = item.title;
		wrapper.appendChild(strong);
	}
	return wrapper;
}

export function mountLeafletMap(
	canvas: HTMLElement,
	slug: string,
	cfg: Record<string, unknown>,
	initialItems: DirectoryMapItem[] = [],
): () => void {
	const assetBase = resolveSafeAssetBase(cfg.leafletAssetBase);
	ensureLeafletStylesheet(assetBase);

	L.Icon.Default.mergeOptions({
		iconRetinaUrl: `${assetBase}/images/marker-icon-2x.png`,
		iconUrl: `${assetBase}/images/marker-icon.png`,
		shadowUrl: `${assetBase}/images/marker-shadow.png`,
	});

	const tileUrl = resolveSafeTileUrl(cfg.tileUrl);
	const attribution = stripHtml(cfg.attribution);
	const center = resolveCenter(cfg.defaultCenter);
	const zoom = resolveZoom(cfg.defaultZoom);
	const syncBounds = cfg.syncBounds !== false;

	canvas.dataset.leafletSlug = slug;
	canvas.setAttribute('role', 'region');
	canvas.setAttribute('aria-label', 'Interactive directory map');

	const map = L.map(canvas).setView(center, zoom);
	const tileLayer = L.tileLayer(tileUrl, { attribution: '', maxZoom: 19 }).addTo(map);
	const attrControl = map.attributionControl;
	if (attrControl) {
		attrControl.setPrefix('');
		attrControl.addAttribution(attribution.replace(/[&<>"']/g, (ch) => {
			switch (ch) {
				case '&': return '&amp;';
				case '<': return '&lt;';
				case '>': return '&gt;';
				case '"': return '&quot;';
				default: return '&#39;';
			}
		}));
	}
	void tileLayer;

	const markersLayer = L.layerGroup().addTo(map);
	let suppressNextMoveEnd = false;

	const renderMarkers = (items: DirectoryMapItem[], fit: boolean): void => {
		markersLayer.clearLayers();
		const coords: L.LatLngExpression[] = [];
		for (const item of items) {
			if (item.latitude === null || item.longitude === null) continue;
			if (!Number.isFinite(item.latitude) || !Number.isFinite(item.longitude)) continue;
			const point: L.LatLngExpression = [item.latitude, item.longitude];
			coords.push(point);
			L.marker(point, { title: item.title })
				.bindPopup(buildPopupElement(item))
				.addTo(markersLayer);
		}
		if (fit && coords.length > 0) {
			suppressNextMoveEnd = true;
			map.fitBounds(L.latLngBounds(coords), { padding: [24, 24], maxZoom: 15 });
		}
	};

	renderMarkers(initialItems, initialItems.length > 0);

	const onState = (ev: Event): void => {
		const detail = (ev as CustomEvent<DirectoryStateEventDetail>).detail;
		if (!detail || detail.slug !== slug || !Array.isArray(detail.data?.items)) return;
		renderMarkers(detail.data.items, false);
	};
	window.addEventListener('iikiti:directory:state', onState);

	let moveTimer: ReturnType<typeof setTimeout> | null = null;
	const onMoveEnd = (): void => {
		if (!syncBounds) return;
		if (suppressNextMoveEnd) {
			suppressNextMoveEnd = false;
			return;
		}
		if (moveTimer) clearTimeout(moveTimer);
		moveTimer = setTimeout(() => {
			const b = map.getBounds();
			const bbox = `${b.getWest().toFixed(6)},${b.getSouth().toFixed(6)},${b.getEast().toFixed(6)},${b.getNorth().toFixed(6)}`;
			window.dispatchEvent(new CustomEvent('iikiti:directory:bbox', { detail: { slug, bbox } }));
		}, 300);
	};
	map.on('moveend', onMoveEnd);

	return () => {
		if (moveTimer) clearTimeout(moveTimer);
		window.removeEventListener('iikiti:directory:state', onState);
		map.off('moveend', onMoveEnd);
		map.remove();
	};
}
