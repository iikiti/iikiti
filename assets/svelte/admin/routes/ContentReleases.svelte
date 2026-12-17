<script lang="ts">
	import DataTable, { type DataTableColumn } from '$components/DataTable.svelte';

	interface ReleaseSummary {
		id: number;
		name: string;
		slug: string | null;
		description: string;
		tags: string[];
		status: string;
		scheduledAt: string | null;
		publishedAt: string | null;
		rolledBackAt: string | null;
		rollbackAvailable: boolean;
		itemCount: number;
		createdAt: string | null;
	}

	const STATUS_TABS = [
		{ key: '', label: 'All' },
		{ key: 'draft', label: 'Draft' },
		{ key: 'in_review', label: 'In Review' },
		{ key: 'approved', label: 'Approved' },
		{ key: 'scheduled', label: 'Scheduled' },
		{ key: 'published', label: 'Published' },
		{ key: 'rolled_back', label: 'Rolled Back' },
		{ key: 'cancelled', label: 'Cancelled' },
	];

	let releases = $state<ReleaseSummary[]>([]);
	let total = $state(0);
	let activeStatus = $state('');
	let loading = $state(false);
	let error = $state('');

	let showCreate = $state(false);
	let newName = $state('');
	let newDescription = $state('');
	let newTags = $state('');
	let creating = $state(false);

	async function loadReleases() {
		loading = true;
		error = '';
		try {
			const params = new URLSearchParams({ limit: '50', offset: '0' });
			if (activeStatus) params.set('status', activeStatus);
			const res = await fetch(`/api/content/releases?${params.toString()}`, {
				headers: { Accept: 'application/json' },
			});
			if (!res.ok) throw new Error(`Failed to load releases (${res.status})`);
			const data = await res.json();
			releases = Array.isArray(data.items) ? data.items : [];
			total = typeof data.total === 'number' ? data.total : releases.length;
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to load releases.';
		} finally {
			loading = false;
		}
	}

	async function handleCreate(event: Event) {
		event.preventDefault();
		if (!newName.trim() || creating) return;
		creating = true;
		error = '';
		try {
			const tags = newTags
				.split(',')
				.map((t) => t.trim())
				.filter(Boolean);
			const res = await fetch('/api/content/releases', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
				body: JSON.stringify({
					name: newName.trim(),
					description: newDescription.trim(),
					tags,
				}),
			});
			if (!res.ok) {
				const err = await res.json().catch(() => ({}));
				throw new Error(err.detail || err.message || `Create failed (${res.status})`);
			}
			const created = await res.json();
			showCreate = false;
			newName = '';
			newDescription = '';
			newTags = '';
			if (created?.id) {
				window.location.href = `/admin/content/releases/detail?id=${created.id}`;
				return;
			}
			await loadReleases();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to create release.';
		} finally {
			creating = false;
		}
	}

	function selectTab(statusKey: string) {
		activeStatus = statusKey;
		loadReleases();
	}

	$effect(() => {
		loadReleases();
	});
</script>

