import { writable, get } from 'svelte/store';

export const threads = writable([]);
export const counts = writable({ openThreads: 0, resolvedThreads: 0, byBlock: {} });
export const statusFilter = writable('open');
export const scopeFilter = writable('all'); // 'all' | 'block'
export const activeBlockAnchor = writable(null); // { id: string, label: string } | null
export const highlightedThreadId = writable(null);
export const composerRequested = writable(false);
export const loading = writable(false);
export const error = writable('');

const POLL_INTERVAL_MS = 15000;
let pollTimer = null;
let panelVisible = false;

function getDocContext() {
	return window?.iikiti?.editor?.document?.getContext?.() ?? null;
}

function buildUrl(path) {
	const ctx = getDocContext();
	const base = ctx?.apiBase ?? '/api';
	return `${base}/editor/editorial-comments${path}`;
}

function buildHeaders() {
	const ctx = getDocContext();
	return {
		'Content-Type': 'application/json',
		...(ctx?.authHeaders ?? {}),
	};
}

function notifyBadges() {
	window?.iikiti?.editor?.blockBadges?.refresh?.();
}

function broadcastChange(action, extra = {}) {
	window?.iikiti?.editor?.collab?.broadcastSignal?.('editorial_comments', { action, ...extra });
}

export async function refreshThreads() {
	const ctx = getDocContext();
	if (!ctx?.contextId) return;

	loading.set(true);
	error.set('');
	try {
		const params = new URLSearchParams();
		const status = get(statusFilter);
		if (status && status !== 'all') params.set('status', status);
		if (ctx.contentLocale) params.set('locale', ctx.contentLocale);
		const url = buildUrl(`/${encodeURIComponent(ctx.contextType)}/${ctx.contextId}?${params.toString()}`);
		const res = await fetch(url, { credentials: 'include', headers: buildHeaders() });
		if (!res.ok) {
			const payload = await res.json().catch(() => ({}));
			error.set(payload.error || `Failed to load editorial comments (${res.status}).`);
			return;
		}
		const payload = await res.json();
		threads.set(Array.isArray(payload.threads) ? payload.threads : []);
		counts.set(payload.counts ?? { openThreads: 0, resolvedThreads: 0, byBlock: {} });
		notifyBadges();
	} catch {
		error.set('Network error while loading editorial comments.');
	} finally {
		loading.set(false);
	}
}

/**
 * Fetches open threads directly, independent of the panel's current statusFilter
 * (used by the pre-publish hook so switching to "Resolved" cannot bypass gating).
 */
export async function fetchOpenThreads() {
	const ctx = getDocContext();
	if (!ctx?.contextId) return [];
	try {
		const params = new URLSearchParams({ status: 'open' });
		if (ctx.contentLocale) params.set('locale', ctx.contentLocale);
		const url = buildUrl(`/${encodeURIComponent(ctx.contextType)}/${ctx.contextId}?${params.toString()}`);
		const res = await fetch(url, { credentials: 'include', headers: buildHeaders() });
		if (!res.ok) return [];
		const payload = await res.json();
		if (payload.counts) {
			counts.set(payload.counts);
			notifyBadges();
		}
		return Array.isArray(payload.threads) ? payload.threads.filter((t) => t.status === 'open') : [];
	} catch {
		return [];
	}
}

export async function createThread({ body, blockId = null, blockLabelSnapshot = null }) {
	const ctx = getDocContext();
	if (!ctx?.contextId) return null;
	error.set('');
	try {
		const res = await fetch(buildUrl(`/${encodeURIComponent(ctx.contextType)}/${ctx.contextId}/threads`), {
			method: 'POST',
			credentials: 'include',
			headers: buildHeaders(),
			body: JSON.stringify({
				body,
				blockId,
				blockLabelSnapshot,
				contentLocale: ctx.contentLocale ?? null,
			}),
		});
		const payload = await res.json().catch(() => ({}));
		if (!res.ok) {
			error.set(payload.error || `Failed to create comment thread (${res.status}).`);
			return null;
		}
		await refreshThreads();
		broadcastChange('created', { threadId: payload.thread?.id });
		return payload.thread ?? null;
	} catch {
		error.set('Network error while creating comment thread.');
		return null;
	}
}

export async function addReply(threadId, body) {
	error.set('');
	try {
		const res = await fetch(buildUrl(`/threads/${threadId}/replies`), {
			method: 'POST',
			credentials: 'include',
			headers: buildHeaders(),
			body: JSON.stringify({ body }),
		});
		const payload = await res.json().catch(() => ({}));
		if (!res.ok) {
			error.set(payload.error || `Failed to add reply (${res.status}).`);
			return null;
		}
		await refreshThreads();
		broadcastChange('replied', { threadId });
		return payload.comment ?? null;
	} catch {
		error.set('Network error while adding reply.');
		return null;
	}
}

