/**
 * Pure helper functions for the non-destructive in-browser image editor:
 * recipe state management, aspect-ratio crop clamping, redaction helpers,
 * undo/redo history stack, variant slugification, and HTML5 canvas preview rendering.
 */

export const ASPECT_RATIO_PRESETS = [
	{ label: 'Free', value: 'free', ratio: null },
	{ label: '1:1 Square', value: '1:1', ratio: 1 },
	{ label: '4:3', value: '4:3', ratio: 4 / 3 },
	{ label: '3:2', value: '3:2', ratio: 3 / 2 },
	{ label: '16:9', value: '16:9', ratio: 16 / 9 },
	{ label: '9:16', value: '9:16', ratio: 9 / 16 },
	{ label: '4:5', value: '4:5', ratio: 4 / 5 },
	{ label: '21:9', value: '21:9', ratio: 21 / 9 },
];

export const WATERMARK_POSITIONS = [
	'top-left',
	'top-center',
	'top-right',
	'center-left',
	'center',
	'center-right',
	'bottom-left',
	'bottom-center',
	'bottom-right',
	'tile',
];

/**
 * Creates a clean default edit recipe matching server `ImageEditRecipe` v1.
 * @param {Partial<Record<string, any>>} [seed]
 */
export function createDefaultRecipe(seed = null) {
	const base = {
		version: 1,
		rotate: 0,
		flipH: false,
		flipV: false,
		aspectRatio: 'free',
		crop: null,
		redactions: [],
		watermark: null,
		output: {
			format: 'original',
			quality: 85,
			maxWidth: null,
			maxHeight: null,
		},
	};
	if (!seed || typeof seed !== 'object') {
		return base;
	}
	return cloneRecipe({
		...base,
		...seed,
		crop: seed.crop ? { ...seed.crop } : null,
		redactions: Array.isArray(seed.redactions) ? seed.redactions.map((r) => ({ ...r })) : [],
		watermark: seed.watermark ? { ...seed.watermark } : null,
		output: {
			...base.output,
			...(seed.output && typeof seed.output === 'object' ? seed.output : {}),
		},
	});
}

export function cloneRecipe(recipe) {
	return {
		version: 1,
		rotate: [0, 90, 180, 270].includes(Number(recipe?.rotate)) ? Number(recipe.rotate) : 0,
		flipH: Boolean(recipe?.flipH),
		flipV: Boolean(recipe?.flipV),
		aspectRatio: typeof recipe?.aspectRatio === 'string' ? recipe.aspectRatio : 'free',
		crop: recipe?.crop ? { ...recipe.crop } : null,
		redactions: Array.isArray(recipe?.redactions) ? recipe.redactions.map((r) => ({ ...r })) : [],
		watermark: recipe?.watermark ? { ...recipe.watermark } : null,
		output: {
			format: recipe?.output?.format ?? 'original',
			quality: Math.max(1, Math.min(100, Number(recipe?.output?.quality ?? 85) || 85)),
			maxWidth: recipe?.output?.maxWidth ? Number(recipe.output.maxWidth) : null,
			maxHeight: recipe?.output?.maxHeight ? Number(recipe.output.maxHeight) : null,
		},
	};
}

/**
 * Generates a valid server variant key starting with `edit_` (max 64 chars).
 * @param {string} label
 * @returns {string}
 */
export function slugifyEditKey(label) {
	const cleaned = String(label ?? '')
		.toLowerCase()
		.trim()
		.replace(/[^a-z0-9_-]+/g, '_')
		.replace(/_+/g, '_')
		.replace(/^[_-]+|[_-]+$/g, '');
	const slug = cleaned || 'custom';
	return `edit_${slug.slice(0, 58)}`;
}

/**
 * Clamps a normalized crop rectangle strictly within `[0, 1]` and enforces min size.
 * @param {{ x: number, y: number, width: number, height: number }} rect
 * @param {number} [minSize=0.01]
 */
export function clampNormalizedRect(rect, minSize = 0.01) {
	const w = Math.max(minSize, Math.min(1, Number(rect?.width ?? 1) || 1));
	const h = Math.max(minSize, Math.min(1, Number(rect?.height ?? 1) || 1));
	const x = Math.max(0, Math.min(1 - w, Number(rect?.x ?? 0) || 0));
	const y = Math.max(0, Math.min(1 - h, Number(rect?.y ?? 0) || 0));
	return {
		x: Number(x.toFixed(6)),
		y: Number(y.toFixed(6)),
		width: Number(w.toFixed(6)),
		height: Number(h.toFixed(6)),
	};
}

