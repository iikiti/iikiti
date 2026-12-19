/**
 * Progressive-enhancement storefront widgets (WAI-ARIA 1.2 address autocomplete combobox).
 * Uses textContent/DOM nodes exclusively (zero innerHTML) to prevent DOM XSS.
 */
export function initAddressAutocomplete(input: HTMLInputElement, listbox: HTMLElement): void {
	let timer: number | undefined;
	let controller: AbortController | null = null;
	let activeIndex = -1;

	function closeList(): void {
		listbox.replaceChildren();
		listbox.hidden = true;
		input.setAttribute('aria-expanded', 'false');
		input.removeAttribute('aria-activedescendant');
		activeIndex = -1;
	}

	function setActive(index: number): void {
		const options = listbox.querySelectorAll<HTMLLIElement>('[role="option"]');
		if (options.length === 0) return;
		activeIndex = (index + options.length) % options.length;
		options.forEach((opt, i) => {
			opt.setAttribute('aria-selected', String(i === activeIndex));
		});
		const active = options[activeIndex];
		if (active?.id) {
			input.setAttribute('aria-activedescendant', active.id);
		}
	}

	input.addEventListener('keydown', (e: KeyboardEvent) => {
		const options = listbox.querySelectorAll<HTMLLIElement>('[role="option"]');
		if (listbox.hidden || options.length === 0) return;
		if (e.key === 'ArrowDown') {
			e.preventDefault();
			setActive(activeIndex + 1);
		} else if (e.key === 'ArrowUp') {
			e.preventDefault();
			setActive(activeIndex <= 0 ? options.length - 1 : activeIndex - 1);
		} else if (e.key === 'Enter' && activeIndex >= 0 && options[activeIndex]) {
			e.preventDefault();
			input.value = options[activeIndex].textContent ?? '';
			closeList();
		} else if (e.key === 'Escape') {
			e.preventDefault();
			closeList();
		}
	});

	input.addEventListener('input', () => {
		window.clearTimeout(timer);
		controller?.abort();
		const query = input.value.trim();
		if (query.length < 3) {
			closeList();
			return;
		}
		timer = window.setTimeout(async () => {
			controller = new AbortController();
			try {
				const res = await fetch(`/api/ecommerce/v1/addresses/autocomplete?q=${encodeURIComponent(query)}`, {
					credentials: 'same-origin',
					signal: controller.signal,
				});
				if (!res.ok) return;
				const payload = await res.json();
				const suggestions: Array<{ label: string }> = Array.isArray(payload?.suggestions) ? payload.suggestions : [];
				listbox.replaceChildren();
				activeIndex = -1;
				suggestions.forEach((item, idx) => {
					const li = document.createElement('li');
					li.id = `${listbox.id || 'iikiti-addr'}-opt-${idx}`;
					li.setAttribute('role', 'option');
					li.setAttribute('aria-selected', 'false');
					li.textContent = String(item.label ?? '');
					li.addEventListener('click', () => {
						input.value = li.textContent ?? '';
						closeList();
					});
					listbox.appendChild(li);
				});
				listbox.hidden = suggestions.length === 0;
				input.setAttribute('aria-expanded', String(suggestions.length > 0));
			} catch {
				// Ignore aborted requests.
			}
		}, 250);
	});
}

/**
 * Hydrates store open/close hours banner and Shipping vs. In-Store Pickup selector.
 * Uses textContent/DOM nodes exclusively (zero innerHTML) to prevent DOM XSS.
 */
