/**
 * iikiti Customer & Member Portal progressive-enhancement client.
 *
 * - Keeps API session token strictly in module memory (no localStorage/sessionStorage/cookies).
 * - Uses DOM-safe textContent / createElement (zero innerHTML with untrusted data).
 * - Handles Sudo Mode (403 reauthentication_required) with a clickable /login link.
 */

let cachedApiToken: string | null = null;

export function resetPortalTokenCache(): void {
	cachedApiToken = null;
}

export function extractFilenameFromDisposition(header: string | null, fallback: string): string {
	if (!header) {
		return fallback;
	}
	const match = /filename="?([^";\r\n]+)"?/i.exec(header);
	if (!match || !match[1]) {
		return fallback;
	}
	const sanitized = match[1].replace(/[\\/]/g, '_').replace(/^\.+/, '');
	return sanitized || fallback;
}

async function getApiToken(): Promise<string> {
	if (cachedApiToken) {
		return cachedApiToken;
	}
	const res = await fetch('/api/auth/session-token', {
		method: 'POST',
		credentials: 'same-origin',
		headers: { Accept: 'application/json' },
	});
	if (!res.ok) {
		throw new Error('Please sign in to continue.');
	}
	const data = (await res.json()) as { token?: string };
	if (!data.token) {
		throw new Error('Unable to obtain session token.');
	}
	cachedApiToken = data.token;
	return cachedApiToken;
}

async function apiFetch(url: string, init: RequestInit = {}, retried = false): Promise<Response> {
	const token = await getApiToken();
	const headers = new Headers(init.headers);
	headers.set('X-AUTH-TOKEN', token);
	if (init.body && !headers.has('Content-Type')) {
		headers.set('Content-Type', 'application/json');
	}
	const res = await fetch(url, { ...init, headers, credentials: 'same-origin' });
	if (res.status === 401 && !retried) {
		cachedApiToken = null;
		return apiFetch(url, init, true);
	}
	return res;
}

async function mfaFetch(url: string, method: string, csrfToken: string, body?: unknown): Promise<Response> {
	const headers: Record<string, string> = {
		Accept: 'application/json',
		'X-CSRF-Token': csrfToken,
	};
	const init: RequestInit = { method, credentials: 'same-origin', headers };
	if (body !== undefined) {
		headers['Content-Type'] = 'application/json';
		init.body = JSON.stringify(body);
	}
	return fetch(url, init);
}

function setStatus(root: Element, message: string, isError = false): void {
	const box = root.querySelector('[data-portal-status]');
	if (!box) {
		return;
	}
	box.textContent = message;
	box.setAttribute('role', isError ? 'alert' : 'status');
	box.classList.toggle('iikiti-portal-status--error', isError);
	box.classList.toggle('iikiti-portal-status--success', !isError && message.length > 0);
}

async function handleApiError(root: Element, res: Response): Promise<void> {
	const box = root.querySelector('[data-portal-status]');
	try {
		const data = (await res.json()) as { error?: string; message?: string; code?: string };
		if (res.status === 403 && data.code === 'reauthentication_required' && box) {
			box.textContent = '';
			box.setAttribute('role', 'alert');
			box.classList.add('iikiti-portal-status--error');
			box.appendChild(document.createTextNode('Recent sign-in required. Please '));
			const link = document.createElement('a');
			link.href = '/login';
			link.textContent = 're-authenticate';
			box.appendChild(link);
			box.appendChild(document.createTextNode(' and try again.'));
			return;
		}
		setStatus(root, data.message ?? data.error ?? `Request failed (${res.status}).`, true);
	} catch {
		setStatus(root, `Request failed (${res.status}).`, true);
	}
}

function triggerBlobDownload(blob: Blob, filename: string): void {
	const url = URL.createObjectURL(blob);
	const a = document.createElement('a');
	a.href = url;
	a.download = filename;
	document.body.appendChild(a);
	a.click();
	a.remove();
	setTimeout(() => URL.revokeObjectURL(url), 1000);
}