<div class="p-6 max-w-6xl mx-auto space-y-6">
	<div class="flex items-center justify-between gap-4">
		<div>
			<h1 class="text-2xl font-semibold">Coordinated Content Releases</h1>
			<p class="text-sm opacity-75">
				Group pages, templates, reusable blocks, menus, assets, redirects, and promotions for unified preview, approval, atomic publish, and grouped rollback.
			</p>
		</div>
		<button
			type="button"
			class="px-4 py-2 rounded-md bg-blue-600 text-white text-sm font-medium hover:bg-blue-700"
			onclick={() => (showCreate = true)}
		>
			+ New Release
		</button>
	</div>

	<div class="flex flex-wrap gap-2 border-b pb-2">
		{#each STATUS_TABS as tab}
			<button
				type="button"
				class="px-3 py-1.5 rounded text-sm font-medium {activeStatus === tab.key
					? 'bg-blue-600 text-white'
					: 'bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700'}"
				onclick={() => selectTab(tab.key)}
			>
				{tab.label}
			</button>
		{/each}
	</div>

	{#if error}
		<div class="p-3 rounded bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-300 text-sm">
			{error}
		</div>
	{/if}

	{#if loading}
		<p class="text-sm opacity-70">Loading releases…</p>
	{:else if releases.length === 0}
		<div class="p-8 text-center border rounded-lg opacity-75 text-sm">
			No releases found{activeStatus ? ` with status "${activeStatus}"` : ''}.
		</div>
	{:else}
		{#snippet releaseCell(rel: ReleaseSummary)}
			<a href="/admin/content/releases/detail?id={rel.id}" class="font-medium text-blue-600 hover:underline">
				{rel.name}
			</a>
			{#if rel.description}
				<div class="text-xs opacity-70 truncate max-w-md">{rel.description}</div>
			{/if}
		{/snippet}

		{#snippet statusCell(rel: ReleaseSummary)}
			<span class="px-2 py-0.5 rounded-full text-xs font-medium bg-gray-200 dark:bg-gray-700">
				{rel.status}
			</span>
		{/snippet}

		{#snippet scheduleCell(rel: ReleaseSummary)}
			<span class="text-xs opacity-80">
				{#if rel.publishedAt}
					Published: {new Date(rel.publishedAt).toLocaleString()}
				{:else if rel.scheduledAt}
					Scheduled: {new Date(rel.scheduledAt).toLocaleString()}
				{:else}
					—
				{/if}
			</span>
		{/snippet}

		{#snippet actionsCell(rel: ReleaseSummary)}
			<a
				href="/admin/content/releases/detail?id={rel.id}"
				class="px-3 py-1 rounded border text-xs font-medium hover:bg-gray-100 dark:hover:bg-gray-800"
			>
				Open
			</a>
		{/snippet}

		{@const columns: DataTableColumn<ReleaseSummary>[] = [
			{ key: 'name', label: 'Release', cell: releaseCell },
			{ key: 'status', label: 'Status', cell: statusCell },
			{ key: 'itemCount', label: 'Items' },
			{
				key: 'scheduledAt',
				label: 'Scheduled / Published',
				sortValue: (row) => row.publishedAt ?? row.scheduledAt ?? '',
				cell: scheduleCell,
			},
			{ key: 'actions', label: 'Actions', sortable: false, align: 'right', cell: actionsCell },
		]}

		<DataTable
			data={releases}
			{columns}
			rowKey={(row) => row.id}
			emptyMessage={`No releases found${activeStatus ? ` with status "${activeStatus}"` : ''}.`}
		/>
		<p class="text-xs opacity-60">Showing {releases.length} of {total} release(s).</p>
	{/if}
</div>

{#if showCreate}
	<div class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
		<div class="bg-white dark:bg-gray-900 rounded-lg shadow-xl max-w-md w-full p-6 space-y-4">
			<h2 class="text-lg font-semibold">Create Content Release</h2>
			<form class="space-y-3" onsubmit={handleCreate}>
				<div>
					<label class="block text-xs font-medium mb-1" for="rel-name">Name</label>
					<input
						id="rel-name"
						type="text"
						required
						bind:value={newName}
						placeholder="e.g. Q4 Product Launch"
						class="w-full px-3 py-2 border rounded text-sm bg-transparent"
					/>
				</div>
				<div>
					<label class="block text-xs font-medium mb-1" for="rel-desc">Description</label>
					<textarea
						id="rel-desc"
						rows="3"
						bind:value={newDescription}
						class="w-full px-3 py-2 border rounded text-sm bg-transparent"
					></textarea>
				</div>
				<div>
					<label class="block text-xs font-medium mb-1" for="rel-tags">Tags (comma-separated)</label>
					<input
						id="rel-tags"
						type="text"
						bind:value={newTags}
						placeholder="campaign, launch"
						class="w-full px-3 py-2 border rounded text-sm bg-transparent"
					/>
				</div>
				<div class="flex justify-end gap-2 pt-2">
					<button
						type="button"
						class="px-3 py-1.5 rounded border text-sm"
						onclick={() => (showCreate = false)}
					>
						Cancel
					</button>
					<button
						type="submit"
						disabled={creating}
						class="px-4 py-1.5 rounded bg-blue-600 text-white text-sm font-medium disabled:opacity-50"
					>
						{creating ? 'Creating…' : 'Create Release'}
					</button>
				</div>
			</form>
		</div>
	</div>
{/if}
