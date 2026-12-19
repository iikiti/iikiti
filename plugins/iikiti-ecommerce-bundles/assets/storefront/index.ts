type BundleComponentDto = {
	id: number;
	slotId: number | null;
	componentVariantId: number;
	sku: string;
	title: string;
	quantity: number;
	defaultSelected: boolean;
	unitPriceMinor: number;
	available: number;
};

type BundleSlotDto = {
	id: number;
	title: string;
	minSelect: number;
	maxSelect: number;
	required: boolean;
};

type BundleDetailDto = {
	bundle: {
		id: number;
		variantId: number;
		bundleType: 'fixed_kit' | 'mix_and_match';
		pricingMode: string;
		discountBps: number;
		discountMinor: number;
		currencyCode: string;
		unitPriceMinor: number;
		availableQuantity: number;
	};
	slots: BundleSlotDto[];
	components: BundleComponentDto[];
};

type UpsellRecommendation = {
	ruleId: number;
	headline: string;
	ctaLabel: string;
	variantId: number;
	sku: string;
	title: string;
	currencyCode: string;
	unitPriceMinor: number;
	discountBps: number;
	discountedPriceMinor: number;
	offerToken: string | null;
	placement: string;
};

function formatMoney(minor: number, currency: string): string {
	const value = (minor / 100).toFixed(2);
	try {
		return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(minor / 100);
	} catch {
		return `${currency} ${value}`;
	}
}

function el<K extends keyof HTMLElementTagNameMap>(
	tag: K,
	className?: string,
	text?: string,
): HTMLElementTagNameMap[K] {
	const node = document.createElement(tag);
	if (className) {
		node.className = className;
	}
	if (text !== undefined) {
		node.textContent = text;
	}
	return node;
}

function computeDiscountMinor(pricingMode: string, componentSum: number, discountBps: number, discountMinor: number): number {
	if (pricingMode === 'component_sum_percent_off') {
		return Math.round((componentSum * discountBps) / 10000);
	}
	if (pricingMode === 'component_sum_fixed_off') {
		return Math.min(componentSum, discountMinor);
	}
	return 0;
}