async function withBusy(el: Element, fn: () => Promise<void>): Promise<void> {
	const btn = el instanceof HTMLButtonElement ? el : null;
	if (btn?.disabled) {
		return;
	}
	if (btn) {
		btn.disabled = true;
		btn.setAttribute('aria-busy', 'true');
	}
	try {
		await fn();
	} finally {
		if (btn) {
			btn.disabled = false;
			btn.removeAttribute('aria-busy');
		}
	}
}

async function loadPasskeys(sectionEl: Element): Promise<void> {
	const list = sectionEl.querySelector('[data-passkeys-list]');
	if (!list) {
		return;
	}
	const res = await fetch('/api/auth/webauthn/credentials', { credentials: 'same-origin' });
	if (!res.ok) {
		return;
	}
	const data = (await res.json()) as { credentials?: Array<{ id: number | string; label?: string }>; csrfToken?: string };
	list.textContent = '';
	const creds = data.credentials ?? [];
	if (creds.length === 0) {
		const li = document.createElement('li');
		li.className = 'iikiti-portal-muted';
		li.textContent = 'No passkeys registered yet.';
		list.appendChild(li);
		return;
	}
	for (const cred of creds) {
		const li = document.createElement('li');
		li.className = 'iikiti-portal-list__item';
		const label = document.createElement('strong');
		label.textContent = cred.label || `Passkey #${cred.id}`;
		const btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'iikiti-portal-btn iikiti-portal-btn--danger';
		btn.textContent = 'Revoke';
		btn.setAttribute('data-portal-action', 'revoke-passkey');
		btn.setAttribute('data-credential-id', String(cred.id));
		btn.setAttribute('aria-label', `Revoke ${label.textContent}`);
		li.appendChild(label);
		li.appendChild(btn);
		list.appendChild(li);
	}
}

function wireHub(hubEl: Element): void {
	if (!hubEl || typeof hubEl.getAttribute !== 'function' || hubEl.getAttribute('data-portal-hub-wired') === '1') {
		return;
	}
	hubEl.setAttribute('data-portal-hub-wired', '1');
	const layout = hubEl.getAttribute('data-iikiti-portal-layout') ?? 'tabs';
	if (layout === 'stacked') {
		return;
	}

	const body = hubEl.querySelector('[data-portal-hub-body]');
	if (!body) {
		return;
	}
	const sections = Array.from(body.querySelectorAll('[data-iikiti-portal-section]'));
	if (sections.length < 2) {
		return;
	}

	const wrapper = document.createElement('div');
	wrapper.className = 'iikiti-portal-hub__layout';
	const tablist = document.createElement('div');
	tablist.className = 'iikiti-portal-tablist';
	tablist.setAttribute('role', 'tablist');
	tablist.setAttribute('aria-label', 'Account sections');

	const tabs: HTMLButtonElement[] = [];
	const activate = (idx: number): void => {
		tabs.forEach((tab, i) => {
			const active = i === idx;
			tab.setAttribute('aria-selected', active ? 'true' : 'false');
			tab.tabIndex = active ? 0 : -1;
			sections[i].toggleAttribute('hidden', !active);
		});
	};

	sections.forEach((sec, idx) => {
		const key = sec.getAttribute('data-iikiti-portal-section') ?? `section-${idx}`;
		const heading = sec.querySelector('.iikiti-portal-card__title')?.textContent?.trim() || key;
		const tabId = `iikiti-portal-tab-${key}-${idx}`;
		const panelId = `iikiti-portal-panel-${key}-${idx}`;
		sec.id = panelId;
		sec.setAttribute('role', 'tabpanel');
		sec.setAttribute('aria-labelledby', tabId);

		const tab = document.createElement('button');
		tab.type = 'button';
		tab.id = tabId;
		tab.className = 'iikiti-portal-tab';
		tab.setAttribute('role', 'tab');
		tab.setAttribute('aria-controls', panelId);
		tab.textContent = heading;
		tab.addEventListener('click', () => activate(idx));
		tab.addEventListener('keydown', (e) => {
			if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
				e.preventDefault();
				const next = (idx + 1) % tabs.length;
				activate(next);
				tabs[next].focus();
			} else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
				e.preventDefault();
				const prev = (idx - 1 + tabs.length) % tabs.length;
				activate(prev);
				tabs[prev].focus();
			} else if (e.key === 'Home') {
				e.preventDefault();
				activate(0);
				tabs[0].focus();
			} else if (e.key === 'End') {
				e.preventDefault();
				activate(tabs.length - 1);
				tabs[tabs.length - 1].focus();
			}
		});
		tabs.push(tab);
		tablist.appendChild(tab);
	});

	body.parentNode?.insertBefore(wrapper, body);
	wrapper.appendChild(tablist);
	wrapper.appendChild(body);
	activate(0);
}

