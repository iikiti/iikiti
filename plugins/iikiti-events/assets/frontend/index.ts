/**
 * Progressive-enhancement frontend widget loader for iikiti-events.
 * Strictly CSP-safe (no eval, no inline scripts, DOM textContent escaping).
 */
export function isSafeRelativeUrl(url: unknown): url is string {
	return typeof url === 'string' && url.startsWith('/') && !url.startsWith('//') && !url.includes('\\');
}

async function hydrateCalendar(root: HTMLElement): Promise<void> {
	const limit = Math.max(1, Math.min(100, Number(root.dataset.limit || '12')));
	const target = root.querySelector('.iikiti-events-calendar__list');
	if (!target) return;

	const res = await fetch(`/api/events/v1/events?limit=${encodeURIComponent(String(limit))}`, {
		credentials: 'same-origin',
	});
	if (!res.ok) {
		target.textContent = 'Unable to load upcoming events.';
		return;
	}
	const data = await res.json();
	const items: Array<Record<string, unknown>> = Array.isArray(data.items) ? data.items : [];
	if (items.length === 0) {
		target.textContent = 'No upcoming events scheduled.';
		return;
	}

	const list = document.createElement('ul');
	list.className = 'iikiti-events-list';
	for (const ev of items) {
		const li = document.createElement('li');
		const title = document.createElement('strong');
		title.textContent = String(ev.title || '');
		li.appendChild(title);
		if (ev.startAt) {
			const date = document.createElement('span');
			date.textContent = ` — ${new Date(String(ev.startAt)).toLocaleString()}`;
			li.appendChild(date);
		}
		if (isSafeRelativeUrl(ev.icsUrl)) {
			const link = document.createElement('a');
			link.href = ev.icsUrl;
			link.textContent = ' .ics';
			li.appendChild(link);
		}
		list.appendChild(li);
	}
	target.replaceChildren(list);
}

async function hydrateEventCard(root: HTMLElement): Promise<void> {
	const slug = root.dataset.eventSlug || '';
	if (!slug) return;

	const res = await fetch(`/api/events/v1/events/${encodeURIComponent(slug)}`, { credentials: 'same-origin' });
	if (!res.ok) {
		root.textContent = 'Event unavailable.';
		return;
	}
	const ev = await res.json();
	const title = document.createElement('h4');
	title.textContent = String(ev.title || slug);
	const children: Node[] = [title];
	if (ev.startAt) {
		const dt = document.createElement('p');
		dt.textContent = new Date(String(ev.startAt)).toLocaleString();
		children.push(dt);
	}
	if (root.dataset.showVenue === '1' && ev.venueName) {
		const venue = document.createElement('p');
		venue.textContent = String(ev.venueName);
		children.push(venue);
	}
	if (isSafeRelativeUrl(ev.icsUrl)) {
		const link = document.createElement('a');
		link.href = ev.icsUrl;
		link.textContent = 'Download .ics';
		children.push(link);
	}
	root.replaceChildren(...children);
}

