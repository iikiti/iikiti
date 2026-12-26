<script lang="ts">
	import { onMount } from 'svelte';
	import { ApiClient } from '$lib/api';
	import { findScreenByPath, getRouteId } from '$lib/router';
	import AdminLayout from '$components/AdminLayout.svelte';
	import DashboardRoute from './routes/Dashboard.svelte';
	import GenericListPage from './routes/GenericListPage.svelte';
	import GenericDetailPage from './routes/GenericDetailPage.svelte';
	import GenericFormPage from './routes/GenericFormPage.svelte';
	import LoadingRoute from './routes/LoadingRoute.svelte';
	import NotFoundRoute from './routes/NotFoundRoute.svelte';
	import ErrorBoundary from '$components/ErrorBoundary.svelte';
	import type { MenuItem, AdminScreen } from '$types';

	interface Props {
		apiToken: string;
		apiBase?: string;
		logoutCsrfToken?: string;
		impersonation?: any;
		impersonationExitCsrfToken?: string;
		impersonationActivateCsrfToken?: string;
		currentUser?: string;
		debug?: boolean;
		siteHost?: string;
		siteScheme?: string;
	}

	let { apiToken, apiBase = '/api', logoutCsrfToken = '', impersonation = null, impersonationExitCsrfToken = '', impersonationActivateCsrfToken = '', currentUser = '', debug = false, siteHost = '', siteScheme = 'https' }: Props = $props();

	const api = $derived(new ApiClient(apiToken, apiBase, debug, siteHost, siteScheme));

	let currentPath = $state<string>(typeof window !== 'undefined' ? (window.location.hash.slice(1) || '/') : '/');
	let menu: MenuItem[] = $state<MenuItem[]>([]);
	let screens: AdminScreen[] = $state<AdminScreen[]>([]);
	let componentCache: Record<string, any> = $state<Record<string, any>>({});
	let loading = $state(true);

	/**
	 * Core components that are statically bundled with the SPA.
	 * A screen's `component` field matching one of these keys is resolved
	 * directly — no dynamic import needed.
	 */
	const CORE_COMPONENTS: Record<string, any> = {
		Dashboard: DashboardRoute,
	};

	const CORE_COMPONENT_LOADERS: Record<string, () => Promise<{ default: any }>> = {
		Users: () => import('./routes/Users.svelte'),
		UserGroups: () => import('./routes/UserGroups.svelte'),
		Roles: () => import('./routes/Roles.svelte'),
		PermissionsDebug: () => import('./routes/PermissionsDebug.svelte'),
		Applications: () => import('./routes/Applications.svelte'),
		Sites: () => import('./routes/Sites.svelte'),
		Assets: () => import('./routes/Assets.svelte'),
		Batches: () => import('./routes/Batches.svelte'),
		Schedules: () => import('./routes/Schedules.svelte'),
		SiteTransfer: () => import('./routes/SiteTransfer.svelte'),
		Pages: () => import('./routes/Pages.svelte'),
		Taxonomies: () => import('./routes/Taxonomies.svelte'),
		Menus: () => import('./routes/Menus.svelte'),
		ContentTypes: () => import('./routes/ContentTypes.svelte'),
		CustomContentEntries: () => import('./routes/CustomContentEntries.svelte'),
		ContentRevisions: () => import('./routes/ContentRevisions.svelte'),
		ReusableBlocks: () => import('./routes/ReusableBlocks.svelte'),
		BrokenReferences: () => import('./routes/BrokenReferences.svelte'),
		Templates: () => import('./routes/Templates.svelte'),
		Layouts: () => import('./routes/Layouts.svelte'),
		SearchReplace: () => import('./routes/SearchReplace.svelte'),
		WorkflowDefinitions: () => import('./routes/WorkflowDefinitions.svelte'),
		WorkflowTasks: () => import('./routes/WorkflowTasks.svelte'),
		EditorialPublishing: () => import('./routes/EditorialPublishing.svelte'),
		ContentReleases: () => import('./routes/ContentReleases.svelte'),
		ContentReleaseDetail: () => import('./routes/ContentReleaseDetail.svelte'),
		SiteGroups: () => import('./routes/SiteGroups.svelte'),
		AuditLog: () => import('./routes/AuditLog.svelte'),
		Plugins: () => import('./routes/Plugins.svelte'),
		PluginStore: () => import('./routes/PluginStore.svelte'),
		SearchIndexes: () => import('./routes/SearchIndexes.svelte'),
		SearchFilters: () => import('./routes/SearchFilters.svelte'),
		SearchMerchandising: () => import('./routes/SearchMerchandising.svelte'),
		SearchSiteGroups: () => import('./routes/SearchSiteGroups.svelte'),
		Firewall: () => import('./routes/Firewall.svelte'),
		OpsConsole: () => import('./routes/OpsConsole.svelte'),
		SettingsCenter: () => import('./routes/SettingsCenter.svelte'),
		DeliverySettings: () => import('./routes/settings/DeliverySettings.svelte'),
		Notifications: () => import('./routes/Notifications.svelte'),
		NotificationPreferences: () => import('./routes/NotificationPreferences.svelte'),
		Connectors: () => import('./routes/Connectors.svelte'),
		Pipelines: () => import('./routes/Pipelines.svelte'),
		DataExport: () => import('./routes/DataExport.svelte'),
	};

	// Match against the pathname only so dynamic-id screens (e.g.
	// `/admin/templates/edit?id=26`) resolve to their declared `path`.
	const currentScreen = $derived.by(() => findScreenByPath(screens, currentPath) ?? null);
	/** id query param for detail/form screens (`?id=N`), or null. */
	const currentId = $derived.by(() => getRouteId(currentPath));

	const CurrentComponent = $derived.by(() => {
		const screen = currentScreen;
		if (!screen) {
			return NotFoundRoute;
		}

		// Plugin-provided or lazy core component (loaded via dynamic import)
		if (componentCache[screen.path]) {
			return componentCache[screen.path];
		}

		// Eager core component resolved by name
		if (!screen.bundle && screen.component && CORE_COMPONENTS[screen.component]) {
			return CORE_COMPONENTS[screen.component];
		}

		// Lazy core component still loading
		if (!screen.bundle && screen.component && CORE_COMPONENT_LOADERS[screen.component]) {
			return LoadingRoute;
		}

		// Generic metadata-driven component based on screen type
		if (!screen.bundle) {
			switch (screen.type) {
				case 'list':
					return GenericListPage;
				case 'detail':
					return GenericDetailPage;
				case 'form':
					return GenericFormPage;
			}
		}

		return LoadingRoute;
	});

	let componentErrors = $state<Record<string, boolean>>({});
	const inFlightLoads = new Set<string>();

	async function resolveScreen(screen: AdminScreen): Promise<void> {
		if (!screen.component) {
			return;
		}

		if (componentCache[screen.path] || componentErrors[screen.path] || inFlightLoads.has(screen.path)) {
			return;
		}

		inFlightLoads.add(screen.path);
		try {
			if (!screen.bundle) {
				const loader = CORE_COMPONENT_LOADERS[screen.component];
				if (!loader) {
					return;
				}
				const mod = await loader();
				componentCache[screen.path] = mod.default;
				return;
			}

			const mod = await import(/* webpackIgnore: true */ screen.bundle);
			componentCache[screen.path] = mod[screen.component];
		} catch {
			componentErrors[screen.path] = true;
			componentCache[screen.path] = null;
		} finally {
			inFlightLoads.delete(screen.path);
		}
	}

	function navigateTo(path: string) {
		if (typeof window !== 'undefined') {
			window.location.hash = path;
		}
	}

	async function refreshNavigation(): Promise<void> {
		componentCache = {};
		componentErrors = {};
		try {
			menu = await api.getMenu();
		} catch {
			menu = [];
		}

		try {
			screens = await api.getScreens();
		} catch {
			screens = [];
		}
	}

	onMount(() => {
		let cancelled = false;

		const hashHandler = () => {
			currentPath = window.location.hash.slice(1) || '/';
		};
		const refreshHandler = () => {
			void refreshNavigation();
		};
		if (typeof window !== 'undefined') {
			window.addEventListener('hashchange', hashHandler);
			window.addEventListener('iikiti:admin:refresh-screens', refreshHandler);
		}

		void (async () => {
			await refreshNavigation();
			if (cancelled) {
				return;
			}
			loading = false;

			// Default to the first menu entry (the Dashboard) when no route is
			// selected so a bare /admin never lands on "Page Not Found".
			if (typeof window !== 'undefined' && (window.location.hash === '' || window.location.hash === '#' || window.location.hash === '#/')) {
				const fallback = menu.find((item) => item.path)?.path ?? '/dashboard';
				window.location.hash = fallback;
				currentPath = fallback;
			}
		})();

		return () => {
			cancelled = true;
			if (typeof window !== 'undefined') {
				window.removeEventListener('hashchange', hashHandler);
				window.removeEventListener('iikiti:admin:refresh-screens', refreshHandler);
			}
		};
	});

	// When the path changes, kick off dynamic imports for lazy core and plugin screens
	$effect(() => {
		const screen = currentScreen;
		const isLazy = Boolean(screen && (screen.bundle || (screen.component && CORE_COMPONENT_LOADERS[screen.component])));
		if (screen && isLazy && !componentCache[screen.path] && !componentErrors[screen.path]) {
			resolveScreen(screen);
		}
	});