function wireSection(sectionEl: Element): void {
	if (!sectionEl || typeof sectionEl.getAttribute !== 'function' || sectionEl.getAttribute('data-portal-wired') === '1') {
		return;
	}
	sectionEl.setAttribute('data-portal-wired', '1');

	const sectionType = sectionEl.getAttribute('data-iikiti-portal-section');
	if (sectionType === 'security') {
		void loadPasskeys(sectionEl);
	}

	sectionEl.querySelectorAll('details[data-portal-order-details]').forEach((details) => {
		details.addEventListener('toggle', async () => {
			if (!(details as HTMLDetailsElement).open || details.getAttribute('data-loaded') === '1') {
				return;
			}
			const orderNumber = details.getAttribute('data-portal-order-details') ?? '';
			const body = details.querySelector('[data-order-detail-body]');
			if (!body) return;
			try {
				const res = await apiFetch(`/api/ecommerce/v1/account/orders/${encodeURIComponent(orderNumber)}`);
				if (!res.ok) {
					body.textContent = 'Unable to load order details.';
					return;
				}
				const detail = (await res.json()) as { items?: Array<{ title: string; quantity: number; totalMinor: number }>; currencyCode?: string };
				body.textContent = '';
				const ul = document.createElement('ul');
				ul.className = 'iikiti-portal-list';
				for (const item of detail.items ?? []) {
					const li = document.createElement('li');
					li.textContent = `${item.title} × ${item.quantity} (${detail.currencyCode ?? ''} ${(item.totalMinor / 100).toFixed(2)})`;
					ul.appendChild(li);
				}
				body.appendChild(ul);
				details.setAttribute('data-loaded', '1');
			} catch {
				body.textContent = 'Unable to load order details.';
			}
		});
	});

	sectionEl.addEventListener('click', async (event) => {
		const target = (event.target as Element | null)?.closest('[data-portal-action]');
		if (!target) {
			return;
		}
		const action = target.getAttribute('data-portal-action');
		await withBusy(target, async () => {
			try {
				if (action === 'download-invoice') {
					const orderNumber = target.getAttribute('data-order-number') ?? '';
					const res = await apiFetch(`/api/ecommerce/v1/account/orders/${encodeURIComponent(orderNumber)}/invoice`);
					if (!res.ok) return handleApiError(sectionEl, res);
					const ct = res.headers.get('Content-Type') ?? '';
					const fallback = `invoice-${orderNumber}.${ct.includes('pdf') ? 'pdf' : 'html'}`;
					const filename = extractFilenameFromDisposition(res.headers.get('Content-Disposition'), fallback);
					triggerBlobDownload(await res.blob(), filename);
				} else if (action === 'download-entitlement') {
					const id = target.getAttribute('data-entitlement-id') ?? '';
					const res = await apiFetch(`/api/ecommerce/v1/account/downloads/${encodeURIComponent(id)}`);
					if (!res.ok) return handleApiError(sectionEl, res);
					const filename = extractFilenameFromDisposition(res.headers.get('Content-Disposition'), `download-${id}`);
					triggerBlobDownload(await res.blob(), filename);
				} else if (action === 'cancel-order') {
					const orderNumber = target.getAttribute('data-order-number') ?? '';
					const res = await apiFetch(`/api/ecommerce/v1/orders/${encodeURIComponent(orderNumber)}/cancel`, { method: 'POST' });
					if (!res.ok) return handleApiError(sectionEl, res);
					const row = target.closest('li[data-order-number]');
					const badge = row?.querySelector('[data-order-state]');
					if (badge) badge.textContent = 'cancelled';
					target.remove();
					setStatus(sectionEl, `Order ${orderNumber} cancelled.`);
				} else if (action === 'sub-update-payment') {
					const subId = target.getAttribute('data-subscription-id') ?? '';
					const res = await apiFetch(`/api/ecommerce/v1/account/subscriptions/${encodeURIComponent(subId)}/payment-method/update-session`, {
						method: 'POST',
						body: JSON.stringify({}),
					});
					if (!res.ok) return handleApiError(sectionEl, res);
					const data = (await res.json()) as { mode?: string; redirectUrl?: string; message?: string };
					if (data.mode === 'hosted' && data.redirectUrl && /^https:\/\//i.test(data.redirectUrl)) {
						window.location.assign(data.redirectUrl);
					} else if (data.mode === 'nonce' && /^\d+$/.test(subId)) {
						window.location.assign(`/account/subscriptions/${subId}/update-payment`);
					} else {
						setStatus(sectionEl, data.message ?? 'Self-service payment update is unavailable for this gateway.', true);
					}
				} else if (action === 'sub-retry-payment') {
					const subId = target.getAttribute('data-subscription-id') ?? '';
					const res = await apiFetch(`/api/ecommerce/v1/account/subscriptions/${encodeURIComponent(subId)}/retry-payment`, {
						method: 'POST',
					});
					if (!res.ok) return handleApiError(sectionEl, res);
					const updated = (await res.json()) as { action?: string; state?: string; message?: string };
					const row = target.closest('li[data-subscription-id]');
					const badge = row?.querySelector('[data-sub-state]');
					if (badge && updated.state) badge.textContent = updated.state.replace(/_/g, ' ');
					if (updated.action === 'recovered') {
						row?.querySelector('[data-sub-dunning-banner]')?.remove();
						row?.querySelector('[data-portal-action="sub-retry-payment"]')?.remove();
						setStatus(sectionEl, `Subscription #${subId} payment succeeded and access is restored.`);
					} else {
						setStatus(
							sectionEl,
							updated.message ?? `Retry status: ${updated.action ?? 'processed'}.`,
							updated.action === 'failed_retry_scheduled' || updated.action === 'failed_exhausted' || updated.action === 'exhausted',
						);
					}
				} else if (action === 'sub-pause' || action === 'sub-resume' || action === 'sub-cancel') {
					const subId = target.getAttribute('data-subscription-id') ?? '';
					const op = action.replace('sub-', '');
					const immediate = target.getAttribute('data-cancel-immediate') === '1';
					const res = await apiFetch(`/api/ecommerce/v1/account/subscriptions/${encodeURIComponent(subId)}/${op}`, {
						method: 'POST',
						body: op === 'cancel' ? JSON.stringify({ immediate }) : undefined,
					});
					if (!res.ok) return handleApiError(sectionEl, res);
					const updated = (await res.json()) as { state?: string };
					const badge = target.closest('li[data-subscription-id]')?.querySelector('[data-sub-state]');
					if (badge && updated.state) badge.textContent = updated.state.replace(/_/g, ' ');
					setStatus(sectionEl, `Subscription #${subId} updated.`);
				} else if (action === 'sub-proration-preview' || action === 'sub-change-plan') {
					const subId = target.getAttribute('data-subscription-id') ?? '';
					const select = sectionEl.querySelector(`select[data-plan-select="${subId}"]`) as HTMLSelectElement | null;
					const planId = Number(select?.value ?? 0);
					if (!planId) return;
					const endpoint = action === 'sub-proration-preview' ? 'change-plan/preview' : 'change-plan';
					const res = await apiFetch(`/api/ecommerce/v1/account/subscriptions/${encodeURIComponent(subId)}/${endpoint}`, {
						method: 'POST',
						body: JSON.stringify({ planId }),
					});
					if (!res.ok) return handleApiError(sectionEl, res);
					const data = (await res.json()) as { prorationMinor?: number; currencyCode?: string };
					if (action === 'sub-proration-preview') {
						const out = sectionEl.querySelector(`[data-proration-output="${subId}"]`);
						if (out && typeof data.prorationMinor === 'number') {
							out.textContent = `Estimated proration: ${data.currencyCode ?? ''} ${(data.prorationMinor / 100).toFixed(2)}`;
						}
					} else {
						setStatus(sectionEl, `Subscription #${subId} switched to plan #${planId}.`);
					}
				} else if (action === 'set-default-shipping') {
					const id = target.getAttribute('data-address-id') ?? '';
					const res = await apiFetch(`/api/ecommerce/v1/account/addresses/${encodeURIComponent(id)}`, {
						method: 'PATCH',
						body: JSON.stringify({ isDefaultShipping: true }),
					});
					if (!res.ok) return handleApiError(sectionEl, res);
					setStatus(sectionEl, 'Default shipping address updated.');
				} else if (action === 'delete-address') {
					const id = target.getAttribute('data-address-id') ?? '';
					const res = await apiFetch(`/api/ecommerce/v1/account/addresses/${encodeURIComponent(id)}`, { method: 'DELETE' });
					if (!res.ok) return handleApiError(sectionEl, res);
					target.closest('li[data-address-id]')?.remove();
					setStatus(sectionEl, 'Address deleted.');
				} else if (action === 'register-passkey') {
					if (typeof window === 'undefined' || !('PublicKeyCredential' in window)) {
						setStatus(sectionEl, 'Passkeys are not supported in this browser.', true);
						return;
					}
					const statusRes = await fetch('/api/auth/webauthn/credentials', { credentials: 'same-origin' });
					if (!statusRes.ok) return handleApiError(sectionEl, statusRes);
					const { csrfToken } = (await statusRes.json()) as { csrfToken: string };
					const optRes = await mfaFetch('/api/auth/webauthn/register/options', 'POST', csrfToken);
					if (!optRes.ok) return handleApiError(sectionEl, optRes);
					setStatus(sectionEl, 'Follow your browser prompt to register a passkey.');
				} else if (action === 'revoke-passkey') {
					const credId = target.getAttribute('data-credential-id') ?? '';
					const statusRes = await fetch('/api/auth/webauthn/credentials', { credentials: 'same-origin' });
					if (!statusRes.ok) return handleApiError(sectionEl, statusRes);
					const { csrfToken } = (await statusRes.json()) as { csrfToken: string };
					const res = await mfaFetch(`/api/auth/webauthn/credentials/${encodeURIComponent(credId)}`, 'DELETE', csrfToken);
					if (!res.ok) return handleApiError(sectionEl, res);
					await loadPasskeys(sectionEl);
					setStatus(sectionEl, 'Passkey revoked.');
				} else if (action === 'totp-start') {
					const statusRes = await fetch('/api/auth/mfa/totp/status', { credentials: 'same-origin' });
					if (!statusRes.ok) return handleApiError(sectionEl, statusRes);
					const { csrfToken } = (await statusRes.json()) as { csrfToken: string };
					const startRes = await mfaFetch('/api/auth/mfa/totp/enroll/start', 'POST', csrfToken);
					if (!startRes.ok) return handleApiError(sectionEl, startRes);
					const startData = (await startRes.json()) as { secret?: string; provisioningUri?: string };
					const box = sectionEl.querySelector('[data-totp-enroll-box]');
					if (box) {
						box.textContent = '';
						const p = document.createElement('p');
						p.textContent = `Secret key: ${startData.secret ?? ''}`;
						const form = document.createElement('form');
						form.className = 'iikiti-portal-form';
						form.setAttribute('data-portal-form', 'totp-confirm');
						form.setAttribute('data-csrf-token', csrfToken);
						const input = document.createElement('input');
						input.type = 'text';
						input.name = 'code';
						input.required = true;
						input.setAttribute('inputmode', 'numeric');
						input.setAttribute('autocomplete', 'one-time-code');
						input.placeholder = '6-digit code';
						const submit = document.createElement('button');
						submit.type = 'submit';
						submit.className = 'iikiti-portal-btn iikiti-portal-btn--primary';
						submit.textContent = 'Confirm Authenticator';
						form.appendChild(input);
						form.appendChild(submit);
						box.appendChild(p);
						box.appendChild(form);
						box.removeAttribute('hidden');
						input.focus();
					}
				} else if (action === 'email-mfa-enable' || action === 'email-mfa-disable') {
					const statusRes = await fetch('/api/auth/mfa/email/status', { credentials: 'same-origin' });
					if (!statusRes.ok) return handleApiError(sectionEl, statusRes);
					const { csrfToken } = (await statusRes.json()) as { csrfToken: string };
					const op = action === 'email-mfa-enable' ? 'enable' : 'disable';
					const res = await mfaFetch(`/api/auth/mfa/email/${op}`, 'POST', csrfToken);
					if (!res.ok) return handleApiError(sectionEl, res);
					setStatus(sectionEl, op === 'enable' ? 'Email MFA enabled.' : 'Email MFA disabled.');
				} else if (action === 'totp-disable') {
					const statusRes = await fetch('/api/auth/mfa/totp/status', { credentials: 'same-origin' });
					if (!statusRes.ok) return handleApiError(sectionEl, statusRes);
					const { csrfToken } = (await statusRes.json()) as { csrfToken: string };
					const res = await mfaFetch('/api/auth/mfa/totp', 'DELETE', csrfToken);
					if (!res.ok) return handleApiError(sectionEl, res);
					setStatus(sectionEl, 'Authenticator app MFA disabled.');
				} else if (action === 'license-reveal') {
					const licId = target.getAttribute('data-license-id') ?? '';
					if (!/^\d+$/.test(licId)) return;
					const display = sectionEl.querySelector(`[data-license-key-display="${licId}"]`);
					if (target.getAttribute('data-revealed') === '1') {
						if (display) {
							display.textContent = target.getAttribute('data-masked-key') ?? display.textContent;
						}
						target.removeAttribute('data-revealed');
						target.textContent = 'Reveal Key';
						return;
					}
					const res = await apiFetch(`/api/ecommerce/v1/account/licenses/${encodeURIComponent(licId)}/reveal`, {
						method: 'POST',
					});
					if (!res.ok) return handleApiError(sectionEl, res);
					const data = (await res.json()) as { licenseKey?: string };
					if (data.licenseKey) {
						if (display) {
							if (!target.hasAttribute('data-masked-key')) {
								target.setAttribute('data-masked-key', display.textContent ?? '');
							}
							display.textContent = data.licenseKey;
						}
						target.setAttribute('data-revealed', '1');
						target.textContent = 'Hide Key';
						try {
							await navigator.clipboard.writeText(data.licenseKey);
							setStatus(sectionEl, 'License key revealed and copied to clipboard.');
						} catch {
							setStatus(sectionEl, 'License key revealed.');
						}
					}
				} else if (action === 'license-deactivate') {
					const licId = target.getAttribute('data-license-id') ?? '';
					const actId = target.getAttribute('data-activation-id') ?? '';
					if (!/^\d+$/.test(licId) || !/^\d+$/.test(actId)) return;
					if (typeof window !== 'undefined' && typeof window.confirm === 'function' && !window.confirm('Deactivate this device seat?')) {
						return;
					}
					const res = await apiFetch(
						`/api/ecommerce/v1/account/licenses/${encodeURIComponent(licId)}/activations/${encodeURIComponent(actId)}/deactivate`,
						{ method: 'POST' },
					);
					if (!res.ok) return handleApiError(sectionEl, res);
					const row = sectionEl.querySelector(`li[data-activation-id="${actId}"]`);
					row?.remove();
					const list = sectionEl.querySelector(`ul[data-license-activations="${licId}"]`);
					if (list && list.querySelectorAll('li[data-activation-id]').length === 0) {
						list.remove();
					}
					const seatEl = sectionEl.querySelector(`[data-license-seats="${licId}"]`);
					if (seatEl) {
						const next = Math.max(0, Number.parseInt(seatEl.textContent ?? '0', 10) - 1);
						seatEl.textContent = String(next);
					}
					setStatus(sectionEl, 'Device seat deactivated.');
				} else if (action === 'backup-codes-regenerate') {
					const statusRes = await fetch('/api/auth/mfa/backup-codes/status', { credentials: 'same-origin' });
					if (!statusRes.ok) return handleApiError(sectionEl, statusRes);
					const { csrfToken } = (await statusRes.json()) as { csrfToken: string };
					const res = await mfaFetch('/api/auth/mfa/backup-codes/regenerate', 'POST', csrfToken);
					if (!res.ok) return handleApiError(sectionEl, res);
					const data = (await res.json()) as { codes?: string[] };
					const out = sectionEl.querySelector('[data-backup-codes-output]');
					if (out && Array.isArray(data.codes)) {
						out.textContent = '';
						const pre = document.createElement('pre');
						pre.textContent = data.codes.join('\n');
						out.appendChild(pre);
						out.removeAttribute('hidden');
					}
					setStatus(sectionEl, 'New backup codes generated. Save them now — they will not be shown again.');
				}
			} catch (err) {
				setStatus(sectionEl, err instanceof Error ? err.message : 'Action failed.', true);
			}
		});
	});

	sectionEl.addEventListener('submit', async (event) => {
		const form = (event.target as Element | null)?.closest('form[data-portal-form]') as HTMLFormElement | null;
		if (!form) {
			return;
		}
		event.preventDefault();
		const kind = form.getAttribute('data-portal-form');
		const formData = new FormData(form);
		const payload: Record<string, unknown> = {};
		formData.forEach((value, key) => {
			payload[key] = value;
		});

		try {
			if (kind === 'update-profile') {
				const res = await apiFetch('/api/user/profile', { method: 'PATCH', body: JSON.stringify(payload) });
				if (!res.ok) return handleApiError(sectionEl, res);
				setStatus(sectionEl, 'Profile preferences saved.');
			} else if (kind === 'create-return') {
				const res = await apiFetch('/api/ecommerce/v1/account/returns', { method: 'POST', body: JSON.stringify(payload) });
				if (!res.ok) return handleApiError(sectionEl, res);
				form.reset();
				setStatus(sectionEl, 'Return request submitted.');
			} else if (kind === 'create-address') {
				payload.isDefaultShipping = formData.has('isDefaultShipping');
				payload.isDefaultBilling = formData.has('isDefaultBilling');
				const res = await apiFetch('/api/ecommerce/v1/account/addresses', { method: 'POST', body: JSON.stringify(payload) });
				if (!res.ok) return handleApiError(sectionEl, res);
				form.reset();
				setStatus(sectionEl, 'Address saved.');
			} else if (kind === 'totp-confirm') {
				const csrfToken = form.getAttribute('data-csrf-token') ?? '';
				const res = await mfaFetch('/api/auth/mfa/totp/enroll/confirm', 'POST', csrfToken, { code: payload.code });
				if (!res.ok) return handleApiError(sectionEl, res);
				sectionEl.querySelector('[data-totp-enroll-box]')?.setAttribute('hidden', '');
				setStatus(sectionEl, 'Authenticator app MFA enrolled.');
			} else if (kind === 'save-loyalty-birthday') {
				const submitBtn = form.querySelector('button[type="submit"]') as HTMLButtonElement | null;
				const run = async (): Promise<void> => {
					const month = Number(payload.birthMonth);
					const day = Number(payload.birthDay);
					const res = await apiFetch('/api/ecommerce/v1/loyalty/birthday', {
						method: 'PUT',
						body: JSON.stringify({ birthMonth: month, birthDay: day }),
					});
					if (!res.ok) return handleApiError(sectionEl, res);
					const saved = (await res.json()) as { birthdayLockedUntil?: string | null };
					form.querySelectorAll('input, select, button').forEach((el) => {
						(el as HTMLInputElement | HTMLSelectElement | HTMLButtonElement).disabled = true;
					});
					const lockDate = typeof saved.birthdayLockedUntil === 'string' ? saved.birthdayLockedUntil.slice(0, 10) : '';
					setStatus(
						sectionEl,
						lockDate
							? `Birthday saved for annual bonus points. Can be updated again after ${lockDate}.`
							: 'Birthday saved for annual bonus points.',
					);
				};
				if (submitBtn) {
					await withBusy(submitBtn, run);
				} else {
					await run();
				}
			}
		} catch (err) {
			setStatus(sectionEl, err instanceof Error ? err.message : 'Submission failed.', true);
		}
	});
}

