<script lang="ts">
	import { onMount } from 'svelte';
	import Icon from './Icon.svelte';

	interface Props {
		api: any;
		onNavigate?: (path: string) => void;
	}

	let { api, onNavigate }: Props = $props();

	let open = $state(false);
	let loading = $state(false);
	let unreadCount = $state(0);
	let lastEtag = $state<string | null>(null);
	let items = $state<Array<{
		id: number;
		title: string;
		body: string;
		category: string;
		severity: string;
		actionUrl: string | null;
		read: boolean;
		createdAt: string;
	}>>([]);
	let containerEl: HTMLElement;
	let triggerEl: HTMLButtonElement;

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

	async function pollUnreadCount(): Promise<void> {
		if (document.visibilityState !== 'visible') {
			return;
		}
		try {
			const headers: Record<string, string> = {};
			if (lastEtag) {
				headers['If-None-Match'] = lastEtag;
			}
			const res = await api.requestWithResponse('/admin/notifications/unread-count', { headers });
			if (res.status === 304 || !res.ok) {
				return;
			}
			const etag = res.headers.get('ETag');
			if (etag) {
				lastEtag = etag;
			}
			unreadCount = Number(res.data?.unreadCount ?? 0);
		} catch {
			// Swallow transient polling errors to avoid noisy header failures.
		}
	}

	async function loadRecent(): Promise<void> {
		loading = true;
		try {
			const data = await api.request('/admin/notifications?limit=8&status=all');
			items = Array.isArray(data?.items) ? data.items : [];
			unreadCount = Number(data?.unreadCount ?? unreadCount);
		} catch {
			items = [];
		} finally {
			loading = false;
		}
	}

	async function togglePopover(): Promise<void> {
		open = !open;
		if (open) {
			await loadRecent();
		}
	}

	function closePopover(restoreFocus = false): void {
		if (!open) {
			return;
		}
		open = false;
		if (restoreFocus && triggerEl) {
			triggerEl.focus();
		}
	}

	async function markRead(id: number): Promise<void> {
		try {
			await api.request(`/admin/notifications/${id}/read`, { method: 'POST' });
			items = items.map((item) => (item.id === id ? { ...item, read: true } : item));
			unreadCount = Math.max(0, unreadCount - 1);
			lastEtag = null;
		} catch {
		}
	}

	async function markAllRead(): Promise<void> {
		try {
			await api.request('/admin/notifications/mark-all-read', { method: 'POST' });
			items = items.map((item) => ({ ...item, read: true }));
			unreadCount = 0;
			lastEtag = null;
		} catch {
		}
	}

	async function handleItemClick(item: (typeof items)[number]): Promise<void> {
		if (!item.read) {
			await markRead(item.id);
		}
		open = false;
		if (isSafeActionUrl(item.actionUrl)) {
			if (item.actionUrl.startsWith('/admin/#/') && onNavigate) {
				onNavigate(item.actionUrl.slice('/admin/#'.length));
				return;
			}
			window.location.assign(item.actionUrl);
		}
	}

	function navigate(path: string): void {
		open = false;
		if (onNavigate) {
			onNavigate(path);
		} else {
			window.location.hash = `#${path}`;
		}
	}

	onMount(() => {
		void pollUnreadCount();
		const interval = window.setInterval(() => {
			void pollUnreadCount();
		}, 30000);

		const onVisibility = () => {
			if (document.visibilityState === 'visible') {
				void pollUnreadCount();
			}
		};
		const onFocus = () => {
			void pollUnreadCount();
		};
		const onUpdated = () => {
			lastEtag = null;
			void pollUnreadCount();
		};
		const onOutside = (e: MouseEvent) => {
			if (open && containerEl && !containerEl.contains(e.target as Node)) {
				closePopover(false);
			}
		};
		const onKeydown = (e: KeyboardEvent) => {
			if (e.key === 'Escape' && open) {
				e.preventDefault();
				closePopover(true);
			}
		};

		document.addEventListener('visibilitychange', onVisibility);
		window.addEventListener('focus', onFocus);
		window.addEventListener('iikiti:notifications:updated', onUpdated);
		document.addEventListener('click', onOutside);
		document.addEventListener('keydown', onKeydown);

		return () => {
			window.clearInterval(interval);
			document.removeEventListener('visibilitychange', onVisibility);
			window.removeEventListener('focus', onFocus);
			window.removeEventListener('iikiti:notifications:updated', onUpdated);
			document.removeEventListener('click', onOutside);
			document.removeEventListener('keydown', onKeydown);
		};
	});
</script>

<div class="relative" bind:this={containerEl}>
	<button
		bind:this={triggerEl}
		type="button"
		class="admin-btn admin-btn-ghost admin-btn-icon relative"
		aria-label={unreadCount > 0 ? `Notifications (${unreadCount} unread)` : 'Notifications'}
		aria-haspopup="dialog"
		aria-expanded={String(open)}
		onclick={togglePopover}
	>
		<Icon name="bell" size={18} />
		{#if unreadCount > 0}
			<span
				class="absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-danger px-1 text-[10px] font-semibold text-white"
				aria-hidden="true"
			>
				{unreadCount > 99 ? '99+' : unreadCount}
			</span>
		{/if}
	</button>

	{#if open}
		<div
			class="absolute right-0 z-50 mt-2 w-80 sm:w-96 rounded-lg border bg-surface text-text shadow-lg"
			role="dialog"
			aria-label="Notifications"
		>
			<div class="flex items-center justify-between border-b px-3 py-2">
				<span class="text-sm font-semibold">Notifications</span>
				<div class="flex items-center gap-2">
					{#if unreadCount > 0}
						<button type="button" class="text-xs text-primary hover:underline" onclick={markAllRead}>
							Mark all read
						</button>
					{/if}
					<button type="button" class="text-xs text-muted hover:underline" onclick={() => navigate('/notifications/preferences')}>
						Preferences
					</button>
				</div>
			</div>

			<div class="max-h-80 overflow-y-auto">
				{#if loading}
					<p class="p-4 text-center text-sm text-muted">Loading...</p>
				{:else if items.length === 0}
					<p class="p-4 text-center text-sm text-muted">You're all caught up.</p>
				{:else}
					{#each items as item (item.id)}
						<button
							type="button"
							class="block w-full border-b px-3 py-2.5 text-left hover:bg-surface-hover {item.read ? 'opacity-75' : ''}"
							onclick={() => handleItemClick(item)}
						>
							<div class="flex items-start justify-between gap-2">
								<span class="text-sm font-medium">{item.title}</span>
								{#if !item.read}
									<span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-primary" aria-label="Unread"></span>
								{/if}
							</div>
							<p class="mt-0.5 line-clamp-2 text-xs text-muted">{item.body}</p>
						</button>
					{/each}
				{/if}
			</div>

			<div class="border-t px-3 py-2 text-center">
				<button type="button" class="text-xs font-medium text-primary hover:underline" onclick={() => navigate('/notifications')}>
					View all notifications
				</button>
			</div>
		</div>
	{/if}
</div>