/**
 * Fits a centered normalized crop rectangle inside the rotated image matching `aspectRatio`.
 * @param {number} imgW
 * @param {number} imgH
 * @param {string} aspectRatio
 */
export function computeAspectCrop(imgW, imgH, aspectRatio) {
	const preset = ASPECT_RATIO_PRESETS.find((p) => p.value === aspectRatio);
	if (!preset || !preset.ratio || imgW <= 0 || imgH <= 0) {
		return null;
	}
	const srcRatio = imgW / imgH;
	const targetRatio = preset.ratio;

	let cropW = 1;
	let cropH = 1;
	if (srcRatio > targetRatio) {
		cropW = targetRatio / srcRatio;
	} else {
		cropH = srcRatio / targetRatio;
	}

	return clampNormalizedRect({
		x: (1 - cropW) / 2,
		y: (1 - cropH) / 2,
		width: cropW,
		height: cropH,
	});
}

/**
 * Returns rotated canvas dimensions for a source image.
 * @param {number} srcW
 * @param {number} srcH
 * @param {number} rotate
 */
export function getRotatedDimensions(srcW, srcH, rotate) {
	const swapped = rotate === 90 || rotate === 270;
	return {
		width: swapped ? srcH : srcW,
		height: swapped ? srcW : srcH,
	};
}

/**
 * Lightweight immutable undo/redo history stack for editor recipes.
 * @param {any} initialState
 * @param {number} [maxDepth=30]
 */
export function createHistoryStack(initialState, maxDepth = 30) {
	let stack = [cloneRecipe(initialState)];
	let index = 0;

	return {
		get current() {
			return cloneRecipe(stack[index]);
		},
		get canUndo() {
			return index > 0;
		},
		get canRedo() {
			return index < stack.length - 1;
		},
		push(nextState) {
			const cloned = cloneRecipe(nextState);
			stack = stack.slice(0, index + 1);
			stack.push(cloned);
			if (stack.length > maxDepth) {
				stack.shift();
			} else {
				index += 1;
			}
			return cloneRecipe(stack[index]);
		},
		undo() {
			if (index > 0) {
				index -= 1;
			}
			return cloneRecipe(stack[index]);
		},
		redo() {
			if (index < stack.length - 1) {
				index += 1;
			}
			return cloneRecipe(stack[index]);
		},
		reset(state) {
			stack = [cloneRecipe(state)];
			index = 0;
			return cloneRecipe(stack[0]);
		},
	};
}

/**
 * Renders a recipe onto a target `<canvas>` element in the exact same pipeline order
 * as PHP `ImageEditRenderer`: rotate/flip -> crop -> redactions -> watermark.
 *
 * @param {HTMLCanvasElement} canvas
 * @param {CanvasImageSource & { naturalWidth?: number, naturalHeight?: number, width: number, height: number }} sourceImage
 * @param {ReturnType<typeof createDefaultRecipe>} recipe
 * @param {CanvasImageSource & { naturalWidth?: number, naturalHeight?: number, width: number, height: number } | null} [watermarkImage]
 * @param {{ applyCrop?: boolean, maxPreviewSize?: number }} [options]
 */