export function extractCardUpdateReturnParams(
	search: string,
): { subscriptionId: string; sessionId: string; sessionResult?: string } | null {
	if (!search) {
		return null;
	}
	const params = new URLSearchParams(search);
	const subscriptionId = (params.get('card_update_sub') ?? '').trim();
	const sessionId = (
		params.get('session_id') ??
		params.get('sessionId') ??
		params.get('approval_token_id') ??
		''
	).trim();
	const sessionResult = (params.get('sessionResult') ?? '').trim();
	if (!/^\d+$/.test(subscriptionId) || !sessionId) {
		return null;
	}

	return sessionResult
		? { subscriptionId, sessionId, sessionResult }
		: { subscriptionId, sessionId };
}

function activateSectionTab(sectionEl: Element): void {
	const panelId = sectionEl.getAttribute('id');
	if (!panelId) {
		return;
	}
	const tab = sectionEl.closest('[data-iikiti-portal="hub"]')?.querySelector(`[role="tab"][aria-controls="${panelId}"]`) as HTMLButtonElement | null;
	if (tab && tab.getAttribute('aria-selected') !== 'true') {
		tab.click();
	}
}

async function handleCardUpdateReturn(root: ParentNode): Promise<void> {
	if (typeof window === 'undefined' || !window.location) {
		return;
	}
	const parsed = extractCardUpdateReturnParams(window.location.search);
	if (!parsed) {
		return;
	}

	// Strip session params immediately from URL bar even if the subscriptions section is not mounted.
	const cleanUrl = new URL(window.location.href);
	cleanUrl.searchParams.delete('card_update_sub');
	cleanUrl.searchParams.delete('session_id');
	cleanUrl.searchParams.delete('sessionId');
	cleanUrl.searchParams.delete('approval_token_id');
	cleanUrl.searchParams.delete('sessionResult');
	window.history.replaceState({}, '', cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);

	const sectionEl = root.querySelector('[data-iikiti-portal-section="subscriptions"]');
	if (!sectionEl) {
		return;
	}
	activateSectionTab(sectionEl);

	const body: { sessionId: string; sessionResult?: string } = { sessionId: parsed.sessionId };
	if (parsed.sessionResult) {
		body.sessionResult = parsed.sessionResult;
	}

	try {
		const res = await apiFetch(
			`/api/ecommerce/v1/account/subscriptions/${encodeURIComponent(parsed.subscriptionId)}/payment-method/complete`,
			{
				method: 'POST',
				body: JSON.stringify(body),
			},
		);
		if (!res.ok) {
			await handleApiError(sectionEl, res);
			return;
		}
		const updated = (await res.json()) as { state?: string; retryAction?: string; alreadyProcessed?: boolean };
		const row = sectionEl.querySelector(`li[data-subscription-id="${parsed.subscriptionId}"]`);
		const badge = row?.querySelector('[data-sub-state]');
		if (badge && updated.state) badge.textContent = updated.state.replace(/_/g, ' ');
		if (updated.retryAction === 'recovered') {
			row?.querySelector('[data-sub-dunning-banner]')?.remove();
			row?.querySelector('[data-portal-action="sub-retry-payment"]')?.remove();
			setStatus(sectionEl, `Subscription #${parsed.subscriptionId} payment method updated and access restored.`);
		} else if (updated.alreadyProcessed) {
			setStatus(sectionEl, `Subscription #${parsed.subscriptionId} payment method update was already processed.`);
		} else {
			setStatus(sectionEl, `Subscription #${parsed.subscriptionId} payment method updated.`);
		}
	} catch (err) {
		setStatus(sectionEl, err instanceof Error ? err.message : 'Unable to confirm payment method update.', true);
	}
}

export function initCustomerPortal(root: ParentNode = document): void {
	root.querySelectorAll('[data-iikiti-portal="hub"]').forEach(wireHub);
	root.querySelectorAll('[data-iikiti-portal-section]').forEach(wireSection);
	void handleCardUpdateReturn(root);
}

if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => initCustomerPortal(document));
	} else {
		initCustomerPortal(document);
	}
	document.addEventListener('iikiti:init', (e: Event) => {
		const detail = (e as CustomEvent<{ root?: ParentNode }>).detail;
		initCustomerPortal(detail?.root ?? document);
	});
}