export async function editComment(commentId, body) {
	error.set('');
	try {
		const res = await fetch(buildUrl(`/comments/${commentId}`), {
			method: 'PATCH',
			credentials: 'include',
			headers: buildHeaders(),
			body: JSON.stringify({ body }),
		});
		const payload = await res.json().catch(() => ({}));
		if (!res.ok) {
			error.set(payload.error || `Failed to update comment (${res.status}).`);
			return null;
		}
		await refreshThreads();
		broadcastChange('edited', { commentId });
		return payload.comment ?? null;
	} catch {
		error.set('Network error while updating comment.');
		return null;
	}
}

export async function deleteComment(commentId) {
	error.set('');
	try {
		const res = await fetch(buildUrl(`/comments/${commentId}`), {
			method: 'DELETE',
			credentials: 'include',
			headers: buildHeaders(),
		});
		if (!res.ok) {
			const payload = await res.json().catch(() => ({}));
			error.set(payload.error || `Failed to delete comment (${res.status}).`);
			return false;
		}
		await refreshThreads();
		broadcastChange('deleted', { commentId });
		return true;
	} catch {
		error.set('Network error while deleting comment.');
		return false;
	}
}

export async function resolveThread(threadId) {
	error.set('');
	try {
		const res = await fetch(buildUrl(`/threads/${threadId}/resolve`), {
			method: 'POST',
			credentials: 'include',
			headers: buildHeaders(),
			body: '{}',
		});
		if (!res.ok) {
			const payload = await res.json().catch(() => ({}));
			error.set(payload.error || `Failed to resolve thread (${res.status}).`);
			return false;
		}
		await refreshThreads();
		broadcastChange('resolved', { threadId });
		return true;
	} catch {
		error.set('Network error while resolving thread.');
		return false;
	}
}

export async function reopenThread(threadId) {
	error.set('');
	try {
		const res = await fetch(buildUrl(`/threads/${threadId}/reopen`), {
			method: 'POST',
			credentials: 'include',
			headers: buildHeaders(),
			body: '{}',
		});
		if (!res.ok) {
			const payload = await res.json().catch(() => ({}));
			error.set(payload.error || `Failed to reopen thread (${res.status}).`);
			return false;
		}
		await refreshThreads();
		broadcastChange('reopened', { threadId });
		return true;
	} catch {
		error.set('Network error while reopening thread.');
		return false;
	}
}

export async function searchMentionableUsers(query) {
	const params = new URLSearchParams();
	if (query) params.set('q', query);
	try {
		const res = await fetch(buildUrl(`/mentionable-users?${params.toString()}`), {
			credentials: 'include',
			headers: buildHeaders(),
		});
		if (!res.ok) return [];
		const payload = await res.json();
		return Array.isArray(payload.users) ? payload.users : [];
	} catch {
		return [];
	}
}

export function setPanelVisible(visible) {
	panelVisible = Boolean(visible);
	if (panelVisible) {
		void refreshThreads();
		if (pollTimer === null) {
			pollTimer = setInterval(() => {
				if (typeof document !== 'undefined' && document.hidden) return;
				const collabStatusStore = window?.iikiti?.editor?.collab?.status;
				const currentStatus = collabStatusStore ? get(collabStatusStore) : 'disconnected';
				if (currentStatus !== 'connected') {
					void refreshThreads();
				}
			}, POLL_INTERVAL_MS);
		}
	} else if (pollTimer !== null) {
		clearInterval(pollTimer);
		pollTimer = null;
	}
}

export function jumpToBlock(blockId) {
	if (!blockId || typeof window === 'undefined') return;
	window.iikiti?.editor?.document?.select?.(blockId);
	const el = document.querySelector(`[data-block-id="${CSS.escape(blockId)}"]`);
	if (el && typeof el.scrollIntoView === 'function') {
		el.scrollIntoView({ behavior: 'smooth', block: 'center' });
	}
}

export function splitMentions(text) {
	if (!text || typeof text !== 'string') return [];
	const parts = [];
	const re = /(?<![a-zA-Z0-9._-])(@[a-zA-Z0-9._-]{2,64})/g;
	let lastIndex = 0;
	let match;
	while ((match = re.exec(text)) !== null) {
		if (match.index > lastIndex) {
			parts.push({ type: 'text', value: text.slice(lastIndex, match.index) });
		}
		parts.push({ type: 'mention', value: match[1] });
		lastIndex = re.lastIndex;
	}
	if (lastIndex < text.length) {
		parts.push({ type: 'text', value: text.slice(lastIndex) });
	}
	return parts;
}
