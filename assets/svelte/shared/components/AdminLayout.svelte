<script lang="ts">
	import { onMount, type Snippet } from 'svelte';
	import Icon from './Icon.svelte';
	import NotificationBell from './NotificationBell.svelte';
	import TourPopover from './TourPopover.svelte';
	import type { MenuItem } from '$types';

	interface Props {
		menu: MenuItem[];
		api: any;
		debug?: boolean;
		currentPath?: string;
		screenTitle?: string;
		currentUser?: string;
		logoutCsrfToken?: string;
		impersonation?: any;
		impersonationExitCsrfToken?: string;
		onNavigate?: (path: string) => void;
		children?: Snippet;
	}

	let { menu, api, debug = false, currentPath = '/', screenTitle = '', currentUser = '', logoutCsrfToken = '', impersonation = null, impersonationExitCsrfToken = '', onNavigate, children }: Props = $props();

	let exitingImpersonation = $state(false);
	let exitImpersonationError = $state<string | null>(null);
	let remainingLabel = $state('');
	let isExpired = $state(false);

	function resolveAdminWebUrl(subpath: string): string {
		const base = String(api?.baseUrl ?? '/api').replace(/\/api\/?$/, '');
		return `${base}${subpath.startsWith('/') ? subpath : `/${subpath}`}`;
	}

	$effect(() => {
		if (!impersonation?.active || !impersonation?.expiresAt) {
			remainingLabel = '';
			isExpired = false;
			return;
		}
		let timer: ReturnType<typeof setInterval> | null = null;
		const updateCountdown = () => {
			const diffMs = new Date(impersonation.expiresAt).getTime() - Date.now();
			if (diffMs <= 0) {
				isExpired = true;
				remainingLabel = 'Expired';
				if (timer !== null) {
					clearInterval(timer);
					timer = null;
				}
				return;
			}
			isExpired = false;
			const totalSec = Math.floor(diffMs / 1000);
			const mins = Math.floor(totalSec / 60);
			const secs = totalSec % 60;
			remainingLabel = `${mins}m ${String(secs).padStart(2, '0')}s`;
		};
		updateCountdown();
		if (!isExpired) {
			timer = setInterval(updateCountdown, 1000);
		}
		return () => {
			if (timer !== null) {
				clearInterval(timer);
			}
		};
	});

	async function handleExitImpersonation() {
		if (exitingImpersonation) return;
		exitingImpersonation = true;
		exitImpersonationError = null;
		try {
			await api.exitImpersonation().catch(() => {});
			const res = await fetch(resolveAdminWebUrl('/admin/impersonation/exit'), {
				method: 'POST',
				credentials: 'include',
				headers: {
					Accept: 'application/json',
					'X-CSRF-TOKEN': impersonationExitCsrfToken,
				},
			});
			if (!res.ok) {
				const body = await res.json().catch(() => ({}));
				exitImpersonationError = body?.error ?? 'Failed to exit View As session.';
				return;
			}
			if (typeof window !== 'undefined') {
				const targetPath = '/admin';
				const targetHash = '#/security/permissions-debug';
				if (window.location.pathname === targetPath || window.location.pathname === `${targetPath}/`) {
					window.location.hash = targetHash;
					window.location.reload();
				} else {
					window.location.assign(`${targetPath}${targetHash}`);
				}
			}
		} catch (e: any) {
			exitImpersonationError = e?.message ?? 'Failed to exit View As session.';
		} finally {
			exitingImpersonation = false;
		}
	}

	let dark = $state(false);
	let userMenuOpen = $state(false);
	let sidebarEl: HTMLElement;

	onMount(() => {
		const { iikiti } = window as any;
		dark = document.documentElement.classList.contains('dark') || (iikiti?.theme ? iikiti.theme.get() : false);
		if (iikiti?.components) {
			iikiti.components.create('sidebar', sidebarEl, {
				sticky: ['scroll', 'button'],
				toggleSelector: '#sidebar-toggle',
			});
		}
	});

	function toggleTheme() {
		const iikiti = (window as any).iikiti;
		if (iikiti?.theme) {
			iikiti.theme.toggle();
			dark = !dark;
		} else {
			// Fallback if the front-end theme helper is unavailable.
			const d = document.documentElement;
			if (d.classList.contains('dark')) {
				d.classList.remove('dark');
				dark = false;
			} else {
				d.classList.add('dark');
				dark = true;
			}
		}
	}

	function toggleUserMenu() { userMenuOpen = !userMenuOpen; }

	function normalizePath(path: string): string {
		const idx = path.indexOf('?');
		return idx === -1 ? path : path.slice(0, idx);
	}

	function findMenuItem(items: MenuItem[], path: string): MenuItem | null {
		const cleanPath = normalizePath(path);
		for (const item of items) {
			if (item.path === cleanPath) return item;
			if (item.children) {
				const found = findMenuItem(item.children, cleanPath);
				if (found) return found;
			}
		}
		return null;
	}

	function isActive(item: MenuItem): boolean {
		if (item.path === normalizePath(currentPath)) return true;
		return item.children?.some((child) => isActive(child)) ?? false;
	}

	function handleNavigate(path: string) {
		onNavigate?.(path);
	}

	function tourSlugForPath(path: string): string {
		return path
			.replace(/^\/+/, '')
			.replace(/[^a-zA-Z0-9]+/g, '-')
			.replace(/^-+|-+$/g, '')
			.toLowerCase();
	}
