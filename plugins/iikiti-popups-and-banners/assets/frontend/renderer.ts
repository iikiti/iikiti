/**
 * CSP-safe, accessible renderer for announcement bars, slide-ins, and modals.
 *
 * - Modals use native `<dialog>` opened with `showModal()` (top-layer, focus trap, Escape).
 * - Slide-ins use non-modal `<aside role="region">` with optional `popover="manual"`.
 * - Announcement bars use `<div role="region">` (`role="status"` for urgent necessary notices).
 * - Dynamic block CSS is applied exclusively via `CSSStyleSheet.replaceSync()` and
 *   `document.adoptedStyleSheets` — zero inline `<style>` tags are injected.
 */

export interface PopupCampaignConfig {
	id: number;
	slug: string;
	title: string;
	type: 'announcement_bar' | 'slide_in' | 'modal';
	placement: 'top_bar' | 'bottom_bar' | 'bottom_right' | 'bottom_left' | 'top_right' | 'center_modal';
	purpose: 'necessary' | 'promotional';
	priority: number;
	requireMarketingConsent: boolean;
	trigger: Record<string, unknown>;
	targeting: Record<string, unknown>;
	frequencyCap: Record<string, unknown>;
	display: Record<string, unknown>;
	requiresServerEval: boolean;
	renderUrl: string;
	inlineHtml?: string;
	inlineCss?: string;
}

export interface RenderCallbacks {
	onDismiss: (slug: string, reason: string) => void;
	onConvert: (slug: string, goalKey: string) => void;
	onClick: (slug: string) => void;
}

const appliedStylesheets = new Map<string, CSSStyleSheet>();

export function applyAdoptedCss(key: string, css: string): void {
	if (!css.trim() || typeof document === 'undefined' || !('adoptedStyleSheets' in document)) {
		return;
	}
	const existing = appliedStylesheets.get(key);
	if (existing) {
		try {
			existing.replaceSync(css);
		} catch {
			// Ignore update errors in older environments
		}
		return;
	}
	try {
		const sheet = new CSSStyleSheet();
		sheet.replaceSync(css);
		appliedStylesheets.set(key, sheet);
		document.adoptedStyleSheets = [...document.adoptedStyleSheets, sheet];
	} catch {
		// Fail silently if CSSStyleSheet construction is unavailable
	}
}

export interface MountedPopup {
	slug: string;
	type: PopupCampaignConfig['type'];
	element: HTMLElement;
	destroy: (reason?: string) => void;
}

