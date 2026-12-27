import { describe, expect, it } from 'bun:test';
import { Window } from 'happy-dom';

const win = new Window({ url: 'https://example.org' });
(globalThis as unknown as Record<string, unknown>).window = win;
(globalThis as unknown as Record<string, unknown>).document = win.document;
(globalThis as unknown as Record<string, unknown>).navigator = win.navigator;

const { resolveCenter, resolveSafeTileUrl, resolveZoom } = await import(
	'../../plugins/iikiti-directory/assets/frontend/map-leaflet'
);

describe('iikiti-directory map-leaflet helpers', () => {
	it('enforces HTTPS tile URLs and falls back to OpenStreetMap', () => {
		expect(resolveSafeTileUrl('https://tiles.example.org/{z}/{x}/{y}.png')).toBe('https://tiles.example.org/{z}/{x}/{y}.png');
		expect(resolveSafeTileUrl('http://insecure.example.org/{z}/{x}/{y}.png')).toBe('https://tile.openstreetmap.org/{z}/{x}/{y}.png');
		expect(resolveSafeTileUrl(undefined)).toBe('https://tile.openstreetmap.org/{z}/{x}/{y}.png');
	});

	it('clamps zoom levels and validates center coordinates', () => {
		expect(resolveZoom(12.4)).toBe(12);
		expect(resolveZoom(99)).toBe(19);
		expect(resolveZoom(-5)).toBe(1);
		expect(resolveZoom('invalid')).toBe(10);

		expect(resolveCenter([40.7128, -74.006])).toEqual([40.7128, -74.006]);
		expect(resolveCenter([999, 0])).toEqual([39.8283, -98.5795]);
		expect(resolveCenter(null)).toEqual([39.8283, -98.5795]);
	});
});
