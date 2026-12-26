/**
 * Pure JavaScript perceptual image hashing (64-bit dHash & DCT-II pHash)
 * with exact algorithmic parity against PHP `PerceptualHashEncoder`.
 */

const DHASH_WIDTH = 9;
const DHASH_HEIGHT = 8;
const PHASH_SIZE = 32;
const PHASH_DCT_SIZE = 8;

let cosineTable = null;

function getCosineTable() {
	if (cosineTable !== null) {
		return cosineTable;
	}
	const table = [];
	for (let k = 0; k < PHASH_DCT_SIZE; k += 1) {
		const row = new Float64Array(PHASH_SIZE);
		for (let i = 0; i < PHASH_SIZE; i += 1) {
			row[i] = Math.cos((Math.PI * (2 * i + 1) * k) / (2 * PHASH_SIZE));
		}
		table.push(row);
	}
	cosineTable = table;
	return table;
}

/**
 * Converts RGB (0..255) to perceptual grayscale luminance (ITU-R BT.601).
 * @param {number} r
 * @param {number} g
 * @param {number} b
 * @returns {number}
 */
export function rgbToLuminance(r, g, b) {
	return 0.299 * r + 0.587 * g + 0.114 * b;
}

/**
 * Converts a 9x8 grayscale luminance grid (rows `[0..7][0..8]`) into a 16-char lowercase hex dHash.
 * @param {number[][]} grid
 * @returns {string}
 */
export function computeDhashFromLuminanceGrid(grid) {
	let hex = '';
	let nibble = 0;
	let bitCount = 0;

	for (let y = 0; y < DHASH_HEIGHT; y += 1) {
		const row = grid[y];
		for (let x = 0; x < DHASH_HEIGHT; x += 1) {
			const bit = row[x] > row[x + 1] ? 1 : 0;
			nibble = (nibble << 1) | bit;
			bitCount += 1;
			if (bitCount === 4) {
				hex += nibble.toString(16);
				nibble = 0;
				bitCount = 0;
			}
		}
	}

	return hex;
}

/**
 * Converts a 32x32 grayscale luminance grid into a 16-char lowercase hex DCT-II pHash.
 * @param {number[][]} grid
 * @returns {string}
 */
export function computePhashFromLuminanceGrid(grid) {
	const cos = getCosineTable();
	const rowTransformed = new Array(PHASH_SIZE);

	for (let y = 0; y < PHASH_SIZE; y += 1) {
		const row = grid[y];
		const outRow = new Float64Array(PHASH_DCT_SIZE);
		for (let u = 0; u < PHASH_DCT_SIZE; u += 1) {
			let sum = 0;
			const cosU = cos[u];
			for (let x = 0; x < PHASH_SIZE; x += 1) {
				sum += row[x] * cosU[x];
			}
			outRow[u] = sum;
		}
		rowTransformed[y] = outRow;
	}

	const coeffs = [];
	const acCoeffs = [];
	for (let v = 0; v < PHASH_DCT_SIZE; v += 1) {
		const cosV = cos[v];
		for (let u = 0; u < PHASH_DCT_SIZE; u += 1) {
			let sum = 0;
			for (let y = 0; y < PHASH_SIZE; y += 1) {
				sum += rowTransformed[y][u] * cosV[y];
			}
			coeffs.push(sum);
			if (!(u === 0 && v === 0)) {
				acCoeffs.push(sum);
			}
		}
	}

	acCoeffs.sort((a, b) => a - b);
	const median = acCoeffs[31];

	let hex = '';
	let nibble = 0;
	let bitCount = 0;
	for (let i = 0; i < coeffs.length; i += 1) {
		const bit = coeffs[i] > median ? 1 : 0;
		nibble = (nibble << 1) | bit;
		bitCount += 1;
		if (bitCount === 4) {
			hex += nibble.toString(16);
			nibble = 0;
			bitCount = 0;
		}
	}

	return hex;
}

/**
 * Computes a 64-bit dHash directly from an RGBA pixel buffer (e.g. `ImageData.data`).
 * Resamples with bilinear-like box averaging when dimensions differ from 9x8.
 * @param {Uint8ClampedArray|number[]} rgba
 * @param {number} width
 * @param {number} height
 * @returns {string}
 */
export function computeDhashFromPixels(rgba, width, height) {
	const grid = resampleLuminanceGrid(rgba, width, height, DHASH_WIDTH, DHASH_HEIGHT);
	return computeDhashFromLuminanceGrid(grid);
}

