/**
 * Progressive-enhancement widget for `[data-iikiti-signature]` fields.
 * - Full WAI-ARIA Tabs (id, aria-controls, role=tabpanel, roving tabindex, Arrow/Home/End keys).
 * - Progressive enhancement: without JS, the visible typed `<input name="...">` submits cleanly.
 * - With JS, upgrades to Draw / Type tabs, enforces `required` on submit, and supports draft hydration.
 */

const MAX_PNG_DATA_URI_LENGTH = Math.ceil((262_144 * 4) / 3) + 64;
const initializedWidgets = new WeakSet<HTMLElement>();

function initSignatureWidget(container: HTMLElement): void {
	if (initializedWidgets.has(container)) {
		return;
	}
	initializedWidgets.add(container);

	const fieldName = container.dataset.iikitiSignatureName || 'signature';
	const isRequired = container.dataset.iikitiSignatureRequired === 'true';
	const tablist = container.querySelector<HTMLElement>('[data-signature-tablist]');
	const valueInput = container.querySelector<HTMLInputElement>('[data-signature-value]');
	const canvas = container.querySelector<HTMLCanvasElement>('[data-signature-canvas]');
	const clearBtn = container.querySelector<HTMLButtonElement>('[data-signature-clear]');
	const undoBtn = container.querySelector<HTMLButtonElement>('[data-signature-undo]');
	const typedInput = container.querySelector<HTMLInputElement>('[data-signature-typed-input]');
	const fontSelect = container.querySelector<HTMLSelectElement>('[data-signature-font]');
	const errorEl = container.querySelector<HTMLElement>('[data-signature-error]');
	const modeButtons = Array.from(container.querySelectorAll<HTMLButtonElement>('[data-signature-mode]'));
	const panels = Array.from(container.querySelectorAll<HTMLElement>('[data-signature-panel]'));

	if (!valueInput) {
		return;
	}

	// Upgrade progressive-enhancement hidden input to own the canonical field name.
	if (typedInput) {
		typedInput.removeAttribute('name');
		typedInput.removeAttribute('required');
	}
	valueInput.name = fieldName;

	let currentMode: 'draw' | 'type' = 'draw';
	let isDrawing = false;
	let hasInk = false;
	const history: ImageData[] = [];
	const ctx = canvas?.getContext('2d') ?? null;

	const showError = (msg: string): void => {
		if (!errorEl) return;
		errorEl.textContent = msg;
		errorEl.hidden = msg === '';
	};

	const updateDrawButtons = (): void => {
		if (clearBtn) clearBtn.disabled = !hasInk;
		if (undoBtn) undoBtn.disabled = !hasInk;
	};

	const emitValue = (val: string): void => {
		valueInput.value = val;
		valueInput.dispatchEvent(new Event('change', { bubbles: true }));
	};

	const serializeCanvas = (): void => {
		updateDrawButtons();
		if (!canvas || !hasInk) {
			emitValue('');
			return;
		}
		const dataUri = canvas.toDataURL('image/png');
		if (dataUri.length > MAX_PNG_DATA_URI_LENGTH) {
			showError('Signature image is too large. Please clear and draw a simpler signature.');
			emitValue('');
			return;
		}
		showError('');
		emitValue(dataUri);
	};

	const serializeTyped = (): void => {
		const text = (typedInput?.value ?? '').trim();
		if (!text) {
			emitValue('');
			return;
		}
		const font = fontSelect?.value || 'script';
		showError('');
		emitValue(JSON.stringify({ mode: 'typed', text: text.slice(0, 120), font, signedAt: new Date().toISOString() }));
	};

	const setMode = (mode: 'draw' | 'type', focusTab = false): void => {
		currentMode = mode;
		modeButtons.forEach((btn) => {
			const selected = btn.dataset.signatureMode === mode;
			btn.setAttribute('aria-selected', selected ? 'true' : 'false');
			btn.tabIndex = selected ? 0 : -1;
			if (selected && focusTab) btn.focus();
		});
		panels.forEach((panel) => {
			panel.hidden = panel.dataset.signaturePanel !== mode;
		});
		if (mode === 'draw') {
			serializeCanvas();
		} else {
			serializeTyped();
		}
	};

	if (tablist) {
		tablist.hidden = false;
	}
	setMode('draw');

	modeButtons.forEach((btn, idx) => {
		btn.addEventListener('click', () => {
			setMode(btn.dataset.signatureMode === 'type' ? 'type' : 'draw');
		});
		btn.addEventListener('keydown', (e) => {
			if (modeButtons.length < 2) return;
			let targetIdx: number | null = null;
			if (e.key === 'ArrowRight') targetIdx = (idx + 1) % modeButtons.length;
			else if (e.key === 'ArrowLeft') targetIdx = (idx - 1 + modeButtons.length) % modeButtons.length;
			else if (e.key === 'Home') targetIdx = 0;
			else if (e.key === 'End') targetIdx = modeButtons.length - 1;
			if (targetIdx !== null) {
				e.preventDefault();
				const target = modeButtons[targetIdx];
				setMode(target?.dataset.signatureMode === 'type' ? 'type' : 'draw', true);
			}
		});
	});

	if (canvas && ctx) {
		ctx.lineWidth = 2.25;
		ctx.lineCap = 'round';
		ctx.lineJoin = 'round';
		ctx.strokeStyle = '#111827';

		const getPoint = (e: PointerEvent): { x: number; y: number } => {
			const rect = canvas.getBoundingClientRect();
			const scaleX = canvas.width / Math.max(1, rect.width);
			const scaleY = canvas.height / Math.max(1, rect.height);
			return {
				x: (e.clientX - rect.left) * scaleX,
				y: (e.clientY - rect.top) * scaleY,
			};
		};

		canvas.addEventListener('pointerdown', (e) => {
			if (currentMode !== 'draw') return;
			isDrawing = true;
			canvas.setPointerCapture(e.pointerId);
			history.push(ctx.getImageData(0, 0, canvas.width, canvas.height));
			if (history.length > 20) history.shift();
			const p = getPoint(e);
			ctx.beginPath();
			ctx.moveTo(p.x, p.y);
			ctx.lineTo(p.x + 0.1, p.y + 0.1);
			ctx.stroke();
			hasInk = true;
		});

		canvas.addEventListener('pointermove', (e) => {
			if (!isDrawing || currentMode !== 'draw') return;
			const p = getPoint(e);
			ctx.lineTo(p.x, p.y);
			ctx.stroke();
		});

		const finishStroke = (): void => {
			if (!isDrawing) return;
			isDrawing = false;
			serializeCanvas();
		};
		canvas.addEventListener('pointerup', finishStroke);
		canvas.addEventListener('pointercancel', finishStroke);

		clearBtn?.addEventListener('click', () => {
			ctx.clearRect(0, 0, canvas.width, canvas.height);
			history.length = 0;
			hasInk = false;
			showError('');
			updateDrawButtons();
			emitValue('');
		});

		undoBtn?.addEventListener('click', () => {
			const prev = history.pop();
			if (!prev) {
				ctx.clearRect(0, 0, canvas.width, canvas.height);
				hasInk = false;
				updateDrawButtons();
				emitValue('');
				return;
			}
			ctx.putImageData(prev, 0, 0);
			hasInk = history.length > 0;
			serializeCanvas();
		});
	}

	typedInput?.addEventListener('input', () => {
		if (currentMode === 'type') serializeTyped();
	});
	fontSelect?.addEventListener('change', () => {
		if (currentMode === 'type') serializeTyped();
	});

	// Hydrate saved signature value when resuming a draft.
	container.addEventListener('iikiti:signature:hydrate', (event: Event) => {
		const detail = (event as CustomEvent<{ value?: unknown }>).detail?.value;
		if (!detail) return;
		if (typeof detail === 'object' && detail !== null) {
			const obj = detail as { mode?: string; text?: string; font?: string; dataUri?: string };
			if (obj.mode === 'typed' && typeof obj.text === 'string' && typedInput) {
				typedInput.value = obj.text;
				if (fontSelect && obj.font) fontSelect.value = obj.font;
				setMode('type');
			} else if (obj.mode === 'drawn' && typeof obj.dataUri === 'string' && canvas && ctx) {
				const img = new Image();
				img.onload = () => {
					ctx.clearRect(0, 0, canvas.width, canvas.height);
					ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
					hasInk = true;
					setMode('draw');
				};
				img.src = obj.dataUri;
			}
		} else if (typeof detail === 'string' && detail.startsWith('data:image/png;base64,') && canvas && ctx) {
			const img = new Image();
			img.onload = () => {
				ctx.clearRect(0, 0, canvas.width, canvas.height);
				ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
				hasInk = true;
				setMode('draw');
			};
			img.src = detail;
		}
	});

	const form = container.closest('form');
	if (form && isRequired) {
		form.addEventListener('submit', (e) => {
			if (!valueInput.value.trim()) {
				e.preventDefault();
				e.stopImmediatePropagation();
				showError('Signature is required.');
				if (currentMode === 'type') typedInput?.focus();
				else modeButtons[0]?.focus();
			}
		}, { capture: true });
	}

	form?.addEventListener('reset', () => {
		if (canvas && ctx) {
			ctx.clearRect(0, 0, canvas.width, canvas.height);
		}
		history.length = 0;
		hasInk = false;
		updateDrawButtons();
		if (typedInput) typedInput.value = '';
		showError('');
		emitValue('');
	});
}

export function initSignatureWidgets(root: ParentNode = document): void {
	root.querySelectorAll<HTMLElement>('[data-iikiti-signature]').forEach((el) => {
		initSignatureWidget(el);
	});
}