</script>

{#if loading}
	<div class="fixed inset-0 flex items-center justify-center bg-bg z-50">
		<div class="text-center">
			<div class="animate-spin rounded-full h-10 w-10 border-2 border-transparent border-t-accent mb-4"></div>
			<p class="text-text-muted">Loading administration…</p>
		</div>
	</div>
{:else}
		<AdminLayout {menu} {api} {debug} {currentUser} {currentPath} screenTitle={currentScreen?.title} {logoutCsrfToken} {impersonation} {impersonationExitCsrfToken} onNavigate={navigateTo}>
		{#if currentScreen && componentErrors[currentScreen.path]}
			<ErrorBoundary message={`Failed to load screen component "${currentScreen.component ?? currentScreen.path}".`} />
		{:else if CurrentComponent === NotFoundRoute}
			<CurrentComponent currentPath={currentPath} />
		{:else if CurrentComponent === GenericListPage}
			<CurrentComponent {api} {debug} screen={currentScreen} onRowClick={(row: any) => {
				const editPath = currentScreen?.config?.editPath;
				if (editPath && row?.id != null) {
					navigateTo(`${editPath}?id=${row.id}`);
				}
			}} />
		{:else if CurrentComponent === GenericFormPage || CurrentComponent === GenericDetailPage}
			<CurrentComponent {api} {debug} screen={currentScreen} id={currentId} />
		{:else if (currentScreen?.component === 'AuditLog' || currentScreen?.component === 'Pipelines') && CurrentComponent !== LoadingRoute}
			<CurrentComponent {api} {debug} {currentPath} id={currentId} />
		{:else if currentScreen?.component === 'PermissionsDebug' && CurrentComponent !== LoadingRoute}
			<CurrentComponent {api} {debug} {currentPath} {impersonationActivateCsrfToken} onNavigate={navigateTo} />
		{:else}
			<CurrentComponent {api} {debug} screen={currentScreen} onNavigate={navigateTo} />
		{/if}
	</AdminLayout>
{/if}
