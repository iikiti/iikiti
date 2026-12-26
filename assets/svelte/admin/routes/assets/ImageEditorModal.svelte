<script lang="ts">
	import { untrack } from 'svelte';
	import ModalDialog from '$components/ModalDialog.svelte';
	import MediaPickerModal from '$components/MediaPickerModal.svelte';
	import LoadingState from '$components/LoadingState.svelte';
	import type { ApiClient } from '$lib/api';
	import {
		ASPECT_RATIO_PRESETS,
		WATERMARK_POSITIONS,
		clampNormalizedRect,
		computeAspectCrop,
		createDefaultRecipe,
		createHistoryStack,
		getRotatedDimensions,
		renderRecipeToCanvas,
		slugifyEditKey,
	} from '$lib/imageEditorHelpers.js';

	type ToolMode = 'crop' | 'redact' | 'watermark' | 'output';
	const TOOL_TABS: Array<{ id: ToolMode; label: string }> = [
		{ id: 'crop', label: 'Crop & Rotate' },
		{ id: 'redact', label: 'Redact' },
		{ id: 'watermark', label: 'Watermark' },
		{ id: 'output', label: 'Output' },
	];

	interface Props {
		api: ApiClient;
		asset: any;
		open: boolean;
		initialVariant?: {
			key: string;
			editLabel?: string | null;
			editRecipe?: Record<string, any> | null;
		} | null;
		onClose: () => void;
		onSaved: (updatedAsset: any, variantKey: string) => void;
		onSavedAsNew?: (newAsset: any) => void;
	}

	let {
		api,
		asset,
		open,
		initialVariant = null,
		onClose,
		onSaved,
		onSavedAsNew,
	}: Props = $props();

	let activeTool = $state<ToolMode>('crop');
	let canvasEl = $state<HTMLCanvasElement | null>(null);
	let sourceImg = $state<HTMLImageElement | null>(null);
	let watermarkImg = $state<HTMLImageElement | null>(null);
	let watermarkMeta = $state<{ id: number; title: string; thumbnailUrl: string } | null>(null);
	let watermarkError = $state('');
	let watermarkPickerOpen = $state(false);
	let loadError = $state('');
	let saveError = $state('');
	let saving = $state(false);
	let savingAsNew = $state(false);

	let label = $state('Edited variant');
	let variantKey = $state('edit_edited_variant');
	let variantKeyTouched = $state(false);
	let newAssetTitle = $state('');

	let recipe = $state(createDefaultRecipe());
	let history = createHistoryStack(createDefaultRecipe());
	let canUndo = $state(false);
	let canRedo = $state(false);

	// Redaction drawing state
	let redactionMode = $state<'solid' | 'blur' | 'pixelate'>('blur');
	let redactionColor = $state('#000000');
	let redactionStrength = $state(50);
	let selectedRedactionIdx = $state<number | null>(null);
	let dragging = $state(false);
	let dragStart = $state<{ x: number; y: number } | null>(null);
	let dragCurrent = $state<{ x: number; y: number } | null>(null);

	// Watermark form state (live-previewed separately from undo stack)
	let wmType = $state<'none' | 'text' | 'image'>('none');
	let wmText = $state('© iikiti');
	let wmColor = $state('#ffffff');
	let wmAssetId = $state('');
	let wmOpacity = $state(0.5);
	let wmScale = $state(0.25);
	let wmPosition = $state('bottom-right');
	let wmMargin = $state(0.04);

	const variantKeyValid = $derived(/^edit_[a-z0-9][a-z0-9_-]{0,58}$/.test(variantKey.trim()));
	const qualityEnabled = $derived(recipe.output.format === 'jpeg' || recipe.output.format === 'webp' || recipe.output.format === 'avif');
	const estimatedDims = $derived.by(() => {
		if (!sourceImg) return null;
		const rot = getRotatedDimensions(sourceImg.naturalWidth, sourceImg.naturalHeight, recipe.rotate);
		const crop = recipe.crop ?? { x: 0, y: 0, width: 1, height: 1 };
		let w = Math.max(1, Math.round(rot.width * crop.width));
		let h = Math.max(1, Math.round(rot.height * crop.height));
		const maxW = recipe.output.maxWidth ?? 4096;
		const maxH = recipe.output.maxHeight ?? 4096;
		if (w > maxW || h > maxH) {
			const s = Math.min(maxW / w, maxH / h);
			w = Math.max(1, Math.round(w * s));
			h = Math.max(1, Math.round(h * s));
		}
		return { width: w, height: h };
	});

	const liveRecipe = $derived.by(() => {
		const wmDraft = buildWatermarkDraft();
		if (wmType === 'none') {
			return { ...recipe, watermark: null };
		}
		return wmDraft ? { ...recipe, watermark: wmDraft } : recipe;
	});

	function buildWatermarkDraft() {
		if (wmType === 'none') return null;
		if (wmType === 'text') {
			if (!wmText.trim()) return null;
			return {
				type: 'text' as const,
				text: wmText.trim(),
				color: wmColor,
				opacity: wmOpacity,
				position: wmPosition,
				scale: wmScale,
				margin: wmMargin,
			};
		}
		const parsedId = Number(wmAssetId);
		if (Number.isInteger(parsedId) && parsedId > 0) {
			return {
				type: 'image' as const,
				assetId: parsedId,
				opacity: wmOpacity,
				position: wmPosition,
				scale: wmScale,
				margin: wmMargin,
			};
		}
		return null;
	}

	function syncHistoryFlags() {
		canUndo = history.canUndo;
		canRedo = history.canRedo;
	}

	function commitRecipe(next: ReturnType<typeof createDefaultRecipe>) {
		recipe = history.push(next);
		syncHistoryFlags();
	}

	function handleUndo() {
		if (!canUndo) return;
		recipe = history.undo();
		syncWatermarkFields();
		syncHistoryFlags();
	}

	function handleRedo() {
		if (!canRedo) return;
		recipe = history.redo();
		syncWatermarkFields();
		syncHistoryFlags();
	}

	function handleReset() {
		const fresh = createDefaultRecipe();
		recipe = history.reset(fresh);
		selectedRedactionIdx = null;
		watermarkMeta = null;
		watermarkError = '';
		syncWatermarkFields();
		syncHistoryFlags();
	}

	function syncWatermarkFields() {
		const wm = recipe.watermark;
		if (!wm) {
			wmType = 'none';
			return;
		}
		wmType = wm.type === 'image' ? 'image' : 'text';
		wmOpacity = Number(wm.opacity ?? 0.5);
		wmScale = Number(wm.scale ?? 0.25);
		wmPosition = String(wm.position ?? 'bottom-right');
		wmMargin = Number(wm.margin ?? 0.04);
		if (wm.type === 'text') {
			wmText = String(wm.text ?? '');
			wmColor = String(wm.color ?? '#ffffff');
		} else if (wm.type === 'image') {
			wmAssetId = wm.assetId ? String(wm.assetId) : '';
		}
	}

	function applyWatermarkToRecipe() {
		const draft = buildWatermarkDraft();
		if (wmType === 'none') {
			commitRecipe({ ...recipe, watermark: null });
			return;
		}
		if (draft) {
			commitRecipe({ ...recipe, watermark: draft });
		}
	}

	function handleLabelInput(val: string) {
		label = val;
		if (!variantKeyTouched && !initialVariant) {
			variantKey = slugifyEditKey(val);
		}
	}

	function handleTabKeydown(event: KeyboardEvent, idx: number) {
		let nextIdx = idx;
		if (event.key === 'ArrowRight') nextIdx = (idx + 1) % TOOL_TABS.length;
		else if (event.key === 'ArrowLeft') nextIdx = (idx - 1 + TOOL_TABS.length) % TOOL_TABS.length;
		else if (event.key === 'Home') nextIdx = 0;
		else if (event.key === 'End') nextIdx = TOOL_TABS.length - 1;
		else return;
		event.preventDefault();
		const nextTab = TOOL_TABS[nextIdx];
		activeTool = nextTab.id;
		document.getElementById(`dam-editor-tab-${nextTab.id}`)?.focus();
	}

	function handleWindowKeydown(event: KeyboardEvent) {
		if (!open) return;
		const tag = (event.target as HTMLElement | null)?.tagName?.toLowerCase();
		if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
		if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'z') {
			event.preventDefault();
			if (event.shiftKey) handleRedo();
			else handleUndo();
		}
	}

	// Initialize modal state whenever opened
	let wasOpen = false;
	$effect(() => {
		if (open && !wasOpen) {
			wasOpen = true;
			untrack(() => {
				saveError = '';
				loadError = '';
				watermarkError = '';
				selectedRedactionIdx = null;
				const seed = initialVariant?.editRecipe
					? createDefaultRecipe(initialVariant.editRecipe)
					: createDefaultRecipe();
				recipe = history.reset(seed);
				syncWatermarkFields();
				syncHistoryFlags();
				if (initialVariant) {
					label = initialVariant.editLabel || initialVariant.key;
					variantKey = initialVariant.key;
					variantKeyTouched = true;
				} else {
					label = 'Edited variant';
					variantKey = 'edit_edited_variant';
					variantKeyTouched = false;
				}
				newAssetTitle = `${asset?.title || 'Image'} (Edited)`;

				if (asset?.publicToken) {
					const img = new Image();
					img.crossOrigin = 'anonymous';
					img.onload = () => {
						sourceImg = img;
						loadError = '';
					};
					img.onerror = () => {
						sourceImg = null;
						loadError = 'Unable to load original image for preview.';
					};
					img.src = `/assets/${asset.publicToken}/original`;
				}
			});
		} else if (!open && wasOpen) {
			wasOpen = false;
			sourceImg = null;
			watermarkImg = null;
			watermarkMeta = null;
		}
	});

	// Load watermark image preview when an image watermark assetId is configured
	$effect(() => {
		const wm = liveRecipe.watermark;
		if (!open || !wm || wm.type !== 'image' || !wm.assetId) {
			watermarkImg = null;
			return;
		}
		let cancelled = false;
		watermarkError = '';
		api.getDigitalAsset(wm.assetId)
			.then((data: any) => {
				if (cancelled) return;
				if (!data?.publicToken) {
					watermarkImg = null;
					watermarkError = 'Selected watermark asset is unavailable.';
					return;
				}
				watermarkMeta = {
					id: Number(data.id),
					title: String(data.title || data.originalName || `Asset #${data.id}`),
					thumbnailUrl: String(data.thumbnailUrl || `/assets/${data.publicToken}/original`),
				};
				const img = new Image();
				img.crossOrigin = 'anonymous';
				img.onload = () => {
					if (!cancelled) watermarkImg = img;
				};
				img.onerror = () => {
					if (!cancelled) {
						watermarkImg = null;
						watermarkError = 'Failed to decode selected watermark image.';
					}
				};
				img.src = `/assets/${data.publicToken}/original`;
			})
			.catch((e: any) => {
				if (!cancelled) {
					watermarkImg = null;
					watermarkError = e?.message ?? 'Failed to load watermark asset.';
				}
			});
		return () => {
			cancelled = true;
		};
	});

	// Re-render preview canvas whenever state changes
	$effect(() => {
		if (!canvasEl || !sourceImg) return;
		renderRecipeToCanvas(canvasEl, sourceImg, liveRecipe, watermarkImg, {
			applyCrop: activeTool !== 'crop',
			maxPreviewSize: 960,
			selectedRedactionIdx: activeTool === 'redact' ? (selectedRedactionIdx ?? -1) : -1,
		});

		const ctx = canvasEl.getContext('2d');
		if (!ctx) return;

		if (activeTool === 'crop') {
			const box = dragging && dragStart && dragCurrent
				? normalizedBoxFromPoints(dragStart, dragCurrent)
				: (recipe.crop ?? { x: 0, y: 0, width: 1, height: 1 });
			const cw = canvasEl.width;
			const ch = canvasEl.height;
			ctx.save();
			ctx.fillStyle = 'rgba(0, 0, 0, 0.45)';
			ctx.fillRect(0, 0, cw, box.y * ch);
			ctx.fillRect(0, (box.y + box.height) * ch, cw, ch - (box.y + box.height) * ch);
			ctx.fillRect(0, box.y * ch, box.x * cw, box.height * ch);
			ctx.fillRect((box.x + box.width) * cw, box.y * ch, cw - (box.x + box.width) * cw, box.height * ch);
			ctx.strokeStyle = '#ffffff';
			ctx.lineWidth = 2;
			ctx.strokeRect(box.x * cw, box.y * ch, box.width * cw, box.height * ch);
			ctx.restore();
		} else if (activeTool === 'redact' && dragging && dragStart && dragCurrent) {
			const box = normalizedBoxFromPoints(dragStart, dragCurrent);
			ctx.save();
			ctx.strokeStyle = '#f59e0b';
			ctx.lineWidth = 2;
			ctx.setLineDash([6, 4]);
			ctx.strokeRect(box.x * canvasEl.width, box.y * canvasEl.height, box.width * canvasEl.width, box.height * canvasEl.height);
			ctx.restore();
		}
	});

	function normalizedBoxFromPoints(a: { x: number; y: number }, b: { x: number; y: number }) {
		const x = Math.min(a.x, b.x);
		const y = Math.min(a.y, b.y);
		return clampNormalizedRect({
			x,
			y,
			width: Math.max(0.01, Math.abs(b.x - a.x)),
			height: Math.max(0.01, Math.abs(b.y - a.y)),
		});
	}

	function canvasCoords(event: PointerEvent): { x: number; y: number } {
		if (!canvasEl) return { x: 0, y: 0 };
		const rect = canvasEl.getBoundingClientRect();
		return {
			x: Math.max(0, Math.min(1, (event.clientX - rect.left) / Math.max(1, rect.width))),
			y: Math.max(0, Math.min(1, (event.clientY - rect.top) / Math.max(1, rect.height))),
		};
	}

	function handlePointerDown(event: PointerEvent) {
		if (activeTool !== 'crop' && activeTool !== 'redact') return;
		canvasEl?.setPointerCapture(event.pointerId);
		const pt = canvasCoords(event);
		dragging = true;
		dragStart = pt;
		dragCurrent = pt;
	}

	function handlePointerMove(event: PointerEvent) {
		if (!dragging) return;
		dragCurrent = canvasCoords(event);
	}

	function cancelDrag() {
		dragging = false;
		dragStart = null;
		dragCurrent = null;
	}

	function handlePointerUp(event: PointerEvent) {
		if (!dragging || !dragStart || !dragCurrent) return;
		canvasEl?.releasePointerCapture(event.pointerId);
		const box = normalizedBoxFromPoints(dragStart, dragCurrent);
		cancelDrag();

		if (box.width < 0.02 || box.height < 0.02) return;

		if (activeTool === 'crop') {
			commitRecipe({ ...recipe, aspectRatio: 'free', crop: box });
		} else if (activeTool === 'redact') {
			const nextRedactions = [
				...recipe.redactions,
				{
					shape: 'rect' as const,
					...box,
					mode: redactionMode,
					color: redactionColor,
					strength: redactionStrength,
				},
			];
			selectedRedactionIdx = nextRedactions.length - 1;
			commitRecipe({ ...recipe, redactions: nextRedactions });
		}
	}

	function updateCropPct(field: 'x' | 'y' | 'width' | 'height', pctValue: number) {
		const current = recipe.crop ?? { x: 0, y: 0, width: 1, height: 1 };
		const next = clampNormalizedRect({ ...current, [field]: Math.max(0, Math.min(100, pctValue)) / 100 });
		commitRecipe({ ...recipe, aspectRatio: 'free', crop: next });
	}

	function addKeyboardRedaction() {
		const nextRedactions = [
			...recipe.redactions,
			{
				shape: 'rect' as const,
				x: 0.25,
				y: 0.25,
				width: 0.3,
				height: 0.2,
				mode: redactionMode,
				color: redactionColor,
				strength: redactionStrength,
			},
		];
		selectedRedactionIdx = nextRedactions.length - 1;
		commitRecipe({ ...recipe, redactions: nextRedactions });
	}

	function updateSelectedRedactionPct(field: 'x' | 'y' | 'width' | 'height', pctValue: number) {
		if (selectedRedactionIdx === null || !recipe.redactions[selectedRedactionIdx]) return;
		const r = recipe.redactions[selectedRedactionIdx];
		const clamped = clampNormalizedRect({ ...r, [field]: Math.max(0, Math.min(100, pctValue)) / 100 }, 0.005);
		const next = recipe.redactions.map((item, idx) =>
			idx === selectedRedactionIdx ? { ...item, ...clamped } : item,
		);
		commitRecipe({ ...recipe, redactions: next });
	}

	function rotateBy(delta: number) {
		const nextRotate = ((recipe.rotate + delta) % 360 + 360) % 360;
		commitRecipe({ ...recipe, rotate: nextRotate, crop: null });
	}

	function applyAspectRatio(ratioValue: string) {
		if (!sourceImg) {
			commitRecipe({ ...recipe, aspectRatio: ratioValue });
			return;
		}
		if (ratioValue === 'free') {
			commitRecipe({ ...recipe, aspectRatio: 'free', crop: null });
			return;
		}
		const rot = getRotatedDimensions(sourceImg.naturalWidth, sourceImg.naturalHeight, recipe.rotate);
		const crop = computeAspectCrop(rot.width, rot.height, ratioValue);
		commitRecipe({ ...recipe, aspectRatio: ratioValue, crop });
	}

	function removeRedaction(idx: number) {
		const next = recipe.redactions.filter((_, i) => i !== idx);
		selectedRedactionIdx = null;
		commitRecipe({ ...recipe, redactions: next });
	}

	function handleWatermarkAssetPicked(selected: Record<string, unknown>) {
		const pickedId = Number(selected.assetId ?? selected.id);
		if (Number.isInteger(pickedId) && pickedId > 0) {
			wmType = 'image';
			wmAssetId = String(pickedId);
			watermarkPickerOpen = false;
			applyWatermarkToRecipe();
		}
	}

	function flushRecipeForSave() {
		return liveRecipe;
	}

	async function handleSaveVariant() {
		if (!asset?.id || !variantKeyValid) return;
		saveError = '';
		saving = true;
		try {
			const payloadRecipe = flushRecipeForSave();
			const res = await api.saveDigitalAssetEdit(asset.id, {
				variantKey: variantKey.trim(),
				label: label.trim() || variantKey.trim(),
				recipe: payloadRecipe,
			});
			onSaved(res?.asset ?? asset, res?.variant?.key ?? variantKey.trim());
			onClose();
		} catch (e: any) {
			saveError = e?.message ?? 'Failed to save derived variant.';
		} finally {
			saving = false;
		}
	}

	async function handleSaveAsNew() {
		if (!asset?.id) return;
		saveError = '';
		savingAsNew = true;
		try {
			const payloadRecipe = flushRecipeForSave();
			const created = await api.saveDigitalAssetEditAsNew(asset.id, {
				title: newAssetTitle.trim() || `${asset.title} (Edited)`,
				recipe: payloadRecipe,
			});
			onSavedAsNew?.(created);
			onClose();
		} catch (e: any) {
			saveError = e?.message ?? 'Failed to save as new asset.';
		} finally {
			savingAsNew = false;
		}
	}
