import { describe, expect, test } from 'bun:test';
import {
	computeDhashFromLuminanceGrid,
	computeDhashFromPixels,
	computeImagePerceptualHashes,
	computePhashFromLuminanceGrid,
	computePhashFromPixels,
} from '../../assets/svelte/shared/lib/perceptualHash.js';

describe('perceptualHash helpers', () => {
	test('computes deterministic non-symmetric dHash and pHash matching PHP vectors', () => {
		const grid = [];
		for (let y = 0; y < 8; y += 1) {
			const row = [];
			for (let x = 0; x < 9; x += 1) {
				row.push(9 - x);
			}
			grid.push(row);
		}
		expect(computeDhashFromLuminanceGrid(grid)).toBe('ffffffffffffffff');

		const dGrid = [];
		for (let y = 0; y < 8; y += 1) {
			const row = [];
			for (let x = 0; x < 9; x += 1) {
				row.push((x * 37 + y * 19 + (x > 4 ? 50 : 0)) % 256);
			}
			dGrid.push(row);
		}
		expect(computeDhashFromLuminanceGrid(dGrid)).toBe('0404080808081010');

		const pGrid = [];
		for (let y = 0; y < 32; y += 1) {
			const row = [];
			for (let x = 0; x < 32; x += 1) {
				row.push((x * 7 + y * 13 + (x > 15 ? 40 : 0) + (y > 12 ? 30 : 0)) % 256);
			}
			pGrid.push(row);
		}
		expect(computePhashFromLuminanceGrid(pGrid)).toBe('c61d4711b7ecc724');
	});

	test('returns null gracefully for non-images and missing files', async () => {
		expect(await computeImagePerceptualHashes(null)).toBeNull();
		expect(await computeImagePerceptualHashes(new Blob(['hi'], { type: 'text/plain' }))).toBeNull();
	});

	test('computes valid 16-char hex dHash and pHash from RGBA pixels', () => {
		const w = 32;
		const h = 32;
		const rgba = new Uint8ClampedArray(w * h * 4);
		for (let y = 0; y < h; y += 1) {
			for (let x = 0; x < w; x += 1) {
				const idx = (y * w + x) * 4;
				rgba[idx] = Math.round((x / (w - 1)) * 255);
				rgba[idx + 1] = Math.round((y / (h - 1)) * 255);
				rgba[idx + 2] = 128;
				rgba[idx + 3] = 255;
			}
		}
		const dhash = computeDhashFromPixels(rgba, w, h);
		const phash = computePhashFromPixels(rgba, w, h);
		expect(dhash).toMatch(/^[a-f0-9]{16}$/);
		expect(phash).toMatch(/^[a-f0-9]{16}$/);
		expect(dhash).toBe(computeDhashFromPixels(rgba, w, h));
		expect(phash).toBe(computePhashFromPixels(rgba, w, h));
	});
});
