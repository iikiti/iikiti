<script lang="ts">
	import { onMount } from 'svelte';
	import Icon from '../../shared/components/Icon.svelte';

	interface Props {
		api: any;
		onNavigate?: (path: string) => void;
	}

	let { api, onNavigate }: Props = $props();

	let status = $state<'all' | 'unread' | 'archived'>('all');
	let loading = $state(true);
	let busy = $state(false);
	let busyId = $state<number | null>(null);
	let error = $state('');
	let unreadCount = $state(0);
	let items = $state<Array<{
		id: number;
		siteId: number;
		category: string;
		severity: string;
		title: string;
		body: string;
		actionUrl: string | null;
		read: boolean;
		archived: boolean;
		createdAt: string;
	}>>([]);

	function isSafeActionUrl(url: string | null | undefined): url is string {
		if (!url || typeof url !== 'string') {
			return false;
		}
		const trimmed = url.trim();
		if (/^\/(?!\/)/.test(trimmed)) {
			return !/[\x00-\x1F\x7F\\]/.test(trimmed);
		}
		try {
			const parsed = new URL(trimmed, window.location.origin);
			return parsed.origin === window.location.origin && (parsed.protocol === 'https:' || parsed.protocol === 'http:');
		} catch {
			return false;
		}
	}

	function notifyBell(): void {
		window.dispatchEvent(new CustomEvent('iikiti:notifications:updated'));
	}

	async function load(): Promise<void> {
		loading = true;
		error = '';
		try {
			const params = new URLSearchParams({ status, limit: '50' });
			const data = await api.request(`/admin/notifications?${params.toString()}`);
			items = Array.isArray(data?.items) ? data.items : [];
			unreadCount = Number(data?.unreadCount ?? 0);
		} catch (e: any) {
			error = e?.message ?? 'Failed to load notifications.';
		} finally {
			loading = false;
		}
	}

	async function toggleRead(item: (typeof items)[number]): Promise<void> {
		if (busyId !== null) {
			return;
		}
		busyId = item.id;
		error = '';
		try {
			const action = item.read ? 'unread' : 'read';
			await api.request(`/admin/notifications/${item.id}/${action}`, { method: 'POST' });
			notifyBell();
			await load();
		} catch (e: any) {
			error = e?.message ?? 'Failed to update notification.';
		} finally {
			busyId = null;
		}
	}

	async function archiveItem(id: number): Promise<void> {
		if (busyId !== null) {
			return;
		}
		busyId = id;
		error = '';
		try {
			await api.request(`/admin/notifications/${id}/archive`, { method: 'POST' });
			notifyBell();
			await load();
		} catch (e: any) {
			error = e?.message ?? 'Failed to archive notification.';
		} finally {
			busyId = null;
		}
	}

	async function markAllRead(): Promise<void> {
		if (busy) {
			return;
		}
		busy = true;
		error = '';
		try {
			await api.request('/admin/notifications/mark-all-read', { method: 'POST' });
			notifyBell();
			await load();
		} catch (e: any) {
			error = e?.message ?? 'Failed to mark notifications as read.';
		} finally {
			busy = false;
		}
	}

	function goPrefs(): void {
		if (onNavigate) {
			onNavigate('/notifications/preferences');
		} else {
			window.location.hash = '#/notifications/preferences';
		}
	}

	onMount(() => {
		void load();
	});
</script>

<div class="space-y-4">
	<div class="flex flex-wrap items-center justify-between gap-3">
		<div>
			<h2 class="text-xl font-semibold text-text">Notifications</h2>
			<p class="text-sm text-muted">
				{unreadCount} unread notification{unreadCount === 1 ? '' : 's'}
			</p>
		</div>
		<div class="flex items-center gap-2">
			<button type="button" class="admin-btn admin-btn-secondary" onclick={goPrefs}>
				<Icon name="settings" size={16} />
				<span>Preferences</span>
			</button>
			{#if unreadCount > 0}
				<button type="button" class="admin-btn admin-btn-primary" disabled={busy} onclick={markAllRead}>
					{busy ? 'Marking...' : 'Mark all read'}
				</button>
			{/if}
		</div>
	</div>

	<div class="flex flex-wrap items-center gap-2" role="tablist" aria-label="Notification filter">
		{#each ['all', 'unread', 'archived'] as tab}
			<button
				type="button"
				role="tab"
				aria-selected={status === tab}
				class="admin-btn {status === tab ? 'admin-btn-primary' : 'admin-btn-ghost'}"
				onclick={() => { status = tab as typeof status; void load(); }}
			>
				{tab.charAt(0).toUpperCase() + tab.slice(1)}
			</button>
		{/each}
	</div>

	{#if error}
		<div class="rounded-lg border border-danger/30 bg-danger/10 p-3 text-sm text-danger" role="alert">{error}</div>
	{/if}

	<div class="rounded-lg border bg-surface">
		{#if loading}
			<p class="p-6 text-center text-sm text-muted">Loading notifications...</p>
		{:else if items.length === 0}
			<p class="p-6 text-center text-sm text-muted">No notifications in this view.</p>
		{:else}
			{#each items as item (item.id)}
				<div class="flex flex-wrap items-start justify-between gap-3 border-b p-4 last:border-b-0 {item.read ? 'opacity-75' : ''}">
					<div class="min-w-0 flex-1">
						<div class="flex items-center gap-2">
							{#if !item.read}
								<span class="h-2 w-2 rounded-full bg-primary" aria-label="Unread"></span>
							{/if}
							<span class="font-medium text-text">{item.title}</span>
							<span class="admin-badge text-xs">{item.category}</span>
						</div>
						<p class="mt-1 text-sm text-muted">{item.body}</p>
						<div class="mt-1.5 flex items-center gap-3 text-xs text-muted">
							<span>{new Date(item.createdAt).toLocaleString()}</span>
							{#if isSafeActionUrl(item.actionUrl)}
								<a href={item.actionUrl} class="text-primary hover:underline">Open</a>
							{/if}
						</div>
					</div>
					<div class="flex items-center gap-2">
						<button type="button" class="admin-btn admin-btn-ghost text-xs" disabled={busyId === item.id} onclick={() => toggleRead(item)}>
							{item.read ? 'Mark unread' : 'Mark read'}
						</button>
						{#if !item.archived}
							<button type="button" class="admin-btn admin-btn-ghost text-xs" disabled={busyId === item.id} onclick={() => archiveItem(item.id)}>
								Archive
							</button>
						{/if}
					</div>
				</div>
			{/each}
		{/if}
	</div>
</div>
