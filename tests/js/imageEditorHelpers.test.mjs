import { describe, expect, test } from 'bun:test';
import {
	clampNormalizedRect,
	computeAspectCrop,
	createDefaultRecipe,
	createHistoryStack,
	getRotatedDimensions,
	slugifyEditKey,
} from '../../assets/svelte/shared/lib/imageEditorHelpers.js';

describe('imageEditorHelpers', () => {
	test('slugifies variant keys with edit_ prefix', () => {
		expect(slugifyEditKey('Hero 16:9 Crop!')).toBe('edit_hero_16_9_crop');
		expect(slugifyEditKey('   ')).toBe('edit_custom');
		expect(slugifyEditKey('a'.repeat(100)).length).toBeLessThanOrEqual(63);
	});

	test('clamps normalized crop rects strictly inside [0, 1]', () => {
		const clamped = clampNormalizedRect({ x: 0.8, y: -0.2, width: 0.5, height: 0.4 });
		expect(clamped.x).toBe(0.5);
		expect(clamped.y).toBe(0);
		expect(clamped.width).toBe(0.5);
		expect(clamped.height).toBe(0.4);
	});

	test('computes centered aspect-ratio crop and rotated dimensions', () => {
		const square = computeAspectCrop(2000, 1000, '1:1');
		expect(square).toEqual({ x: 0.25, y: 0, width: 0.5, height: 1 });
		expect(getRotatedDimensions(800, 600, 90)).toEqual({ width: 600, height: 800 });
	});

	test('manages undo/redo/reset history stack cleanly', () => {
		const stack = createHistoryStack(createDefaultRecipe());
		expect(stack.canUndo).toBe(false);
		expect(stack.canRedo).toBe(false);

		stack.push({ ...stack.current, rotate: 90 });
		stack.push({ ...stack.current, rotate: 180 });
		expect(stack.canUndo).toBe(true);
		expect(stack.undo().rotate).toBe(90);
		expect(stack.canRedo).toBe(true);
		expect(stack.redo().rotate).toBe(180);
		expect(stack.reset(createDefaultRecipe()).rotate).toBe(0);
		expect(stack.canUndo).toBe(false);
	});
});