export function renderRecipeToCanvas(canvas, sourceImage, recipe, watermarkImage = null, options = {}) {
	const ctx = canvas?.getContext?.('2d');
	if (!ctx || !sourceImage) {
		return { width: 0, height: 0 };
	}

	const rawW = Number(sourceImage.naturalWidth ?? sourceImage.width) || 1;
	const rawH = Number(sourceImage.naturalHeight ?? sourceImage.height) || 1;
	const rotate = [0, 90, 180, 270].includes(recipe.rotate) ? recipe.rotate : 0;
	const rotDims = getRotatedDimensions(rawW, rawH, rotate);

	const applyCrop = options.applyCrop !== false && Boolean(recipe.crop);
	const crop = applyCrop
		? clampNormalizedRect(recipe.crop)
		: { x: 0, y: 0, width: 1, height: 1 };

	const cropW = Math.max(1, Math.round(crop.width * rotDims.width));
	const cropH = Math.max(1, Math.round(crop.height * rotDims.height));

	const maxPreview = options.maxPreviewSize ?? 1200;
	const scale = Math.min(1, maxPreview / Math.max(cropW, cropH));
	const outW = Math.max(1, Math.round(cropW * scale));
	const outH = Math.max(1, Math.round(cropH * scale));

	canvas.width = outW;
	canvas.height = outH;

	// Step 1: draw rotated & flipped full image onto an offscreen canvas.
	const rotCanvas = document.createElement('canvas');
	const rotScale = Math.min(1, maxPreview / Math.max(rotDims.width, rotDims.height));
	rotCanvas.width = Math.max(1, Math.round(rotDims.width * rotScale));
	rotCanvas.height = Math.max(1, Math.round(rotDims.height * rotScale));
	const rotCtx = rotCanvas.getContext('2d');
	if (rotCtx) {
		rotCtx.save();
		rotCtx.translate(rotCanvas.width / 2, rotCanvas.height / 2);
		// Scale BEFORE rotate so post-multiplied matrix applies rotate THEN flip (matching ImageMagick left-to-right).
		rotCtx.scale(recipe.flipH ? -1 : 1, recipe.flipV ? -1 : 1);
		rotCtx.rotate((rotate * Math.PI) / 180);
		const drawW = rawW * rotScale;
		const drawH = rawH * rotScale;
		rotCtx.drawImage(sourceImage, -drawW / 2, -drawH / 2, drawW, drawH);
		rotCtx.restore();
	}

	// Step 2: crop onto final canvas.
	ctx.clearRect(0, 0, outW, outH);
	ctx.drawImage(
		rotCanvas,
		crop.x * rotCanvas.width,
		crop.y * rotCanvas.height,
		crop.width * rotCanvas.width,
		crop.height * rotCanvas.height,
		0,
		0,
		outW,
		outH,
	);

	// Step 3: apply redactions (transform into crop sub-rect when applyCrop is false so previews align).
	const redactions = Array.isArray(recipe.redactions) ? recipe.redactions : [];
	const activeCropBox = !applyCrop && recipe.crop ? clampNormalizedRect(recipe.crop) : null;
	const selectedRedactionIdx = typeof options.selectedRedactionIdx === 'number' ? options.selectedRedactionIdx : -1;
	for (let idx = 0; idx < redactions.length; idx += 1) {
		const r = redactions[idx];
		const baseX = activeCropBox ? activeCropBox.x + r.x * activeCropBox.width : r.x;
		const baseY = activeCropBox ? activeCropBox.y + r.y * activeCropBox.height : r.y;
		const baseW = activeCropBox ? r.width * activeCropBox.width : r.width;
		const baseH = activeCropBox ? r.height * activeCropBox.height : r.height;
		const rx = Math.round(baseX * outW);
		const ry = Math.round(baseY * outH);
		const rw = Math.max(1, Math.round(baseW * outW));
		const rh = Math.max(1, Math.round(baseH * outH));
		const strength = Math.max(1, Math.min(100, Number(r.strength ?? 40) || 40));

		if (r.mode === 'solid') {
			ctx.save();
			ctx.fillStyle = r.color || '#000000';
			ctx.fillRect(rx, ry, rw, rh);
			ctx.restore();
		} else if (r.mode === 'blur') {
			const blurPx = Math.max(3, Math.round((strength / 100) * 20));
			ctx.save();
			ctx.beginPath();
			ctx.rect(rx, ry, rw, rh);
			ctx.clip();
			ctx.filter = `blur(${blurPx}px)`;
			ctx.drawImage(canvas, 0, 0);
			ctx.restore();
		} else if (r.mode === 'pixelate') {
			const blockSize = Math.max(3, Math.round(2 + (strength / 100) * 18));
			const tinyW = Math.max(1, Math.round(rw / blockSize));
			const tinyH = Math.max(1, Math.round(rh / blockSize));
			const temp = document.createElement('canvas');
			temp.width = tinyW;
			temp.height = tinyH;
			const tCtx = temp.getContext('2d');
			if (tCtx) {
				tCtx.drawImage(canvas, rx, ry, rw, rh, 0, 0, tinyW, tinyH);
				ctx.save();
				ctx.imageSmoothingEnabled = false;
				ctx.drawImage(temp, 0, 0, tinyW, tinyH, rx, ry, rw, rh);
				ctx.restore();
			}
		}

		if (idx === selectedRedactionIdx) {
			ctx.save();
			ctx.strokeStyle = '#f59e0b';
			ctx.lineWidth = 2;
			ctx.setLineDash([4, 3]);
			ctx.strokeRect(rx + 1, ry + 1, Math.max(1, rw - 2), Math.max(1, rh - 2));
			ctx.restore();
		}
	}

	// Step 4: apply watermark preview.
	const wm = recipe.watermark;
	if (wm && (wm.type === 'text' || wm.type === 'image')) {
		const opacity = Math.max(0.05, Math.min(1, Number(wm.opacity ?? 0.5) || 0.5));
		const wmScale = Math.max(0.05, Math.min(1, Number(wm.scale ?? 0.25) || 0.25));
		const marginPx = Math.round((Number(wm.margin ?? 0.04) || 0) * Math.min(outW, outH));
		const position = wm.position || 'bottom-right';

		ctx.save();
		ctx.globalAlpha = opacity;

		if (wm.type === 'text' && wm.text) {
			const fontSize = Math.max(10, Math.round(outW * wmScale * 0.18));
			ctx.font = `600 ${fontSize}px system-ui, sans-serif`;
			ctx.fillStyle = wm.color || '#ffffff';

			if (position === 'tile') {
				const stepX = Math.max(fontSize * 4, Math.round(outW / 3));
				const stepY = Math.max(fontSize * 3, Math.round(outH / 3));
				ctx.textAlign = 'left';
				ctx.textBaseline = 'middle';
				for (let ty = Math.round(stepY / 2); ty < outH; ty += stepY) {
					for (let tx = Math.round(stepX / 3); tx < outW; tx += stepX) {
						ctx.save();
						ctx.translate(tx, ty);
						ctx.rotate((-25 * Math.PI) / 180);
						ctx.fillText(wm.text, 0, 0);
						ctx.restore();
					}
				}
			} else {
				const metrics = ctx.measureText(wm.text);
				const pos = resolveAnchorPoint(position, outW, outH, metrics.width, fontSize, marginPx);
				ctx.textAlign = 'left';
				ctx.textBaseline = 'top';
				ctx.fillText(wm.text, pos.x, pos.y);
			}
		} else if (wm.type === 'image' && watermarkImage) {
			const wmSrcW = Number(watermarkImage.naturalWidth ?? watermarkImage.width) || 1;
			const wmSrcH = Number(watermarkImage.naturalHeight ?? watermarkImage.height) || 1;
			const wmMax = Math.max(16, Math.round(outW * wmScale));
			const wmRatio = Math.min(1, wmMax / Math.max(wmSrcW, wmSrcH));
			const wmW = Math.max(1, Math.round(wmSrcW * wmRatio));
			const wmH = Math.max(1, Math.round(wmSrcH * wmRatio));

			if (position === 'tile') {
				const stepX = Math.max(wmW + 32, Math.round(outW / 3));
				const stepY = Math.max(wmH + 32, Math.round(outH / 3));
				for (let ty = 0; ty < outH; ty += stepY) {
					for (let tx = 0; tx < outW; tx += stepX) {
						ctx.drawImage(watermarkImage, tx, ty, wmW, wmH);
					}
				}
			} else {
				const pos = resolveAnchorPoint(position, outW, outH, wmW, wmH, marginPx);
				ctx.drawImage(watermarkImage, pos.x, pos.y, wmW, wmH);
			}
		}

		ctx.restore();
	}

	return { width: outW, height: outH };
}

function resolveAnchorPoint(position, canvasW, canvasH, itemW, itemH, margin) {
	let x = margin;
	let y = margin;

	if (position.endsWith('center') || position === 'center') {
		x = Math.round((canvasW - itemW) / 2);
	} else if (position.endsWith('right')) {
		x = canvasW - itemW - margin;
	}

	if (position.startsWith('center')) {
		y = Math.round((canvasH - itemH) / 2);
	} else if (position.startsWith('bottom')) {
		y = canvasH - itemH - margin;
	}

	return { x, y };
}