export function mountPopup(
	campaign: PopupCampaignConfig,
	html: string,
	css: string,
	variantKey: string,
	callbacks: RenderCallbacks,
): MountedPopup {
	applyAdoptedCss(`${campaign.slug}:${variantKey}`, css);

	const dismissible = campaign.display.dismissible !== false;
	const closeOnBackdrop = campaign.display.closeOnBackdrop !== false;
	const closeOnEscape = campaign.display.closeOnEscape !== false;
	const pushBody = campaign.display.pushBody === true;
	const sticky = campaign.display.sticky === true;
	const maxWidthPx = typeof campaign.display.maxWidthPx === 'number' && Number.isFinite(campaign.display.maxWidthPx)
		? Math.max(240, Math.min(1200, campaign.display.maxWidthPx))
		: null;
	const label = campaign.title || campaign.slug;

	const contentWrap = document.createElement('div');
	contentWrap.className = 'iikiti-popup__content';
	contentWrap.innerHTML = html;

	const attachInteractions = (root: HTMLElement, closeFn: (reason: string) => void) => {
		if (dismissible) {
			const closeBtn = document.createElement('button');
			closeBtn.type = 'button';
			closeBtn.className = 'iikiti-popup__close';
			closeBtn.setAttribute('aria-label', `Close ${label}`);
			closeBtn.textContent = '×';
			closeBtn.addEventListener('click', () => closeFn('button'));
			root.appendChild(closeBtn);
		}

		root.addEventListener('click', (e) => {
			const target = e.target as HTMLElement | null;
			if (!target) return;
			const conversionEl = target.closest('[data-popup-conversion]');
			if (conversionEl) {
				const goalKey = conversionEl.getAttribute('data-popup-conversion') || 'cta_click';
				callbacks.onConvert(campaign.slug, goalKey);
				return;
			}
			const link = target.closest('a[href]');
			if (link) {
				callbacks.onClick(campaign.slug);
			}
		});

		root.addEventListener('iikiti:form:submitted', () => {
			callbacks.onConvert(campaign.slug, 'form_submit');
		});
	};

	const previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
	let destroyed = false;

	if (campaign.type === 'modal') {
		const dialog = document.createElement('dialog');
		dialog.className = `iikiti-popup iikiti-popup--modal iikiti-popup--${campaign.placement}`;
		dialog.setAttribute('data-popup-slug', campaign.slug);
		dialog.setAttribute('aria-label', label);
		dialog.setAttribute('tabindex', '-1');
		if (maxWidthPx !== null) {
			dialog.style.setProperty('--iikiti-popup-max-width', `${maxWidthPx}px`);
		}
		dialog.appendChild(contentWrap);

		const destroy = (reason = 'programmatic') => {
			if (destroyed) return;
			destroyed = true;
			if (dialog.open) {
				dialog.close();
			}
			dialog.remove();
			if (previousFocus && previousFocus.isConnected) {
				previousFocus.focus({ preventScroll: true });
			}
			callbacks.onDismiss(campaign.slug, reason);
		};

		dialog.addEventListener('cancel', (e) => {
			if (!closeOnEscape) {
				e.preventDefault();
				return;
			}
			destroy('escape');
		});

		if (closeOnBackdrop) {
			// Padding lives on .iikiti-popup__content, so e.target === dialog matches true backdrop clicks only.
			dialog.addEventListener('click', (e) => {
				if (e.target === dialog) {
					destroy('backdrop');
				}
			});
		}

		attachInteractions(dialog, destroy);
		document.body.appendChild(dialog);
		if (typeof dialog.showModal === 'function') {
			dialog.showModal();
		} else {
			dialog.setAttribute('open', '');
			dialog.setAttribute('aria-modal', 'true');
		}
		requestAnimationFrame(() => dialog.classList.add('is-open'));

		return { slug: campaign.slug, type: campaign.type, element: dialog, destroy };
	}

	if (campaign.type === 'slide_in') {
		const cornerClass = ['bottom_right', 'bottom_left', 'top_right'].includes(campaign.placement)
			? campaign.placement
			: 'bottom_right';
		const aside = document.createElement('aside');
		aside.className = `iikiti-popup iikiti-popup--slide-in iikiti-popup--${cornerClass}`;
		aside.setAttribute('data-popup-slug', campaign.slug);
		aside.setAttribute('role', 'region');
		aside.setAttribute('aria-label', label);
		if (maxWidthPx !== null) {
			aside.style.setProperty('--iikiti-popup-max-width', `${maxWidthPx}px`);
		}
		if ('popover' in HTMLElement.prototype) {
			aside.setAttribute('popover', 'manual');
		}
		aside.appendChild(contentWrap);

		const onDocumentKeydown = (e: KeyboardEvent) => {
			if (e.key === 'Escape' && closeOnEscape) {
				destroy('escape');
			}
		};

		const destroy = (reason = 'programmatic') => {
			if (destroyed) return;
			destroyed = true;
			document.removeEventListener('keydown', onDocumentKeydown);
			if (typeof (aside as unknown as { hidePopover?: () => void }).hidePopover === 'function') {
				try {
					(aside as unknown as { hidePopover: () => void }).hidePopover();
				} catch {
					// ignore if already hidden
				}
			}
			aside.remove();
			callbacks.onDismiss(campaign.slug, reason);
		};

		if (closeOnEscape) {
			document.addEventListener('keydown', onDocumentKeydown);
		}

		attachInteractions(aside, destroy);
		document.body.appendChild(aside);
		if (typeof (aside as unknown as { showPopover?: () => void }).showPopover === 'function') {
			try {
				(aside as unknown as { showPopover: () => void }).showPopover();
			} catch {
				// Fallback to CSS fixed positioning
			}
		}
		requestAnimationFrame(() => aside.classList.add('is-open'));

		return { slug: campaign.slug, type: campaign.type, element: aside, destroy };
	}

	// Announcement bar: default fixed to avoid CLS unless pushBody is explicitly enabled.
	const barPlacement = campaign.placement === 'bottom_bar' ? 'bottom_bar' : 'top_bar';
	const bar = document.createElement('div');
	bar.className = `iikiti-popup iikiti-popup--bar iikiti-popup--${barPlacement}${sticky ? ' is-sticky' : ''}${pushBody ? ' is-flow' : ' is-fixed'}`;
	bar.setAttribute('data-popup-slug', campaign.slug);
	bar.setAttribute('role', campaign.purpose === 'necessary' ? 'status' : 'region');
	bar.setAttribute('aria-label', label);
	if (campaign.purpose === 'necessary') {
		bar.setAttribute('aria-live', 'polite');
	}
	bar.appendChild(contentWrap);

	const destroy = (reason = 'programmatic') => {
		if (destroyed) return;
		destroyed = true;
		bar.remove();
		callbacks.onDismiss(campaign.slug, reason);
	};

	attachInteractions(bar, destroy);
	if (barPlacement === 'bottom_bar') {
		document.body.appendChild(bar);
	} else {
		document.body.insertBefore(bar, document.body.firstChild);
	}

	return { slug: campaign.slug, type: campaign.type, element: bar, destroy };
}
