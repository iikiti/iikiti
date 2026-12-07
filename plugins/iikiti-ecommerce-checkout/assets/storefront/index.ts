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