</script>

<div class="flex h-screen bg-bg">
	<aside
		bind:this={sidebarEl}
		id="admin-sidebar"
		data-component="sidebar"
		data-sticky="scroll,button"
		data-sticky-toggle="#sidebar-toggle"
		class="admin-sidebar"
	>
		<div class="admin-sidebar-header">
			<span class="label">iikiti Admin</span>
		</div>
		<nav class="flex-1 overflow-y-auto py-2">
			{#each menu as item (item.path)}
				<div class="mb-1">
					<button
						class="admin-nav-item"
						class:active={isActive(item)}
						data-tour="admin.nav.{tourSlugForPath(item.path)}"
						onclick={() => handleNavigate(item.path)}
					>
						{#if item.icon}<span class="icon"><Icon name={item.icon} /></span>{/if}
						<span data-iikiti-sidebar-label>{item.label}</span>
						{#if item.badge}
							<span class="admin-badge admin-badge-system">{item.badge}</span>
						{/if}
					</button>
					{#if item.children}
						<div class="admin-submenu">
							{#each item.children as child (child.path)}
								<button
									class="admin-nav-item"
									class:active={isActive(child)}
									data-tour={child.path !== item.path ? `admin.nav.${tourSlugForPath(child.path)}` : undefined}
									onclick={() => handleNavigate(child.path)}
								>
									<span data-iikiti-sidebar-label>{child.label}</span>
								</button>
							{/each}
						</div>
					{/if}
				</div>
			{/each}
		</nav>
	</aside>

	<div class="admin-content">
		{#if impersonation?.active}
			<div
				class="flex flex-wrap items-center justify-between gap-2 bg-amber-700 text-white px-4 py-2 text-sm font-medium shadow"
				role="region"
				aria-label="View As impersonation status"
			>
				<span>
					Viewing as <strong>{impersonation.targetUsername}</strong> (Read-Only View As)
					{#if remainingLabel}
						<span class="opacity-90" aria-live={isExpired ? 'polite' : 'off'}>
							&middot; {isExpired ? 'Expired' : `${remainingLabel} remaining`}
						</span>
					{/if}
					{#if exitImpersonationError}
						<span class="ml-2 underline text-amber-100" role="alert">{exitImpersonationError}</span>
					{/if}
				</span>
				<button
					type="button"
					class="rounded border border-white/60 bg-amber-900 hover:bg-amber-950 px-3 py-1 text-xs font-semibold text-white cursor-pointer disabled:opacity-60"
					disabled={exitingImpersonation}
					onclick={handleExitImpersonation}
				>
					{exitingImpersonation ? 'Exiting…' : 'Exit View As'}
				</button>
			</div>
		{/if}
		<header class="admin-header">
			<div class="flex items-center gap-3">
				<button
					id="sidebar-toggle"
					type="button"
					class="admin-btn admin-btn-ghost admin-btn-icon md:hidden"
					aria-label="Toggle sidebar"
					aria-expanded="false"
				>
					<Icon name="menu" size={18} />
				</button>
				<h1 class="text-lg font-semibold text-text">
					{findMenuItem(menu, currentPath)?.label ?? (screenTitle || 'Dashboard')}
				</h1>
			</div>
			<div class="flex items-center gap-2">
				{#if debug}
					<span class="admin-badge admin-badge-system">DEBUG MODE</span>
				{/if}
				<NotificationBell {api} {onNavigate} />
				<button
					type="button"
					class="admin-btn admin-btn-ghost admin-btn-icon"
					aria-label={dark ? 'Switch to light theme' : 'Switch to dark theme'}
					onclick={toggleTheme}
				>
					<Icon name={dark ? 'moon' : 'sun'} size={18} />
				</button>
				<div class="relative">
					<button
						type="button"
						class="admin-btn admin-btn-ghost admin-btn-icon"
						aria-haspopup="menu"
						aria-expanded={String(userMenuOpen)}
						onclick={toggleUserMenu}
					>
						<span class="icon"><Icon name="users" size={16} /></span>
						<span class="hidden sm:inline">{currentUser || 'Admin'}</span>
						<span class="icon"><Icon name="chevron-down" size={14} /></span>
					</button>
					{#if userMenuOpen}
						<div
							class="absolute right-0 mt-2 w-44 rounded-lg border bg-surface text-text shadow-lg"
							role="menu"
						>
							<form method="POST" action={`${api.baseUrl}/auth/logout`}>
								<input type="hidden" name="_csrf_token" value={logoutCsrfToken} />
								<button
									type="submit"
									class="block w-full text-left px-3 py-2 text-sm hover:bg-surface-hover"
									role="menuitem"
								>
									Logout
								</button>
							</form>
						</div>
					{/if}
				</div>
			</div>
		</header>
		<main class="flex-1 overflow-y-auto p-4">
			{@render children?.()}
		</main>
	</div>
	<TourPopover />
</div>