/**
 * Computes a 64-bit pHash directly from an RGBA pixel buffer (e.g. `ImageData.data`).
 * @param {Uint8ClampedArray|number[]} rgba
 * @param {number} width
 * @param {number} height
 * @returns {string}
 */
export function computePhashFromPixels(rgba, width, height) {
	const grid = resampleLuminanceGrid(rgba, width, height, PHASH_SIZE, PHASH_SIZE);
	return computePhashFromLuminanceGrid(grid);
}

/**
 * @param {Uint8ClampedArray|number[]} rgba
 * @param {number} srcW
 * @param {number} srcH
 * @param {number} dstW
 * @param {number} dstH
 * @returns {number[][]}
 */
function resampleLuminanceGrid(rgba, srcW, srcH, dstW, dstH) {
	const grid = new Array(dstH);
	for (let y = 0; y < dstH; y += 1) {
		const row = new Array(dstW);
		const sy0 = Math.floor((y * srcH) / dstH);
		const sy1 = Math.max(sy0 + 1, Math.floor(((y + 1) * srcH) / dstH));
		for (let x = 0; x < dstW; x += 1) {
			const sx0 = Math.floor((x * srcW) / dstW);
			const sx1 = Math.max(sx0 + 1, Math.floor(((x + 1) * srcW) / dstW));
			let sum = 0;
			let count = 0;
			for (let sy = sy0; sy < sy1 && sy < srcH; sy += 1) {
				for (let sx = sx0; sx < sx1 && sx < srcW; sx += 1) {
					const idx = (sy * srcW + sx) * 4;
					const alpha = (rgba[idx + 3] ?? 255) / 255;
					// Composite against white background matching PHP PerceptualHashEncoder.
					const r = rgba[idx] * alpha + 255 * (1 - alpha);
					const g = rgba[idx + 1] * alpha + 255 * (1 - alpha);
					const b = rgba[idx + 2] * alpha + 255 * (1 - alpha);
					sum += rgbToLuminance(r, g, b);
					count += 1;
				}
			}
			row[x] = count > 0 ? sum / count : 255;
		}
		grid[y] = row;
	}
	return grid;
}

/**
 * Computes `{ dhash, phash }` from a browser `File` / `Blob` image.
 * Returns `null` gracefully for non-images or when decoding is unsupported.
 * @param {File|Blob} file
 * @returns {Promise<{ dhash: string, phash: string } | null>}
 */
export async function computeImagePerceptualHashes(file) {
	if (!file || typeof file !== 'object') {
		return null;
	}
	const type = String(file.type ?? '').toLowerCase();
	if (type && !type.startsWith('image/')) {
		return null;
	}
	if (typeof document === 'undefined') {
		return null;
	}

	let bitmap = null;
	let objectUrl = null;
	let drawSource = null;

	try {
		if (typeof createImageBitmap === 'function') {
			try {
				bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
				drawSource = bitmap;
			} catch {
				bitmap = null;
			}
		}

		if (!drawSource && typeof Image === 'function' && typeof URL?.createObjectURL === 'function') {
			objectUrl = URL.createObjectURL(file);
			drawSource = await new Promise((resolve, reject) => {
				const img = new Image();
				img.onload = () => resolve(img);
				img.onerror = () => reject(new Error('Image decode failed'));
				img.src = objectUrl;
			});
		}

		if (!drawSource) {
			return null;
		}

		const sample = (w, h) => {
			const canvas = document.createElement('canvas');
			canvas.width = w;
			canvas.height = h;
			const ctx = canvas.getContext('2d');
			if (!ctx) {
				throw new Error('2D canvas unavailable');
			}
			ctx.fillStyle = '#ffffff';
			ctx.fillRect(0, 0, w, h);
			ctx.drawImage(drawSource, 0, 0, w, h);
			return ctx.getImageData(0, 0, w, h).data;
		};

		const dhashPixels = sample(DHASH_WIDTH, DHASH_HEIGHT);
		const phashPixels = sample(PHASH_SIZE, PHASH_SIZE);

		return {
			dhash: computeDhashFromPixels(dhashPixels, DHASH_WIDTH, DHASH_HEIGHT),
			phash: computePhashFromPixels(phashPixels, PHASH_SIZE, PHASH_SIZE),
		};
	} catch {
		return null;
	} finally {
		if (bitmap && typeof bitmap.close === 'function') {
			bitmap.close();
		}
		if (objectUrl && typeof URL?.revokeObjectURL === 'function') {
			URL.revokeObjectURL(objectUrl);
		}
	}
}