async function initBundleBuilder(root: HTMLElement): Promise<void> {
	if (root.dataset.bundleWired === '1') {
		return;
	}
	root.dataset.bundleWired = '1';

	const bundleId = Number(root.dataset.bundleId || '0');
	const ctaLabel = root.dataset.ctaLabel || 'Add Bundle to Cart';
	const showSavings = root.dataset.showSavings !== '0';
	const container = root.querySelector<HTMLElement>('[data-bundle-container]');
	const status = root.querySelector<HTMLElement>('[data-bundle-status]');
	if (!container || bundleId <= 0) {
		return;
	}

	try {
		const res = await fetch(`/api/ecommerce/v1/bundles/${bundleId}`, {
			credentials: 'same-origin',
			headers: { Accept: 'application/json' },
		});
		if (!res.ok) {
			container.replaceChildren(el('p', 'ecom-bundle-builder__error', 'Bundle is currently unavailable.'));
			return;
		}
		const data = (await res.json().catch(() => null)) as BundleDetailDto | null;
		if (!data?.bundle) {
			container.replaceChildren(el('p', 'ecom-bundle-builder__error', 'Bundle is currently unavailable.'));
			return;
		}
		const wrapper = el('div', 'ecom-bundle-builder__content');

		const priceRow = el('div', 'ecom-bundle-builder__price');
		const priceStrong = el('strong', undefined, formatMoney(data.bundle.unitPriceMinor, data.bundle.currencyCode));
		const savingsSpan = el('span', 'ecom-bundle-builder__savings');
		const stockSpan = el(
			'span',
			'ecom-bundle-builder__stock',
			` · ${data.bundle.availableQuantity > 0 ? `${data.bundle.availableQuantity} available` : 'Out of stock'}`,
		);
		priceRow.append(priceStrong, savingsSpan, stockSpan);
		wrapper.append(priceRow);

		const selectedMap = new Map<number, { slotId: number | null; componentVariantId: number; quantityPerBundle: number }>();
		const componentsById = new Map<number, BundleComponentDto>();
		for (const comp of data.components) {
			componentsById.set(comp.componentVariantId, comp);
		}

		const button = el('button', 'ecom-bundle-builder__cta', ctaLabel);
		button.type = 'button';

		const recalculateMixAndMatch = (): void => {
			if (data.bundle.bundleType !== 'mix_and_match') {
				button.disabled = data.bundle.availableQuantity <= 0;
				return;
			}

			let sumMinor = 0;
			let minAvail = data.components.length > 0 ? Number.MAX_SAFE_INTEGER : 0;
			const countBySlot = new Map<number, number>();

			for (const sel of selectedMap.values()) {
				const comp = componentsById.get(sel.componentVariantId);
				if (!comp) {
					continue;
				}
				sumMinor += Math.max(0, comp.unitPriceMinor) * sel.quantityPerBundle;
				const possible = Math.floor(Math.max(0, comp.available) / Math.max(1, sel.quantityPerBundle));
				if (possible < minAvail) {
					minAvail = possible;
				}
				if (sel.slotId !== null) {
					countBySlot.set(sel.slotId, (countBySlot.get(sel.slotId) ?? 0) + sel.quantityPerBundle);
				}
			}

			if (selectedMap.size === 0) {
				minAvail = 0;
			}

			const discount = computeDiscountMinor(
				data.bundle.pricingMode,
				sumMinor,
				data.bundle.discountBps,
				data.bundle.discountMinor,
			);
			const netMinor = Math.max(0, sumMinor - discount);
			priceStrong.textContent = formatMoney(netMinor, data.bundle.currencyCode);
			savingsSpan.textContent = showSavings && discount > 0
				? ` (Save ${formatMoney(discount, data.bundle.currencyCode)})`
				: '';

			let validSlots = true;
			for (const slot of data.slots) {
				const picked = countBySlot.get(slot.id) ?? 0;
				if (slot.required && picked < slot.minSelect) {
					validSlots = false;
				}
				if (!slot.required && picked > 0 && picked < slot.minSelect) {
					validSlots = false;
				}
				if (picked > slot.maxSelect) {
					validSlots = false;
				}
			}

			stockSpan.textContent = ` · ${minAvail > 0 ? `${minAvail} available` : 'Select in-stock options'}`;
			button.disabled = !validSlots || minAvail <= 0 || selectedMap.size === 0;
		};

		if (data.bundle.bundleType === 'fixed_kit') {
			const list = el('ul', 'ecom-bundle-builder__components');
			for (const comp of data.components) {
				const item = el('li', 'ecom-bundle-builder__component', `${comp.quantity}× ${comp.title || comp.sku} (${comp.available} in stock)`);
				list.append(item);
			}
			wrapper.append(list);
			if (showSavings && (data.bundle.discountBps > 0 || data.bundle.discountMinor > 0)) {
				const discText = data.bundle.discountBps > 0
					? ` (Save ${(data.bundle.discountBps / 100).toFixed(0)}%)`
					: ` (Save ${formatMoney(data.bundle.discountMinor, data.bundle.currencyCode)})`;
				savingsSpan.textContent = discText;
			}
		} else {
			for (const slot of data.slots) {
				const fieldset = el('fieldset', 'ecom-bundle-builder__slot');
				fieldset.append(el('legend', undefined, `${slot.title} (${slot.minSelect}–${slot.maxSelect})`));
				const options = data.components.filter((c) => c.slotId === slot.id);
				const inputs: HTMLInputElement[] = [];

				for (const comp of options) {
					const label = el('label', 'ecom-bundle-builder__option');
					const input = document.createElement('input');
					input.type = slot.maxSelect === 1 ? 'radio' : 'checkbox';
					input.name = `bundle_${bundleId}_slot_${slot.id}`;
					input.value = String(comp.componentVariantId);
					input.checked = comp.defaultSelected && comp.available > 0;
					input.disabled = comp.available <= 0;
					inputs.push(input);

					if (input.checked) {
						selectedMap.set(comp.componentVariantId, {
							slotId: slot.id,
							componentVariantId: comp.componentVariantId,
							quantityPerBundle: comp.quantity,
						});
					}
					input.addEventListener('change', () => {
						if (input.type === 'radio') {
							for (const opt of options) {
								selectedMap.delete(opt.componentVariantId);
							}
						}
						if (input.checked) {
							if (input.type === 'checkbox') {
								let currentSlotCount = 0;
								for (const opt of options) {
									const existing = selectedMap.get(opt.componentVariantId);
									if (existing) {
										currentSlotCount += existing.quantityPerBundle;
									}
								}
								if (currentSlotCount + comp.quantity > slot.maxSelect) {
									input.checked = false;
									if (status) {
										status.textContent = `You can select at most ${slot.maxSelect} item(s) for "${slot.title}".`;
									}
									return;
								}
							}
							selectedMap.set(comp.componentVariantId, {
								slotId: slot.id,
								componentVariantId: comp.componentVariantId,
								quantityPerBundle: comp.quantity,
							});
						} else {
							selectedMap.delete(comp.componentVariantId);
						}
						if (status) {
							status.textContent = '';
						}
						recalculateMixAndMatch();
					});
					label.append(
						input,
						document.createTextNode(` ${comp.title || comp.sku} (${comp.available} in stock)`),
					);
					fieldset.append(label);
				}
				wrapper.append(fieldset);
			}
		}

		recalculateMixAndMatch();

		button.addEventListener('click', async () => {
			button.disabled = true;
			if (status) {
				status.textContent = 'Adding bundle…';
			}
			try {
				const addRes = await fetch(`/api/ecommerce/v1/bundles/${bundleId}/add-to-cart`, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						Accept: 'application/json',
					},
					body: JSON.stringify({
						quantity: 1,
						selectedComponents: data.bundle.bundleType === 'mix_and_match' ? Array.from(selectedMap.values()) : [],
					}),
				});
				const body = (await addRes.json().catch(() => ({}))) as { error?: string; cartId?: number; quantity?: number };
				if (status) {
					status.textContent = addRes.ok ? 'Bundle added to cart.' : (body.error || 'Could not add bundle.');
				}
				if (addRes.ok) {
					document.dispatchEvent(new CustomEvent('iikiti:cart:updated', { detail: body }));
				}
			} catch {
				if (status) {
					status.textContent = 'Network error while adding bundle.';
				}
			} finally {
				recalculateMixAndMatch();
			}
		});
		wrapper.append(button);

		container.replaceChildren(wrapper);
	} catch {
		container.replaceChildren(el('p', 'ecom-bundle-builder__error', 'Unable to load bundle details.'));
	}
}

