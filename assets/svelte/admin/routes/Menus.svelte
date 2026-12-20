<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import PageHeader from '$components/PageHeader.svelte';
	import ImpactGraphModal from '$components/ImpactGraphModal.svelte';

	interface MenuSummary {
		id: number;
		siteId: number;
		scope: string;
		name: string;
		slug: string;
		location: string | null;
		maxDepth: number;
		description: string;
		itemCount: number;
	}

	interface MenuLocation {
		slug: string;
		label: string;
		description: string;
	}

	interface MenuItemRecord {
		id: number;
		menuId: number;
		parentId: number | null;
		position: number;
		itemType: 'object' | 'custom_url' | 'heading' | 'page_tree' | 'taxonomy_terms';
		targetId: number | null;
		targetType: string | null;
		enabled: boolean;
		label: string | Record<string, unknown> | null;
		url: string | Record<string, unknown> | null;
		options: Record<string, unknown>;
	}

	interface TargetOption {
		id: number;
		type: string;
		label: string;
		path: string;
	}

	let { api }: { api: ApiClient } = $props();

	let menus = $state<MenuSummary[]>([]);
	let locations = $state<MenuLocation[]>([]);
	let selectedMenuId = $state<number | null>(null);
	let items = $state<MenuItemRecord[]>([]);
	let loading = $state(false);
	let saving = $state(false);
	let error = $state('');

	// Create menu form
	let newMenuName = $state('');
	let newMenuSlug = $state('');
	let newMenuLocation = $state('');

	// Edit selected menu form
	let editMenuName = $state('');
	let editMenuSlug = $state('');
	let editMenuLocation = $state('');
	let editMenuMaxDepth = $state(4);

	// Add / edit item form
	let editingItemId = $state<number | null>(null);
	let itemType = $state<MenuItemRecord['itemType']>('custom_url');
	let itemLabel = $state('');
	let itemUrl = $state('');
	let itemParentId = $state<string>('');
	let itemTargetType = $state('page');
	let itemTargetId = $state<string>('');
	let itemOpenInNewTab = $state(false);
	let itemVisibility = $state('all');
	let targetQuery = $state('');
	let targetResults = $state<TargetOption[]>([]);

	const selectedMenu = $derived(menus.find((m) => m.id === selectedMenuId) ?? null);
	const allowedParentItems = $derived(
		items.filter(
			(it) =>
				it.id !== editingItemId &&
				it.itemType !== 'page_tree' &&
				it.itemType !== 'taxonomy_terms',
		),
	);

	function handleItemTypeChange(nextType: MenuItemRecord['itemType']) {
		itemType = nextType;
		targetResults = [];
		itemTargetId = '';
		if (nextType === 'page_tree') {
			itemTargetType = 'page';
		} else if (nextType === 'taxonomy_terms') {
			itemTargetType = 'taxonomy';
		} else if (nextType === 'object' && itemTargetType === 'taxonomy') {
			itemTargetType = 'page';
		}
	}

	async function loadMenus() {
		loading = true;
		error = '';
		try {
			const res = (await api.get('/admin/menus')) as { items?: MenuSummary[]; locations?: MenuLocation[] };
			menus = res.items ?? [];
			locations = res.locations ?? [];
			if (selectedMenuId === null && menus.length > 0) {
				await selectMenu(menus[0].id);
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load navigation menus.';
		} finally {
			loading = false;
		}
	}

	async function selectMenu(id: number) {
		selectedMenuId = id;
		editingItemId = null;
		itemParentId = '';
		targetResults = [];
		itemTargetId = '';
		error = '';
		const found = menus.find((m) => m.id === id);
		if (found) {
			editMenuName = found.name;
			editMenuSlug = found.slug;
			editMenuLocation = found.location ?? '';
			editMenuMaxDepth = found.maxDepth;
		}
		try {
			const res = (await api.get(`/admin/menus/${id}`)) as { menu?: MenuSummary; items?: MenuItemRecord[] };
			items = res.items ?? [];
			if (res.menu) {
				editMenuName = res.menu.name;
				editMenuSlug = res.menu.slug;
				editMenuLocation = res.menu.location ?? '';
				editMenuMaxDepth = res.menu.maxDepth;
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load menu items.';
		}
	}

	async function createMenu(e: SubmitEvent) {
		e.preventDefault();
		if (!newMenuName.trim() || saving) return;
		saving = true;
		error = '';
		try {
			const created = (await api.post('/admin/menus', {
				name: newMenuName.trim(),
				slug: newMenuSlug.trim() || undefined,
				location: newMenuLocation || null,
			})) as MenuSummary;
			newMenuName = '';
			newMenuSlug = '';
			newMenuLocation = '';
			await loadMenus();
			await selectMenu(created.id);
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to create menu.';
		} finally {
			saving = false;
		}
	}

	async function saveMenuSettings(e: SubmitEvent) {
		e.preventDefault();
		if (!selectedMenuId || saving) return;
		saving = true;
		error = '';
		try {
			await api.put(`/admin/menus/${selectedMenuId}`, {
				name: editMenuName.trim(),
				slug: editMenuSlug.trim(),
				location: editMenuLocation || null,
				maxDepth: Number(editMenuMaxDepth),
			});
			await loadMenus();
			await selectMenu(selectedMenuId);
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to update menu settings.';
		} finally {
			saving = false;
		}
	}

	let deletingMenuId = $state<number | null>(null);

	function deleteMenu(id: number) {
		deletingMenuId = id;
	}

	async function confirmDeleteMenu(opts: { force: boolean }) {
		const id = deletingMenuId;
		if (id === null) return;
		saving = true;
		error = '';
		try {
			const suffix = opts.force ? '?force=1' : '';
			await api.delete(`/admin/menus/${id}${suffix}`);
			if (selectedMenuId === id) {
				selectedMenuId = null;
				items = [];
			}
			deletingMenuId = null;
			await loadMenus();
		} finally {
			saving = false;
		}
	}

	async function searchTargets() {
		error = '';
		try {
			const query = new URLSearchParams({ type: itemTargetType, q: targetQuery });
			const res = (await api.get(`/admin/menus/targets?${query.toString()}`)) as { items?: TargetOption[] };
			targetResults = res.items ?? [];
		} catch (err) {
			targetResults = [];
			error = err instanceof Error ? err.message : 'Failed to search targets.';
		}
	}

	function startEditItem(item: MenuItemRecord) {
		editingItemId = item.id;
		itemType = item.itemType;
		itemLabel = typeof item.label === 'string' ? item.label : '';
		itemUrl = typeof item.url === 'string' ? item.url : '';
		itemParentId = item.parentId ? String(item.parentId) : '';
		itemTargetType = item.targetType ?? (item.itemType === 'taxonomy_terms' ? 'taxonomy' : 'page');
		itemTargetId = item.targetId ? String(item.targetId) : '';
		itemOpenInNewTab = Boolean(item.options?.openInNewTab);
		itemVisibility = typeof item.options?.visibility === 'string' ? item.options.visibility : 'all';
	}

	function cancelEditItem() {
		editingItemId = null;
		itemLabel = '';
		itemUrl = '';
		itemParentId = '';
		itemTargetId = '';
		itemOpenInNewTab = false;
		itemVisibility = 'all';
	}

	async function saveItem(e: SubmitEvent) {
		e.preventDefault();
		if (!selectedMenuId || saving) return;
		saving = true;
		error = '';
		const payload = {
			itemType,
			label: itemLabel.trim(),
			url: itemType === 'custom_url' ? itemUrl.trim() : undefined,
			targetId: itemTargetId ? Number(itemTargetId) : null,
			parentId: itemParentId ? Number(itemParentId) : null,
			options: {
				openInNewTab: itemOpenInNewTab,
				visibility: itemVisibility,
			},
		};
		try {
			if (editingItemId !== null) {
				await api.put(`/admin/menus/${selectedMenuId}/items/${editingItemId}`, payload);
			} else {
				await api.post(`/admin/menus/${selectedMenuId}/items`, { ...payload, position: items.length });
			}
			cancelEditItem();
			await selectMenu(selectedMenuId);
			await loadMenus();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to save menu item.';
		} finally {
			saving = false;
		}
	}

	async function toggleEnabled(item: MenuItemRecord) {
		if (!selectedMenuId || saving) return;
		saving = true;
		error = '';
		try {
			await api.put(`/admin/menus/${selectedMenuId}/items/${item.id}`, { enabled: !item.enabled });
			await selectMenu(selectedMenuId);
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to update menu item.';
		} finally {
			saving = false;
		}
	}

	function siblingsOf(item: MenuItemRecord): MenuItemRecord[] {
		return items.filter((candidate) => candidate.parentId === item.parentId);
	}

	async function moveItem(item: MenuItemRecord, delta: number) {
		if (!selectedMenuId || saving) return;
		const siblings = siblingsOf(item);
		const currentIdx = siblings.findIndex((s) => s.id === item.id);
		const targetIdx = currentIdx + delta;
		if (currentIdx < 0 || targetIdx < 0 || targetIdx >= siblings.length) return;

		const reordered = [...siblings];
		const [moved] = reordered.splice(currentIdx, 1);
		reordered.splice(targetIdx, 0, moved);

		saving = true;
		error = '';
		try {
			await api.put(`/admin/menus/${selectedMenuId}/items/reorder`, {
				items: reordered.map((it, idx) => ({ id: it.id, parentId: it.parentId, position: idx })),
			});
			await selectMenu(selectedMenuId);
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to reorder items.';
		} finally {
			saving = false;
		}
	}

	async function deleteItem(item: MenuItemRecord) {
		if (!selectedMenuId || saving) return;
		const hasChildren = items.some((c) => c.parentId === item.id);
		let mode = 'reparent';
		if (hasChildren) {
			const cascade = confirm(
				`Delete "${displayLabel(item.label)}" and all child items?\n\nClick OK to delete the entire subtree, or Cancel to abort.`,
			);
			if (!cascade) return;
			mode = 'cascade';
		} else if (!confirm(`Delete menu item "${displayLabel(item.label)}"?`)) {
			return;
		}

		saving = true;
		error = '';
		try {
			await api.delete(`/admin/menus/${selectedMenuId}/items/${item.id}?mode=${mode}`);
			if (editingItemId === item.id) {
				cancelEditItem();
			}
			await selectMenu(selectedMenuId);
			await loadMenus();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to delete item.';
		} finally {
			saving = false;
		}
	}

	function displayLabel(val: MenuItemRecord['label']): string {
		if (typeof val === 'string') {
			return val.trim() !== '' ? val.trim() : '(auto target title)';
		}
		if (val && typeof val === 'object') {
			const bag =
				typeof (val as { translations?: unknown }).translations === 'object' &&
				(val as { translations?: unknown }).translations !== null
					? ((val as { translations: Record<string, unknown> }).translations)
					: val;
			const first = Object.values(bag).find((v) => typeof v === 'string' && v.trim() !== '');
			return typeof first === 'string' ? first.trim() : '(auto target title)';
		}
		return '(auto target title)';
	}

	onMount(() => {
		void loadMenus();
	});
</script>

<PageHeader title="Navigation Menus" description="Manage site navigation menus, theme locations, and hierarchical link trees." />

{#if error}
	<div class="iikiti-alert iikiti-alert--error" role="alert">{error}</div>
{/if}

<div class="menus-grid">
	<section class="menus-panel" aria-label="Navigation menus list">
		<h2>Menus</h2>
		<form class="menus-form" onsubmit={createMenu}>
			<label for="new-menu-name">Menu name</label>
			<input id="new-menu-name" type="text" placeholder="e.g. Main Navigation" bind:value={newMenuName} required />
			<label for="new-menu-slug">Slug (optional)</label>
			<input id="new-menu-slug" type="text" placeholder="main-navigation" bind:value={newMenuSlug} />
			<label for="new-menu-location">Assigned location</label>
			<select id="new-menu-location" bind:value={newMenuLocation}>
				<option value="">No assigned location</option>
				{#each locations as loc}
					<option value={loc.slug}>{loc.label} ({loc.slug})</option>
				{/each}
			</select>
			<button type="submit" class="btn btn-primary" disabled={saving}>Create Menu</button>
		</form>

		{#if loading && menus.length === 0}
			<p>Loading menus…</p>
		{:else if menus.length === 0}
			<p>No navigation menus yet.</p>
		{:else}
			<ul class="menus-list">
				{#each menus as menu (menu.id)}
					<li class:is-selected={menu.id === selectedMenuId}>
						<button
							type="button"
							class="menu-select-btn"
							aria-current={menu.id === selectedMenuId ? 'true' : undefined}
							onclick={() => selectMenu(menu.id)}
						>
							<strong>{menu.name}</strong>
							<small>{menu.slug}{menu.location ? ` · ${menu.location}` : ''} · {menu.itemCount} items</small>
						</button>
						<button
							type="button"
							class="btn btn-danger btn-sm"
							aria-label="Delete menu {menu.name}"
							disabled={saving}
							onclick={() => deleteMenu(menu.id)}
						>
							Delete
						</button>
					</li>
				{/each}
			</ul>
		{/if}
	</section>

	<section class="menus-panel" aria-label="Selected menu editor">
		{#if selectedMenu}
			<h2>{selectedMenu.name} <small>({selectedMenu.slug})</small></h2>

			<details class="menu-settings">
				<summary>Menu settings</summary>
				<form class="menus-form" onsubmit={saveMenuSettings}>
					<label for="edit-menu-name">Name</label>
					<input id="edit-menu-name" type="text" bind:value={editMenuName} required />
					<label for="edit-menu-slug">Slug</label>
					<input id="edit-menu-slug" type="text" bind:value={editMenuSlug} required />
					<label for="edit-menu-location">Location</label>
					<select id="edit-menu-location" bind:value={editMenuLocation}>
						<option value="">No assigned location</option>
						{#each locations as loc}
							<option value={loc.slug}>{loc.label} ({loc.slug})</option>
						{/each}
					</select>
					<label for="edit-menu-depth">Max depth (1–6)</label>
					<input id="edit-menu-depth" type="number" min="1" max="6" bind:value={editMenuMaxDepth} />
					<button type="submit" class="btn btn-primary" disabled={saving}>Save Settings</button>
				</form>
			</details>

			<form class="menus-form" onsubmit={saveItem}>
				<h3>{editingItemId !== null ? `Edit Item #${editingItemId}` : 'Add Item'}</h3>
				<label for="item-type">Item type</label>
				<select
					id="item-type"
					value={itemType}
					onchange={(e) => handleItemTypeChange((e.currentTarget as HTMLSelectElement).value as MenuItemRecord['itemType'])}
				>
					<option value="custom_url">Custom URL</option>
					<option value="object">CMS Object (Page / Entry / Term)</option>
					<option value="heading">Heading / Group Label</option>
					<option value="page_tree">Dynamic Page Subtree</option>
					<option value="taxonomy_terms">Dynamic Taxonomy Terms</option>
				</select>

				<label for="item-label">Label</label>
				<input id="item-label" type="text" placeholder="Optional for CMS objects" bind:value={itemLabel} />

				{#if itemType === 'custom_url'}
					<label for="item-url">URL</label>
					<input id="item-url" type="text" placeholder="/about or https://..." bind:value={itemUrl} required />
				{:else if itemType === 'object' || itemType === 'page_tree' || itemType === 'taxonomy_terms'}
					<div class="target-search">
						<select aria-label="Target type" bind:value={itemTargetType} disabled={itemType !== 'object'}>
							<option value="page">Page</option>
							<option value="customcontententry">Custom Content Entry</option>
							<option value="taxonomy">Taxonomy</option>
							<option value="taxonomyterm">Taxonomy Term</option>
						</select>
						<input type="text" aria-label="Search target" placeholder="Search target…" bind:value={targetQuery} />
						<button type="button" class="btn" onclick={searchTargets}>Search</button>
					</div>
					<label for="item-target">Target</label>
					<select id="item-target" bind:value={itemTargetId}>
						<option value="">Select target (or root for Page Subtree)</option>
						{#each targetResults as t (t.id)}
							<option value={String(t.id)}>{t.label} ({t.path})</option>
						{/each}
					</select>
				{/if}

				<label for="item-parent">Parent item</label>
				<select id="item-parent" bind:value={itemParentId}>
					<option value="">Top-level item</option>
					{#each allowedParentItems as candidate (candidate.id)}
						<option value={String(candidate.id)}>Child of: {displayLabel(candidate.label)}</option>
					{/each}
				</select>

				<label for="item-visibility">Visibility</label>
				<select id="item-visibility" bind:value={itemVisibility}>
					<option value="all">Visible to everyone</option>
					<option value="authenticated">Signed-in users only</option>
					<option value="anonymous">Guests only</option>
				</select>

				<label><input type="checkbox" bind:checked={itemOpenInNewTab} /> Open in new tab</label>
				<div class="item-actions">
					<button type="submit" class="btn btn-primary" disabled={saving}>
						{editingItemId !== null ? 'Update Item' : 'Add Item'}
					</button>
					{#if editingItemId !== null}
						<button type="button" class="btn" onclick={cancelEditItem}>Cancel</button>
					{/if}
				</div>
			</form>

			{#if items.length === 0}
				<p>No items in this menu yet.</p>
			{:else}
				<ul class="items-list">
					{#each items as item (item.id)}
						{@const siblings = siblingsOf(item)}
						{@const sibIdx = siblings.findIndex((s) => s.id === item.id)}
						{@const labelText = displayLabel(item.label)}
						<li class:is-disabled={!item.enabled}>
							<div class="item-meta">
								<strong>{labelText}</strong>
								<small>{item.itemType}{item.parentId ? ` · parent #${item.parentId}` : ''}</small>
							</div>
							<div class="item-actions">
								<button
									type="button"
									class="btn btn-sm"
									aria-label="Move {labelText} up"
									onclick={() => moveItem(item, -1)}
									disabled={saving || sibIdx <= 0}
								>
									↑
								</button>
								<button
									type="button"
									class="btn btn-sm"
									aria-label="Move {labelText} down"
									onclick={() => moveItem(item, 1)}
									disabled={saving || sibIdx < 0 || sibIdx >= siblings.length - 1}
								>
									↓
								</button>
								<button
									type="button"
									class="btn btn-sm"
									aria-label="Edit {labelText}"
									disabled={saving}
									onclick={() => startEditItem(item)}
								>
									Edit
								</button>
								<button
									type="button"
									class="btn btn-sm"
									aria-label="{item.enabled ? 'Disable' : 'Enable'} {labelText}"
									disabled={saving}
									onclick={() => toggleEnabled(item)}
								>
									{item.enabled ? 'Disable' : 'Enable'}
								</button>
								<button
									type="button"
									class="btn btn-danger btn-sm"
									aria-label="Delete {labelText}"
									disabled={saving}
									onclick={() => deleteItem(item)}
								>
									Delete
								</button>
							</div>
						</li>
					{/each}
				</ul>
			{/if}
		{:else}
			<p>Select or create a navigation menu to manage its items.</p>
		{/if}
	</section>

	<ImpactGraphModal
		open={deletingMenuId !== null}
		targetType="navigation_menu"
		targetId={deletingMenuId ?? ''}
		targetLabel={menus.find((m) => m.id === deletingMenuId)?.name ?? ''}
		action="delete"
		allSites={menus.find((m) => m.id === deletingMenuId)?.scope === 'global'}
		apiClient={api}
		onConfirm={confirmDeleteMenu}
		onClose={() => (deletingMenuId = null)}
	/>
</div>

<style>
	.menus-grid { display: grid; grid-template-columns: 1fr 2fr; gap: 1.5rem; }
	.menus-panel { background: var(--surface, #fff); border: 1px solid var(--border, #e2e8f0); border-radius: 8px; padding: 1rem; }
	.menus-form { display: flex; flex-direction: column; gap: 0.5rem; margin-bottom: 1rem; }
	.menu-settings { margin-bottom: 1rem; padding: 0.5rem; border: 1px solid var(--border, #e2e8f0); border-radius: 6px; }
	.menus-list, .items-list { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 0.5rem; }
	.menus-list li, .items-list li { display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; padding: 0.5rem; border: 1px solid var(--border, #e2e8f0); border-radius: 6px; }
	.menus-list li.is-selected { border-color: var(--primary, #2563eb); background: var(--surface-subtle, #f8fafc); }
	.items-list li.is-disabled { opacity: 0.6; }
	.menu-select-btn { background: none; border: none; text-align: left; cursor: pointer; display: flex; flex-direction: column; flex: 1; }
	.target-search { display: flex; gap: 0.5rem; }
	.item-actions { display: flex; gap: 0.25rem; }
</style>