export function initStoreHoursAndFulfillment(root: HTMLElement = document.body): void {
	const banner = root.querySelector<HTMLElement>('#iikiti-store-hours-banner');
	const pickupLabel = root.querySelector<HTMLElement>('#iikiti-fulfillment-pickup-option');
	const shippingPanel = root.querySelector<HTMLElement>('#iikiti-shipping-panel');
	const pickupPanel = root.querySelector<HTMLElement>('#iikiti-pickup-panel');
	const shippingMethodsEl = root.querySelector<HTMLElement>('#iikiti-shipping-methods');
	const pickupLocationsEl = root.querySelector<HTMLElement>('#iikiti-pickup-locations');
	const pickupSlotsEl = root.querySelector<HTMLElement>('#iikiti-pickup-slots');
	const modeInputs = root.querySelectorAll<HTMLInputElement>('input[name="fulfillmentMode"]');

	async function persistFulfillment(payload: Record<string, unknown>): Promise<void> {
		await fetch('/api/ecommerce/v1/cart/fulfillment', {
			method: 'PUT',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(payload),
		}).catch(() => undefined);
	}

	function togglePanels(mode: string): void {
		if (shippingPanel) shippingPanel.hidden = mode !== 'shipping';
		if (pickupPanel) pickupPanel.hidden = mode !== 'pickup';
	}

	modeInputs.forEach((input) => {
		input.addEventListener('change', () => {
			if (!input.checked) return;
			togglePanels(input.value);
			if (input.value === 'shipping') {
				void persistFulfillment({ fulfillmentMode: 'shipping' });
			}
		});
	});

	void (async () => {
		try {
			const res = await fetch('/api/ecommerce/v1/store/hours', { credentials: 'same-origin' });
			if (res.ok && banner) {
				const hours = await res.json();
				if (hours && hours.isOpen === false) {
					const msg = typeof hours.closedMessage === 'string' && hours.closedMessage.trim() !== ''
						? hours.closedMessage.trim()
						: 'The store is currently closed.';
					const suffix = typeof hours.nextOpenAt === 'string' ? ` Next open: ${hours.nextOpenAt}` : '';
					banner.textContent = msg + suffix;
					banner.hidden = false;
				}
			}
		} catch {
			// Ignore transient store hours fetch errors.
		}

		try {
			const res = await fetch('/api/ecommerce/v1/checkout/fulfillment-options', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({}),
			});
			if (!res.ok) return;
			const data = await res.json();

			const methods: Array<{ code: string; name: string; amountMinor: number; currencyCode: string }> = Array.isArray(data?.shipping?.methods)
				? data.shipping.methods
				: [];
			if (shippingMethodsEl) {
				shippingMethodsEl.replaceChildren();
				methods.forEach((m) => {
					const lbl = document.createElement('label');
					const radio = document.createElement('input');
					radio.type = 'radio';
					radio.name = 'shippingMethodCode';
					radio.value = String(m.code ?? '');
					radio.addEventListener('change', () => {
						void persistFulfillment({ fulfillmentMode: 'shipping', shippingMethodCode: m.code });
					});
					lbl.appendChild(radio);
					lbl.appendChild(document.createTextNode(` ${m.name} (${(Number(m.amountMinor) / 100).toFixed(2)} ${m.currencyCode})`));
					shippingMethodsEl.appendChild(lbl);
				});
			}

			const locations: Array<{
				businessLocationId: number;
				locationName: string;
				stockStatus: string;
				slots: Array<{ start: string; end: string }>;
			}> = Array.isArray(data?.pickup?.locations) ? data.pickup.locations : [];

			if (pickupLabel) {
				pickupLabel.hidden = !data?.pickup?.available || locations.length === 0;
			}
			if (pickupLocationsEl) {
				pickupLocationsEl.replaceChildren();
				locations.forEach((loc) => {
					const btn = document.createElement('button');
					btn.type = 'button';
					btn.textContent = `${loc.locationName} (${loc.stockStatus})`;
					btn.addEventListener('click', () => {
						if (!pickupSlotsEl) return;
						pickupSlotsEl.replaceChildren();
						(Array.isArray(loc.slots) ? loc.slots : []).forEach((slot) => {
							const slotBtn = document.createElement('button');
							slotBtn.type = 'button';
							slotBtn.textContent = `${slot.start} - ${slot.end}`;
							slotBtn.addEventListener('click', () => {
								void persistFulfillment({
									fulfillmentMode: 'pickup',
									pickupLocationId: loc.businessLocationId,
									pickupWindowStart: slot.start,
									pickupWindowEnd: slot.end,
								});
							});
							pickupSlotsEl.appendChild(slotBtn);
						});
					});
					pickupLocationsEl.appendChild(btn);
				});
			}
		} catch {
			// Ignore transient fulfillment options fetch errors.
		}
	})();
}

if (typeof document !== 'undefined') {
	const initCheckout = (): void => {
		const container = document.querySelector<HTMLElement>('.iikiti-checkout-flow');
		if (!container) return;
		const addrInput = container.querySelector<HTMLInputElement>('#iikiti-address-search');
		const addrList = container.querySelector<HTMLElement>('#iikiti-address-suggestions');
		if (addrInput && addrList) {
			initAddressAutocomplete(addrInput, addrList);
		}
		initStoreHoursAndFulfillment(container);
	};
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initCheckout, { once: true });
	} else {
		initCheckout();
	}
}