</script>

<svelte:window onkeydown={handleWindowKeydown} />

<ModalDialog title="Non-Destructive Image Editor" {open} {onClose} width={1040}>
	<div class="dam-editor">
		<div class="dam-editor__toolbar">
			<div class="dam-editor__tools" role="tablist" aria-label="Editor tools">
				{#each TOOL_TABS as tab, idx (tab.id)}
					<button
						type="button"
						role="tab"
						id={`dam-editor-tab-${tab.id}`}
						aria-selected={activeTool === tab.id}
						aria-controls={`dam-editor-panel-${tab.id}`}
						tabindex={activeTool === tab.id ? 0 : -1}
						class={activeTool === tab.id ? 'admin-btn admin-btn-primary admin-btn-sm' : 'admin-btn admin-btn-secondary admin-btn-sm'}
						onclick={() => (activeTool = tab.id)}
						onkeydown={(e) => handleTabKeydown(e, idx)}
					>{tab.label}</button>
				{/each}
			</div>
			<div class="dam-editor__history">
				<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" disabled={!canUndo} onclick={handleUndo}>Undo</button>
				<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" disabled={!canRedo} onclick={handleRedo}>Redo</button>
				<button type="button" class="admin-btn admin-btn-ghost admin-btn-sm" onclick={handleReset}>Reset</button>
			</div>
		</div>

		<div class="dam-editor__body">
			<div class="dam-editor__stage">
				{#if loadError}
					<p class="dam-editor__alert" role="alert">{loadError}</p>
				{:else if !sourceImg}
					<LoadingState label="Loading image…" />
				{:else}
					<canvas
						bind:this={canvasEl}
						role="img"
						aria-label={`Preview of ${asset?.title || 'image'} with active edits`}
						class="dam-editor__canvas"
						class:is-drawing={activeTool === 'crop' || activeTool === 'redact'}
						onpointerdown={handlePointerDown}
						onpointermove={handlePointerMove}
						onpointerup={handlePointerUp}
						onpointercancel={cancelDrag}
					></canvas>
				{/if}
				{#if estimatedDims}
					<div class="dam-editor__readout">
						<span>Rotation: {recipe.rotate}°</span>
						<span>Output: {estimatedDims.width}×{estimatedDims.height}px</span>
					</div>
				{/if}
			</div>

			<aside
				class="dam-editor__sidebar"
				role="tabpanel"
				id={`dam-editor-panel-${activeTool}`}
				aria-labelledby={`dam-editor-tab-${activeTool}`}
			>
				{#if activeTool === 'crop'}
					<div class="dam-editor__group">
						<span class="dam-editor__label">Transform</span>
						<div class="dam-editor__row">
							<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" onclick={() => rotateBy(-90)}>Rotate -90°</button>
							<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" onclick={() => rotateBy(90)}>Rotate +90°</button>
						</div>
						<div class="dam-editor__row">
							<button
								type="button"
								class={recipe.flipH ? 'admin-btn admin-btn-primary admin-btn-sm' : 'admin-btn admin-btn-secondary admin-btn-sm'}
								aria-pressed={recipe.flipH}
								onclick={() => commitRecipe({ ...recipe, flipH: !recipe.flipH })}
							>Flip H</button>
							<button
								type="button"
								class={recipe.flipV ? 'admin-btn admin-btn-primary admin-btn-sm' : 'admin-btn admin-btn-secondary admin-btn-sm'}
								aria-pressed={recipe.flipV}
								onclick={() => commitRecipe({ ...recipe, flipV: !recipe.flipV })}
							>Flip V</button>
						</div>
					</div>
					<div class="dam-editor__group">
						<span class="dam-editor__label">Aspect Ratio Preset</span>
						<div class="dam-editor__grid">
							{#each ASPECT_RATIO_PRESETS as preset}
								<button
									type="button"
									class={recipe.aspectRatio === preset.value ? 'admin-btn admin-btn-primary admin-btn-sm' : 'admin-btn admin-btn-secondary admin-btn-sm'}
									aria-pressed={recipe.aspectRatio === preset.value}
									onclick={() => applyAspectRatio(preset.value)}
								>{preset.label}</button>
							{/each}
						</div>
					</div>
					<div class="dam-editor__group">
						<span class="dam-editor__label">Crop Bounds (%)</span>
						<div class="dam-editor__grid">
							<label class="dam-editor__field">
								<span>X %</span>
								<input class="admin-input admin-input-sm" type="number" min="0" max="99" step="1" value={Math.round((recipe.crop?.x ?? 0) * 100)} onchange={(e) => updateCropPct('x', Number((e.currentTarget as HTMLInputElement).value))} />
							</label>
							<label class="dam-editor__field">
								<span>Y %</span>
								<input class="admin-input admin-input-sm" type="number" min="0" max="99" step="1" value={Math.round((recipe.crop?.y ?? 0) * 100)} onchange={(e) => updateCropPct('y', Number((e.currentTarget as HTMLInputElement).value))} />
							</label>
							<label class="dam-editor__field">
								<span>W %</span>
								<input class="admin-input admin-input-sm" type="number" min="1" max="100" step="1" value={Math.round((recipe.crop?.width ?? 1) * 100)} onchange={(e) => updateCropPct('width', Number((e.currentTarget as HTMLInputElement).value))} />
							</label>
							<label class="dam-editor__field">
								<span>H %</span>
								<input class="admin-input admin-input-sm" type="number" min="1" max="100" step="1" value={Math.round((recipe.crop?.height ?? 1) * 100)} onchange={(e) => updateCropPct('height', Number((e.currentTarget as HTMLInputElement).value))} />
							</label>
						</div>
						<p class="dam-editor__hint">Drag on the image or use percentage inputs above.</p>
					</div>
				{:else if activeTool === 'redact'}
					<div class="dam-editor__group">
						<span class="dam-editor__label">Redaction Style</span>
						<div class="dam-editor__row">
							{#each ['solid', 'blur', 'pixelate'] as mode}
								<button
									type="button"
									class={redactionMode === mode ? 'admin-btn admin-btn-primary admin-btn-sm' : 'admin-btn admin-btn-secondary admin-btn-sm'}
									aria-pressed={redactionMode === mode}
									onclick={() => (redactionMode = mode as any)}
								>{mode}</button>
							{/each}
						</div>
						{#if redactionMode === 'solid'}
							<label class="dam-editor__field">
								<span>Color</span>
								<input class="admin-input admin-input-sm" type="color" bind:value={redactionColor} />
							</label>
						{:else}
							<label class="dam-editor__field">
								<span>Strength ({redactionStrength})</span>
								<input type="range" min="10" max="100" bind:value={redactionStrength} />
							</label>
						{/if}
						<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" onclick={addKeyboardRedaction}>
							Add Redaction Region
						</button>
						<p class="dam-editor__hint">Drag rectangles or use the button above. Redactions are permanently baked into pixels on save.</p>
					</div>
					<div class="dam-editor__group">
						<span class="dam-editor__label">Regions ({recipe.redactions.length})</span>
						{#if recipe.redactions.length === 0}
							<p class="dam-editor__hint">No redactions yet.</p>
						{:else}
							<ul class="dam-editor__list">
								{#each recipe.redactions as r, idx}
									<li class:is-selected={selectedRedactionIdx === idx}>
										<button type="button" class="dam-editor__list-select" onclick={() => (selectedRedactionIdx = idx)}>
											#{idx + 1} · {r.mode}
										</button>
										<button type="button" class="admin-btn admin-btn-ghost admin-btn-sm text-danger" onclick={() => removeRedaction(idx)}>Remove</button>
									</li>
								{/each}
							</ul>
							{#if selectedRedactionIdx !== null && recipe.redactions[selectedRedactionIdx]}
								{@const sel = recipe.redactions[selectedRedactionIdx]}
								<div class="dam-editor__grid">
									<label class="dam-editor__field">
										<span>X %</span>
										<input class="admin-input admin-input-sm" type="number" min="0" max="99" value={Math.round(sel.x * 100)} onchange={(e) => updateSelectedRedactionPct('x', Number((e.currentTarget as HTMLInputElement).value))} />
									</label>
									<label class="dam-editor__field">
										<span>Y %</span>
										<input class="admin-input admin-input-sm" type="number" min="0" max="99" value={Math.round(sel.y * 100)} onchange={(e) => updateSelectedRedactionPct('y', Number((e.currentTarget as HTMLInputElement).value))} />
									</label>
									<label class="dam-editor__field">
										<span>W %</span>
										<input class="admin-input admin-input-sm" type="number" min="1" max="100" value={Math.round(sel.width * 100)} onchange={(e) => updateSelectedRedactionPct('width', Number((e.currentTarget as HTMLInputElement).value))} />
									</label>
									<label class="dam-editor__field">
										<span>H %</span>
										<input class="admin-input admin-input-sm" type="number" min="1" max="100" value={Math.round(sel.height * 100)} onchange={(e) => updateSelectedRedactionPct('height', Number((e.currentTarget as HTMLInputElement).value))} />
									</label>
								</div>
							{/if}
						{/if}
					</div>
				{:else if activeTool === 'watermark'}
					<div class="dam-editor__group">
						<span class="dam-editor__label">Watermark Type</span>
						<div class="dam-editor__row">
							{#each ['none', 'text', 'image'] as t}
								<button
									type="button"
									class={wmType === t ? 'admin-btn admin-btn-primary admin-btn-sm' : 'admin-btn admin-btn-secondary admin-btn-sm'}
									aria-pressed={wmType === t}
									onclick={() => { wmType = t as any; applyWatermarkToRecipe(); }}
								>{t}</button>
							{/each}
						</div>
						{#if wmType === 'text'}
							<label class="dam-editor__field">
								<span>Text</span>
								<input class="admin-input admin-input-sm" type="text" maxlength="120" bind:value={wmText} onblur={applyWatermarkToRecipe} />
							</label>
							<label class="dam-editor__field">
								<span>Color</span>
								<input class="admin-input admin-input-sm" type="color" bind:value={wmColor} onchange={applyWatermarkToRecipe} />
							</label>
						{:else if wmType === 'image'}
							<div class="dam-editor__field">
								<span>DAM Logo / Image</span>
								{#if watermarkMeta}
									<div class="dam-editor__wm-card">
										<img src={watermarkMeta.thumbnailUrl} alt={watermarkMeta.title} class="dam-editor__wm-thumb" />
										<span class="truncate text-xs text-text">{watermarkMeta.title}</span>
										<button
											type="button"
											class="admin-btn admin-btn-ghost admin-btn-sm"
											onclick={() => { wmAssetId = ''; watermarkMeta = null; watermarkImg = null; applyWatermarkToRecipe(); }}
										>Clear</button>
									</div>
								{/if}
								<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" onclick={() => (watermarkPickerOpen = true)}>
									{watermarkMeta ? 'Change Watermark Image' : 'Choose Watermark Image'}
								</button>
								{#if watermarkError}
									<p class="dam-editor__alert" role="alert">{watermarkError}</p>
								{/if}
							</div>
						{/if}
						{#if wmType !== 'none'}
							<label class="dam-editor__field">
								<span>Opacity ({Math.round(wmOpacity * 100)}%)</span>
								<input type="range" min="0.05" max="1" step="0.05" bind:value={wmOpacity} onchange={applyWatermarkToRecipe} />
							</label>
							<label class="dam-editor__field">
								<span>Scale ({Math.round(wmScale * 100)}%)</span>
								<input type="range" min="0.05" max="1" step="0.05" bind:value={wmScale} onchange={applyWatermarkToRecipe} />
							</label>
							<label class="dam-editor__field">
								<span>Position</span>
								<select class="admin-input admin-input-sm" bind:value={wmPosition} onchange={applyWatermarkToRecipe}>
									{#each WATERMARK_POSITIONS as pos}
										<option value={pos}>{pos}</option>
									{/each}
								</select>
							</label>
						{/if}
					</div>
				{:else}
					<div class="dam-editor__group">
						<label class="dam-editor__field">
							<span>Variant Label</span>
							<input class="admin-input admin-input-sm" type="text" maxlength="120" value={label} oninput={(e) => handleLabelInput((e.currentTarget as HTMLInputElement).value)} />
						</label>
						<label class="dam-editor__field">
							<span>Variant Key</span>
							<input
								class="admin-input admin-input-sm"
								type="text"
								maxlength="64"
								aria-invalid={!variantKeyValid}
								bind:value={variantKey}
								oninput={() => (variantKeyTouched = true)}
							/>
							{#if !variantKeyValid}
								<span class="text-xs text-danger">Must match <code>edit_[a-z0-9_-]+</code> (max 64 chars).</span>
							{/if}
						</label>
						<label class="dam-editor__field">
							<span>Format</span>
							<select
								class="admin-input admin-input-sm"
								value={recipe.output.format}
								onchange={(e) => commitRecipe({ ...recipe, output: { ...recipe.output, format: (e.currentTarget as HTMLSelectElement).value } })}
							>
								<option value="original">Original</option>
								<option value="webp">WebP</option>
								<option value="avif">AVIF</option>
								<option value="jpeg">JPEG</option>
								<option value="png">PNG</option>
							</select>
						</label>
						<label class="dam-editor__field">
							<span>Quality ({recipe.output.quality})</span>
							<input
								type="range"
								min="1"
								max="100"
								disabled={!qualityEnabled}
								value={recipe.output.quality}
								onchange={(e) => commitRecipe({ ...recipe, output: { ...recipe.output, quality: Number((e.currentTarget as HTMLInputElement).value) } })}
							/>
							{#if !qualityEnabled}
								<span class="dam-editor__hint">Quality applies to lossy formats (JPEG, WebP, AVIF).</span>
							{/if}
						</label>
						<label class="dam-editor__field">
							<span>New Asset Title (for Save as New)</span>
							<input class="admin-input admin-input-sm" type="text" maxlength="255" bind:value={newAssetTitle} />
						</label>
					</div>
				{/if}
			</aside>
		</div>

		{#if saveError}
			<p class="dam-editor__alert" role="alert">{saveError}</p>
		{/if}

		<div class="dam-editor__footer">
			<button type="button" class="admin-btn admin-btn-ghost admin-btn-sm" onclick={onClose} disabled={saving || savingAsNew}>Cancel</button>
			<div class="dam-editor__actions">
				<button type="button" class="admin-btn admin-btn-secondary admin-btn-sm" onclick={handleSaveAsNew} disabled={saving || savingAsNew || !sourceImg}>
					{savingAsNew ? 'Creating…' : 'Save as New Asset'}
				</button>
				<button type="button" class="admin-btn admin-btn-primary admin-btn-sm" onclick={handleSaveVariant} disabled={saving || savingAsNew || !sourceImg || !variantKeyValid}>
					{saving ? 'Rendering…' : 'Save Derived Variant'}
				</button>
			</div>
		</div>
	</div>
</ModalDialog>

{#if watermarkPickerOpen}
	<MediaPickerModal
		open={watermarkPickerOpen}
		accept="image/*"
		allowExternalUrl={false}
		onClose={() => (watermarkPickerOpen = false)}
		onSelect={handleWatermarkAssetPicked}
	/>
{/if}

<style>
	.dam-editor { display: flex; flex-direction: column; gap: 0.75rem; color: var(--text); }
	.dam-editor__toolbar { display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; border-bottom: 1px solid var(--border); padding-bottom: 0.5rem; flex-wrap: wrap; }
	.dam-editor__tools, .dam-editor__history, .dam-editor__actions { display: flex; gap: 0.375rem; flex-wrap: wrap; }
	.dam-editor__body { display: grid; grid-template-columns: 1fr 290px; gap: 1rem; min-height: 360px; }
	@media (max-width: 768px) { .dam-editor__body { grid-template-columns: 1fr; } }
	.dam-editor__stage { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.5rem; background: var(--bg); border: 1px solid var(--border); border-radius: 0.5rem; padding: 0.75rem; overflow: auto; }
	.dam-editor__canvas { max-width: 100%; max-height: 58vh; touch-action: none; border-radius: 0.25rem; }
	.dam-editor__canvas.is-drawing { cursor: crosshair; }
	.dam-editor__readout { display: flex; gap: 1rem; font-size: 0.75rem; color: var(--text-muted); }
	.dam-editor__sidebar { display: flex; flex-direction: column; gap: 1rem; overflow-y: auto; max-height: 60vh; }
	.dam-editor__group { display: flex; flex-direction: column; gap: 0.5rem; }
	.dam-editor__label { font-weight: 600; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-muted); }
	.dam-editor__row { display: flex; gap: 0.375rem; flex-wrap: wrap; }
	.dam-editor__grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 0.375rem; }
	.dam-editor__field { display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.8125rem; color: var(--text); }
	.dam-editor__hint { font-size: 0.75rem; color: var(--text-muted); margin: 0; }
	.dam-editor__list { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 0.25rem; }
	.dam-editor__list li { display: flex; justify-content: space-between; align-items: center; padding: 0.25rem 0.5rem; border: 1px solid var(--border); border-radius: 0.375rem; font-size: 0.8125rem; background: var(--surface); }
	.dam-editor__list li.is-selected { border-color: var(--accent); background: var(--accent-subtle); }
	.dam-editor__list-select { flex: 1; text-align: left; background: transparent; border: 0; color: inherit; cursor: pointer; font-size: inherit; padding: 0; }
	.dam-editor__list-select:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; border-radius: 0.25rem; }
	.dam-editor__wm-card { display: flex; align-items: center; gap: 0.5rem; padding: 0.375rem; border: 1px solid var(--border); border-radius: 0.375rem; background: var(--surface); }
	.dam-editor__wm-thumb { width: 2rem; height: 2rem; object-fit: cover; border-radius: 0.25rem; background: var(--bg); }
	.dam-editor__alert { border: 1px solid color-mix(in srgb, var(--danger) 40%, transparent); background: var(--danger-subtle); color: var(--danger); border-radius: 0.375rem; padding: 0.5rem 0.75rem; font-size: 0.8125rem; margin: 0; }
	.dam-editor__footer { display: flex; justify-content: space-between; align-items: center; border-top: 1px solid var(--border); padding-top: 0.75rem; flex-wrap: wrap; gap: 0.5rem; }
</style>
