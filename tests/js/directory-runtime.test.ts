import { describe, expect, it } from 'bun:test';
import { Window } from 'happy-dom';

const win = new Window({ url: 'https://example.org' });
(globalThis as unknown as Record<string, unknown>).window = win;
(globalThis as unknown as Record<string, unknown>).document = win.document;
(globalThis as unknown as Record<string, unknown>).navigator = win.navigator;

const { buildQueryParams, isSafeInternalPath } = await import(
	'../../plugins/iikiti-directory/assets/frontend/directory'
);
const { resolveSafeAssetBase, resolveSafeTileUrl, stripHtml } = await import(
	'../../plugins/iikiti-directory/assets/frontend/map-leaflet'
);

describe('iikiti-directory frontend security & query helpers', () => {
	it('rejects javascript:, external, and protocol-relative paths', () => {
		expect(isSafeInternalPath('/listings/coffee')).toBe(true);
		expect(isSafeInternalPath('//evil.example/x')).toBe(false);
		expect(isSafeInternalPath('javascript:alert(1)')).toBe(false);
		expect(isSafeInternalPath('https://evil.example/x')).toBe(false);
		expect(isSafeInternalPath(null)).toBe(false);
	});

	it('serializes multi-select filters and bbox into query params', () => {
		const params = buildQueryParams({
			q: 'coffee',
			sort: 'title_asc',
			page: 2,
			limit: 12,
			bbox: '-75,40,-73,41',
			filters: { city: ['NYC', 'LA'] },
		});
		expect(params.get('q')).toBe('coffee');
		expect(params.get('sort')).toBe('title_asc');
		expect(params.get('page')).toBe('2');
		expect(params.get('limit')).toBe('12');
		expect(params.get('bbox')).toBe('-75,40,-73,41');
		expect(params.getAll('f[city][]')).toEqual(['NYC', 'LA']);
	});

	it('hardens leaflet asset base, tile credentials, and attribution HTML', () => {
		expect(resolveSafeAssetBase('//evil.example/leaflet')).toBe('/plugin-assets/iikiti-directory/dist/leaflet');
		expect(resolveSafeAssetBase('https://evil.example/leaflet')).toBe('/plugin-assets/iikiti-directory/dist/leaflet');
		expect(resolveSafeAssetBase('/plugin-assets/custom/leaflet/')).toBe('/plugin-assets/custom/leaflet');
		expect(resolveSafeTileUrl('https://user:pass@tiles.example.org/{z}/{x}/{y}.png')).toBe('https://tile.openstreetmap.org/{z}/{x}/{y}.png');
		expect(stripHtml('<img src=x onerror=alert(1)>OpenStreetMap')).toBe('OpenStreetMap');
	});
});