async function initUpsellBlock(root: HTMLElement): Promise<void> {
	if (root.dataset.bundleWired === '1') {
		return;
	}
	root.dataset.bundleWired = '1';

	const placement = root.dataset.ecomUpsellPlacement || 'cart';
	const orderNumber = root.dataset.orderNumber || '';
	const maxItems = Number(root.dataset.maxItems || '0');
	const ctaOverride = root.dataset.ctaLabel || '';
	const container = root.querySelector<HTMLElement>('[data-upsell-container]');
	const status = root.querySelector<HTMLElement>('[data-upsell-status]');
	if (!container) {
		return;
	}

	const params = new URLSearchParams({ placement });
	if (orderNumber) {
		params.set('orderNumber', orderNumber);
	}
	const urlParams = new URLSearchParams(window.location.search);
	const guestToken = urlParams.get('guestOrderToken');

	const headers: Record<string, string> = { Accept: 'application/json' };
	if (guestToken) {
		headers['X-Guest-Order-Token'] = guestToken;
	}

	try {
		const res = await fetch(`/api/ecommerce/v1/upsells/recommendations?${params.toString()}`, {
			credentials: 'same-origin',
			headers,
		});
		if (!res.ok) {
			return;
		}
		const payload = (await res.json().catch(() => ({}))) as { recommendations?: UpsellRecommendation[] };
		let recs = payload.recommendations ?? [];
		if (maxItems > 0 && recs.length > maxItems) {
			recs = recs.slice(0, maxItems);
		}
		if (recs.length === 0) {
			root.hidden = true;
			return;
		}

		const cards: HTMLElement[] = [];
		for (const rec of recs) {
			const card = el('article', 'ecom-upsell-card');
			if (rec.headline) {
				card.append(el('p', 'ecom-upsell-card__headline', rec.headline));
			}
			card.append(el('h3', 'ecom-upsell-card__title', rec.title || rec.sku));
			const priceText = rec.discountBps > 0
				? `${formatMoney(rec.discountedPriceMinor, rec.currencyCode)} (was ${formatMoney(rec.unitPriceMinor, rec.currencyCode)})`
				: formatMoney(rec.unitPriceMinor, rec.currencyCode);
			card.append(el('p', 'ecom-upsell-card__price', priceText));

			if (rec.offerToken) {
				const btnLabel = placement === 'post_purchase' && ctaOverride
					? ctaOverride
					: (rec.ctaLabel || ctaOverride || 'Add');
				const btn = el('button', 'ecom-upsell-card__cta', btnLabel);
				btn.type = 'button';
				btn.addEventListener('click', async () => {
					btn.disabled = true;
					const endpoint = placement === 'post_purchase'
						? '/api/ecommerce/v1/upsells/post-purchase/accept'
						: '/api/ecommerce/v1/upsells/accept';
					const acceptHeaders: Record<string, string> = {
						'Content-Type': 'application/json',
						Accept: 'application/json',
					};
					if (guestToken) {
						acceptHeaders['X-Guest-Order-Token'] = guestToken;
					}
					try {
						const acceptRes = await fetch(endpoint, {
							method: 'POST',
							credentials: 'same-origin',
							headers: acceptHeaders,
							body: JSON.stringify({
								offerToken: rec.offerToken,
								orderNumber: orderNumber || undefined,
							}),
						});
						const body = (await acceptRes.json().catch(() => ({}))) as { error?: string; checkoutUrl?: string; cartId?: number };
						if (acceptRes.ok) {
							if (status) {
								status.textContent = placement === 'post_purchase'
									? 'Offer accepted! Redirecting to confirmation…'
									: 'Added to your cart.';
							}
							document.dispatchEvent(new CustomEvent('iikiti:cart:updated', { detail: body }));
							if (
								body.checkoutUrl
								&& placement === 'post_purchase'
								&& body.checkoutUrl.startsWith('/')
								&& !body.checkoutUrl.startsWith('//')
							) {
								window.location.assign(body.checkoutUrl);
							}
						} else {
							if (status) {
								status.textContent = body.error || 'Offer is no longer available.';
							}
							btn.disabled = false;
						}
					} catch {
						if (status) {
							status.textContent = 'Network error while accepting offer.';
						}
						btn.disabled = false;
					}
				});
				card.append(btn);
			}
			cards.push(card);
		}
		container.replaceChildren(...cards);
	} catch {
		// Fail closed silently on recommendation fetch failures.
	}
}

function bootstrap(): void {
	document.querySelectorAll<HTMLElement>('[data-ecom-bundle-builder]').forEach((node) => {
		void initBundleBuilder(node);
	});
	document.querySelectorAll<HTMLElement>('[data-ecom-upsell-placement]').forEach((node) => {
		void initUpsellBlock(node);
	});
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', bootstrap);
} else {
	bootstrap();
}
document.addEventListener('iikiti:init', bootstrap);
