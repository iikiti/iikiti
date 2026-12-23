<script lang="ts">
	import { onMount } from 'svelte';
	import PageHeader from '$components/PageHeader.svelte';
	import PermissionMatrixTab from '../components/permissions/PermissionMatrixTab.svelte';
	import ExplainAccessTab from '../components/permissions/ExplainAccessTab.svelte';
	import ViewAsUserTab from '../components/permissions/ViewAsUserTab.svelte';

	interface Props {
		api: any;
		debug?: boolean;
		currentPath?: string;
		impersonationActivateCsrfToken?: string;
		onNavigate?: (path: string) => void;
	}

	let { api, debug = false, currentPath = '/security/permissions-debug', impersonationActivateCsrfToken = '', onNavigate }: Props = $props();

	type TabKey = 'matrix' | 'explain' | 'impersonate';

	function parseQuery(path: string): URLSearchParams {
		const idx = path.indexOf('?');
		return new URLSearchParams(idx === -1 ? '' : path.slice(idx + 1));
	}

	const initialParams = parseQuery(currentPath);
	const initialTabParam = initialParams.get('tab');
	let activeTab = $state<TabKey>(
		initialTabParam === 'explain' || initialTabParam === 'impersonate' ? initialTabParam : 'matrix',
	);
	let initialSiteId = $state(initialParams.get('siteId') ?? '');
	let initialUserId = $state(initialParams.get('userId') ?? '');

	let sites = $state<any[]>([]);
	let users = $state<any[]>([]);
	let isGlobalAdmin = $state(false);
	let canImpersonate = $state(false);
	let tabButtons = $state<Record<string, HTMLButtonElement | null>>({});

	const visibleTabs = $derived<Array<{ key: TabKey; label: string }>>([
		{ key: 'matrix', label: 'ACL Matrix' },
		{ key: 'explain', label: 'Explain Access' },
		...(canImpersonate ? [{ key: 'impersonate' as TabKey, label: 'View As User' }] : []),
	]);

	function extractItems(res: any): any[] {
		if (Array.isArray(res)) return res;
		if (Array.isArray(res?.member)) return res.member;
		if (Array.isArray(res?.['hydra:member'])) return res['hydra:member'];
		if (Array.isArray(res?.items)) return res.items;
		return [];
	}

	function selectTab(tab: TabKey) {
		activeTab = tab;
		const params = parseQuery(currentPath);
		params.set('tab', tab);
		const nextPath = `/security/permissions-debug?${params.toString()}`;
		if (typeof window !== 'undefined') {
			window.history.replaceState(null, '', `#${nextPath}`);
		}
	}

	function handleTabKeydown(event: KeyboardEvent, index: number) {
		const tabs = visibleTabs;
		if (tabs.length === 0) return;
		let nextIndex = -1;
		if (event.key === 'ArrowRight') nextIndex = (index + 1) % tabs.length;
		else if (event.key === 'ArrowLeft') nextIndex = (index - 1 + tabs.length) % tabs.length;
		else if (event.key === 'Home') nextIndex = 0;
		else if (event.key === 'End') nextIndex = tabs.length - 1;
		if (nextIndex === -1) return;
		event.preventDefault();
		const target = tabs[nextIndex];
		selectTab(target.key);
		tabButtons[target.key]?.focus();
	}

	function handleMatrixMeta(meta: { isGlobalAdmin?: boolean; canImpersonate?: boolean; siteId?: number }) {
		if (typeof meta.isGlobalAdmin === 'boolean') isGlobalAdmin = meta.isGlobalAdmin;
		if (typeof meta.canImpersonate === 'boolean') canImpersonate = meta.canImpersonate;
		if (!initialSiteId && typeof meta.siteId === 'number') {
			initialSiteId = String(meta.siteId);
		}
		if (activeTab === 'impersonate' && !canImpersonate) {
			activeTab = 'matrix';
		}
	}

	onMount(async () => {
		try {
			const [sitesRes, usersRes] = await Promise.all([
				api.get('/sites?itemsPerPage=100').catch(() => []),
				api.get('/admin/users?itemsPerPage=100').catch(() => []),
			]);
			sites = extractItems(sitesRes);
			users = extractItems(usersRes);
		} catch {
			// Non-fatal; tabs handle empty selectors gracefully.
		}
	});
</script>

<PageHeader
	title="Permissions Debugger"
	description="Inspect effective Role and UserGroup ACL matrices, trace access decisions step-by-step, or start an audited read-only View As session."
/>

<div
	class="mb-4 flex flex-wrap gap-2 border-b border-border pb-2"
	role="tablist"
	aria-label="Permissions Debugger sections"
>
	{#each visibleTabs as tab, idx (tab.key)}
		<button
			bind:this={tabButtons[tab.key]}
			type="button"
			role="tab"
			id={`perm-tab-${tab.key}`}
			aria-controls={`perm-panel-${tab.key}`}
			aria-selected={activeTab === tab.key}
			tabindex={activeTab === tab.key ? 0 : -1}
			class="admin-btn text-sm {activeTab === tab.key ? 'admin-btn-primary' : 'admin-btn-ghost'}"
			onclick={() => selectTab(tab.key)}
			onkeydown={(e) => handleTabKeydown(e, idx)}
		>
			{tab.label}
		</button>
	{/each}
</div>

{#if activeTab === 'matrix'}
	<div role="tabpanel" id="perm-panel-matrix" aria-labelledby="perm-tab-matrix">
		<PermissionMatrixTab
			{api}
			{sites}
			{users}
			{isGlobalAdmin}
			defaultSiteId={initialSiteId}
			defaultUserId={initialUserId}
			onMeta={handleMatrixMeta}
		/>
	</div>
{:else if activeTab === 'explain'}
	<div role="tabpanel" id="perm-panel-explain" aria-labelledby="perm-tab-explain">
		<ExplainAccessTab
			{api}
			{sites}
			{users}
			{isGlobalAdmin}
			defaultSiteId={initialSiteId}
			defaultUserId={initialUserId}
		/>
	</div>
{:else if activeTab === 'impersonate' && canImpersonate}
	<div role="tabpanel" id="perm-panel-impersonate" aria-labelledby="perm-tab-impersonate">
		<ViewAsUserTab {api} {sites} {users} {impersonationActivateCsrfToken} />
	</div>
{/if}