async function hydrateTicketWidget(root: HTMLElement): Promise<void> {
	const slug = root.dataset.eventSlug || '';
	const body = root.querySelector('.iikiti-event-tickets__body');
	if (!slug || !body) return;

	const res = await fetch(`/api/events/v1/events/${encodeURIComponent(slug)}`, { credentials: 'same-origin' });
	if (!res.ok) {
		body.textContent = 'Event details unavailable.';
		return;
	}
	const ev = await res.json();
	const tiers: Array<Record<string, unknown>> = Array.isArray(ev.tiers) ? ev.tiers : [];
	const occurrences: Array<Record<string, unknown>> = Array.isArray(ev.occurrences) ? ev.occurrences : [];
	if (tiers.length === 0 || occurrences.length === 0) {
		body.textContent = 'Registration is not currently open.';
		return;
	}

	const form = document.createElement('form');
	form.className = 'iikiti-event-tickets__form';

	const occSelect = document.createElement('select');
	occSelect.name = 'occurrenceId';
	for (const occ of occurrences) {
		const opt = document.createElement('option');
		opt.value = String(occ.id);
		opt.textContent = occ.startAt ? new Date(String(occ.startAt)).toLocaleString() : String(occ.occurrenceKey);
		occSelect.appendChild(opt);
	}

	const tierSelect = document.createElement('select');
	tierSelect.name = 'tierId';
	for (const tier of tiers) {
		const opt = document.createElement('option');
		opt.value = String(tier.id);
		const price = Number(tier.priceMinor || 0) > 0 ? `${String(tier.currencyCode || 'USD')} ${(Number(tier.priceMinor) / 100).toFixed(2)}` : 'Free';
		opt.textContent = `${String(tier.name)} (${price})`;
		tierSelect.appendChild(opt);
	}

	const nameInput = document.createElement('input');
	nameInput.name = 'attendeeName';
	nameInput.placeholder = 'Full name';
	nameInput.required = true;

	const emailInput = document.createElement('input');
	emailInput.type = 'email';
	emailInput.name = 'attendeeEmail';
	emailInput.placeholder = 'Email address';
	emailInput.required = true;

	const submit = document.createElement('button');
	submit.type = 'submit';
	submit.textContent = 'Reserve / Register';

	const status = document.createElement('p');
	status.setAttribute('aria-live', 'polite');

	form.addEventListener('submit', async (event) => {
		event.preventDefault();
		submit.disabled = true;
		status.textContent = 'Submitting…';
		try {
			const bookingRes = await fetch('/api/events/v1/bookings', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					occurrenceId: Number(occSelect.value),
					tierId: Number(tierSelect.value),
					quantity: 1,
					attendeeName: nameInput.value.trim(),
					attendeeEmail: emailInput.value.trim(),
				}),
			});
			const payload = await bookingRes.json();
			if (!bookingRes.ok) {
				status.textContent = String(payload.error || 'Booking failed.');
				return;
			}
			if (isSafeRelativeUrl(payload.checkoutUrl)) {
				window.location.assign(payload.checkoutUrl);
				return;
			}
			status.textContent = `Confirmed! Booking #${String(payload.bookingNumber || '')}`;
			form.reset();
		} catch {
			status.textContent = 'Network error submitting booking.';
		} finally {
			submit.disabled = false;
		}
	});

	form.append(occSelect, tierSelect, nameInput, emailInput, submit, status);
	body.replaceChildren(form);
}

async function hydrateBookingWidget(root: HTMLElement): Promise<void> {
	const slug = root.dataset.resourceSlug || '';
	const daysAhead = Math.max(1, Math.min(90, Number(root.dataset.daysAhead || '14')));
	const body = root.querySelector('.iikiti-resource-booking__body');
	if (!slug || !body) return;

	const from = new Date();
	const to = new Date(from.getTime() + daysAhead * 86400_000);
	const url = `/api/events/v1/resources/${encodeURIComponent(slug)}/slots?from=${encodeURIComponent(from.toISOString())}&to=${encodeURIComponent(to.toISOString())}`;

	const res = await fetch(url, { credentials: 'same-origin' });
	if (!res.ok) {
		body.textContent = 'Booking slots unavailable.';
		return;
	}
	const data = await res.json();
	const slots: Array<Record<string, unknown>> = Array.isArray(data.slots) ? data.slots : [];
	if (slots.length === 0) {
		body.textContent = 'No available slots in the selected window.';
		return;
	}

	const list = document.createElement('ul');
	for (const slot of slots.slice(0, 12)) {
		const li = document.createElement('li');
		li.textContent = `${new Date(String(slot.startAt)).toLocaleString()} (${String(slot.remaining)} left)`;
		list.appendChild(li);
	}
	body.replaceChildren(list);
}

export function initEventsWidgets(): void {
	document.querySelectorAll<HTMLElement>('[data-events-widget="calendar"]').forEach((el) => void hydrateCalendar(el));
	document.querySelectorAll<HTMLElement>('[data-events-widget="card"]').forEach((el) => void hydrateEventCard(el));
	document.querySelectorAll<HTMLElement>('[data-events-widget="tickets"]').forEach((el) => void hydrateTicketWidget(el));
	document.querySelectorAll<HTMLElement>('[data-events-widget="booking"]').forEach((el) => void hydrateBookingWidget(el));
}

if (typeof document !== 'undefined' && typeof window !== 'undefined' && typeof Element !== 'undefined') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initEventsWidgets);
	} else {
		initEventsWidgets();
	}
}
