<script lang="ts">
	import { onMount } from 'svelte';
	import { PageHeader, Button, Badge, Card, NodeGraphCanvas, ImpactGraphModal } from '../../shared/components';
	import type { CatalogEntry, GraphNode, PipelineGraphData, SocketTypeDescriptor } from './pipelines/types';

	let { api, id = null }: { api: any; id?: string | number | null } = $props();

	let scope = $state<'site' | 'app'>('site');
	let groupBy = $state<'plugin' | 'action' | 'category'>('plugin');
	let search = $state('');
	let pipelines = $state<any[]>([]);
	let selectedPipeline = $state<any | null>(null);
	let graph = $state<PipelineGraphData>({ nodes: [], edges: [], viewport: { x: 40, y: 40, zoom: 1 } });
	let selectedNodeId = $state<string | null>(null);
	let catalogTriggers = $state<CatalogEntry[]>([]);
	let catalogActions = $state<CatalogEntry[]>([]);
	let socketTypes = $state<Record<string, SocketTypeDescriptor>>({});
	let validationErrors = $state<Array<{ code: string; message: string }>>([]);
	let statusMessage = $state('');
	let jsonError = $state('');
	let activeTab = $state<'editor' | 'versions' | 'runs'>('editor');
	let versions = $state<any[]>([]);
	let runs = $state<any[]>([]);
	let runStepStatus = $state<Record<string, string>>({});
	let showCreate = $state(false);
	let newName = $state('');
	let newSlug = $state('');
	let newMode = $state<'async' | 'interactive' | 'frontend'>('async');

	let catalogByKey = $derived.by(() => {
		const map: Record<string, CatalogEntry> = Object.create(null);
		for (const t of catalogTriggers) map[t.key] = { ...t, kind: 'trigger' };
		for (const a of catalogActions) map[a.key] = a;
		return map;
	});

	let selectedNode = $derived(graph.nodes.find((n) => n.id === selectedNodeId) ?? null);

	let groupedPipelines = $derived.by(() => {
		const groups = new Map<string, any[]>();
		for (const p of pipelines) {
			if (search && !`${p.name} ${p.slug}`.toLowerCase().includes(search.toLowerCase())) continue;
			const keys: string[] =
				groupBy === 'plugin'
					? [p.ownerPlugin || 'core']
					: groupBy === 'category'
						? [p.category || 'general']
						: (p.actionKeys?.length ? p.actionKeys : ['(no actions)']);
			for (const k of keys) {
				const list = groups.get(k) ?? [];
				list.push(p);
				groups.set(k, list);
			}
		}
		return Array.from(groups.entries()).sort(([a], [b]) => a.localeCompare(b));
	});

	async function loadCatalog() {
		const res = await api.get('/admin/pipelines/catalog');
		catalogTriggers = res.triggers ?? [];
		catalogActions = res.actions ?? [];
		const st: Record<string, SocketTypeDescriptor> = Object.create(null);
		for (const s of res.socketTypes ?? []) st[s.key] = s;
		socketTypes = st;
	}

	async function loadPipelines() {
		const res = await api.get(`/admin/pipelines?scope=${scope}&groupBy=${groupBy}`);
		pipelines = res.items ?? [];
	}

	async function openPipeline(pipelineId: number) {
		const detail = await api.get(`/admin/pipelines/${pipelineId}?scope=${scope}`);
		selectedPipeline = detail;
		graph = detail.graph ?? { nodes: [], edges: [], viewport: { x: 40, y: 40, zoom: 1 } };
		selectedNodeId = null;
		validationErrors = [];
		statusMessage = '';
		jsonError = '';
		runStepStatus = {};
		activeTab = 'editor';
	}

	async function createPipeline() {
		if (!newName.trim() || !newSlug.trim()) return;
		const created = await api.post(`/admin/pipelines?scope=${scope}`, {
			name: newName.trim(),
			slug: newSlug.trim(),
			executionMode: newMode,
			category: 'custom',
		});
		showCreate = false;
		newName = '';
		newSlug = '';
		await loadPipelines();
		await openPipeline(created.id);
	}

	let pendingPipelineImpact = $state<{ pipeline: any; action: 'delete' | 'disable' } | null>(null);

	async function toggleEnabled(p: any) {
		if (p.enabled) {
			pendingPipelineImpact = { pipeline: p, action: 'disable' };
			return;
		}
		await api.patch(`/admin/pipelines/${p.id}?scope=${scope}`, { enabled: true });
		await loadPipelines();
		if (selectedPipeline?.id === p.id) {
			selectedPipeline = { ...selectedPipeline, enabled: true };
		}
	}

	async function duplicatePipeline(p: any) {
		const clone = await api.post(`/admin/pipelines/${p.id}/duplicate?scope=${scope}`, {});
		await loadPipelines();
		await openPipeline(clone.id);
	}

	function deletePipeline(p: any) {
		pendingPipelineImpact = { pipeline: p, action: 'delete' };
	}

	async function confirmPipelineImpact(opts: { force: boolean }) {
		const pending = pendingPipelineImpact;
		if (!pending) return;
		const p = pending.pipeline;
		if (pending.action === 'disable') {
			const suffix = opts.force ? '&force=1' : '';
			await api.patch(`/admin/pipelines/${p.id}?scope=${scope}${suffix}`, { enabled: false });
			if (selectedPipeline?.id === p.id) {
				selectedPipeline = { ...selectedPipeline, enabled: false };
			}
		} else {
			const suffix = opts.force ? '&force=1' : '';
			await api.delete(`/admin/pipelines/${p.id}?scope=${scope}${suffix}`);
			if (selectedPipeline?.id === p.id) selectedPipeline = null;
		}
		pendingPipelineImpact = null;
		await loadPipelines();
	}

	async function loadVersions() {
		if (!selectedPipeline) return;
		const res = await api.get(`/admin/pipelines/${selectedPipeline.id}/versions?scope=${scope}`);
		versions = res.items ?? [];
	}

	async function rollbackVersion(versionId: number) {
		if (!selectedPipeline) return;
		await api.post(`/admin/pipelines/${selectedPipeline.id}/versions/${versionId}/rollback?scope=${scope}`, {});
		statusMessage = 'Rolled back.';
		await openPipeline(selectedPipeline.id);
	}

	async function loadRuns() {
		if (!selectedPipeline) return;
		const res = await api.get(`/admin/pipelines/${selectedPipeline.id}/runs?scope=${scope}`);
		runs = res.items ?? [];
	}

	async function inspectRun(runId: number) {
		if (!selectedPipeline) return;
		const detail = await api.get(`/admin/pipelines/${selectedPipeline.id}/runs/${runId}?scope=${scope}`);
		const statusMap: Record<string, string> = {};
		for (const s of detail.steps ?? []) statusMap[s.nodeId] = s.status;
		runStepStatus = statusMap;
		activeTab = 'editor';
	}

	async function replayRun(runId: number) {
		if (!selectedPipeline) return;
		await api.post(`/admin/pipelines/${selectedPipeline.id}/runs/${runId}/replay?scope=${scope}`, {});
		statusMessage = 'Replay queued.';
		await loadRuns();
	}

	function addNode(entry: CatalogEntry, kind: GraphNode['kind']) {
		if (!selectedPipeline?.locks?.editable) return;
		statusMessage = '';
		const nid = `n_${Date.now()}_${Math.random().toString(36).slice(2, 5)}`;
		graph.nodes = [
			...graph.nodes,
			{
				id: nid,
				key: entry.key,
				kind,
				label: entry.label,
				config: {},
				position: { x: 100 + graph.nodes.length * 40, y: 80 + graph.nodes.length * 30 },
				locks: { lockedDelete: false, lockedEdit: false, lockedConnections: false, lockedPosition: false },
			},
		];
		selectedNodeId = nid;
	}

	async function saveDraft() {
		if (!selectedPipeline) return;
		validationErrors = [];
		try {
			await api.put(`/admin/pipelines/${selectedPipeline.id}/draft?scope=${scope}`, { graph });
			statusMessage = 'Draft saved.';
		} catch (e: any) {
			validationErrors = e?.data?.errors ?? [{ code: 'save_failed', message: e?.message ?? 'Save failed.' }];
		}
	}

	async function publishDraft() {
		if (!selectedPipeline) return;
		await saveDraft();
		if (validationErrors.length > 0) return;
		try {
			await api.post(`/admin/pipelines/${selectedPipeline.id}/publish?scope=${scope}`, {});
			statusMessage = 'Pipeline published.';
			await loadPipelines();
		} catch (e: any) {
			validationErrors = [{ code: 'publish_failed', message: e?.message ?? 'Publish failed.' }];
		}
	}

	onMount(async () => {
		await Promise.all([loadCatalog(), loadPipelines()]);
		const queryId = id ?? new URLSearchParams(window.location.hash.split('?')[1] ?? '').get('id');
		if (queryId && Number.isFinite(Number(queryId))) {
			await openPipeline(Number(queryId));
		}
	});
</script>

<div class="space-y-4">
	<PageHeader title="Pipelines" description="Visual node-graph pipelines for interactive flows, server automations, and front-end browser scripts." />

	<div class="flex flex-wrap items-center justify-between gap-2">
		<div class="flex items-center gap-2">
			<Button variant={scope === 'site' ? 'primary' : 'secondary'} onclick={() => { scope = 'site'; selectedPipeline = null; loadPipelines(); }}>Site Scope</Button>
			<Button variant={scope === 'app' ? 'primary' : 'secondary'} onclick={() => { scope = 'app'; selectedPipeline = null; loadPipelines(); }}>App (Global)</Button>
			<span class="mx-2 text-border">|</span>
			<Button variant={groupBy === 'plugin' ? 'primary' : 'secondary'} onclick={() => (groupBy = 'plugin')}>By Plugin</Button>
			<Button variant={groupBy === 'action' ? 'primary' : 'secondary'} onclick={() => (groupBy = 'action')}>By Action</Button>
			<Button variant={groupBy === 'category' ? 'primary' : 'secondary'} onclick={() => (groupBy = 'category')}>By Category</Button>
		</div>
		<div class="flex items-center gap-2">
			<input type="search" bind:value={search} placeholder="Filter pipelines…" class="px-3 py-1.5 text-sm rounded border border-border bg-surface" />
			<Button variant="primary" onclick={() => (showCreate = !showCreate)}>+ New Pipeline</Button>
		</div>
	</div>

	{#if showCreate}
		<Card>
			<div class="flex flex-wrap items-end gap-3 text-xs">
				<label class="block"><span class="text-text-muted">Name</span><input type="text" bind:value={newName} class="mt-1 px-2 py-1 rounded border border-border bg-surface" /></label>
				<label class="block"><span class="text-text-muted">Slug</span><input type="text" bind:value={newSlug} class="mt-1 px-2 py-1 rounded border border-border bg-surface" /></label>
				<label class="block">
					<span class="text-text-muted">Mode</span>
					<select bind:value={newMode} class="mt-1 px-2 py-1 rounded border border-border bg-surface">
						<option value="async">Async (Server)</option>
						<option value="interactive">Interactive (Multi-Step)</option>
						<option value="frontend">Front-End (Browser)</option>
					</select>
				</label>
				<Button variant="primary" onclick={createPipeline}>Create</Button>
			</div>
		</Card>
	{/if}

	{#if selectedPipeline}
		<Card>
			<div class="flex flex-wrap items-center justify-between gap-2 mb-3">
				<div class="flex items-center gap-2">
					<Button variant="secondary" onclick={() => (selectedPipeline = null)}>← Back</Button>
					<h2 class="text-lg font-semibold">{selectedPipeline.name}</h2>
					<Badge>{selectedPipeline.executionMode}</Badge>
					{#if !selectedPipeline.locks?.deletable}<Badge>System</Badge>{/if}
				</div>
				<div class="flex items-center gap-2">
					{#if statusMessage}<span class="text-xs text-emerald-500">{statusMessage}</span>{/if}
					<Button variant={activeTab === 'editor' ? 'primary' : 'secondary'} onclick={() => (activeTab = 'editor')}>Canvas</Button>
					<Button variant={activeTab === 'versions' ? 'primary' : 'secondary'} onclick={() => { activeTab = 'versions'; loadVersions(); }}>Versions</Button>
					<Button variant={activeTab === 'runs' ? 'primary' : 'secondary'} onclick={() => { activeTab = 'runs'; loadRuns(); }}>Runs</Button>
					{#if selectedPipeline.locks?.duplicatable}
						<Button variant="secondary" onclick={() => duplicatePipeline(selectedPipeline)}>Duplicate</Button>
					{/if}
					<Button variant="secondary" onclick={saveDraft} disabled={!selectedPipeline.locks?.editable}>Save Draft</Button>
					<Button variant="primary" onclick={publishDraft} disabled={!selectedPipeline.locks?.editable}>Publish</Button>
				</div>
			</div>

			{#if validationErrors.length > 0}
				<div class="mb-3 rounded border border-rose-500/40 bg-rose-950/30 p-3 text-xs text-rose-200 space-y-1">
					{#each validationErrors as err}
						<div><strong>{err.code}:</strong> {err.message}</div>
					{/each}
				</div>
			{/if}

			{#if activeTab === 'versions'}
				<div class="divide-y divide-border text-xs">
					{#each versions as v}
						<div class="py-2 flex items-center justify-between">
							<span>v{v.versionNumber} · {v.status} · {v.createdAt}</span>
							<Button variant="secondary" onclick={() => rollbackVersion(v.id)}>Rollback</Button>
						</div>
					{/each}
				</div>
			{:else if activeTab === 'runs'}
				<div class="divide-y divide-border text-xs">
					{#each runs as r}
						<div class="py-2 flex items-center justify-between">
							<span>#{r.id} · {r.status} · {r.triggerKey} · {r.durationMs ?? 0}ms</span>
							<div class="flex gap-2">
								<Button variant="secondary" onclick={() => inspectRun(r.id)}>Trace on Canvas</Button>
								<Button variant="secondary" onclick={() => replayRun(r.id)}>Replay</Button>
							</div>
						</div>
					{/each}
				</div>
			{:else}
				<div class="grid grid-cols-12 gap-3">
					<div class="col-span-3 max-h-[640px] overflow-y-auto space-y-3 pr-1 text-xs">
						<div class="font-semibold uppercase tracking-wider text-text-muted">Triggers</div>
						{#each catalogTriggers.filter((t) => t.executionModes.includes(selectedPipeline.executionMode)) as t}
							<button type="button" class="w-full text-left px-2 py-1.5 rounded border border-border hover:bg-surface-hover" onclick={() => addNode(t, 'trigger')}>
								<div class="font-medium">{t.label}</div>
								<div class="text-[10px] text-text-muted">{t.pluginSlug} · {t.key}</div>
							</button>
						{/each}
						<div class="font-semibold uppercase tracking-wider text-text-muted pt-2">Actions &amp; Utilities</div>
						{#each catalogActions.filter((a) => a.executionModes.includes(selectedPipeline.executionMode)) as a}
							<button type="button" class="w-full text-left px-2 py-1.5 rounded border border-border hover:bg-surface-hover" onclick={() => addNode(a, (a.kind as any) ?? 'action')}>
								<div class="font-medium">{a.label}</div>
								<div class="text-[10px] text-text-muted">{a.pluginSlug} · {a.group}</div>
							</button>
						{/each}
					</div>

					<div class="col-span-6">
						<NodeGraphCanvas
							bind:graph
							{catalogByKey}
							{socketTypes}
							editable={selectedPipeline.locks?.editable ?? true}
							bind:selectedNodeId
							{runStepStatus}
							ariaLabel="Visual Pipeline Node Graph Canvas"
							onMutate={() => (statusMessage = '')}
						/>
					</div>

					<div class="col-span-3 rounded-lg border border-border p-3 text-xs space-y-2">
						<div class="font-semibold uppercase tracking-wider text-text-muted">Node Inspector</div>
						{#if selectedNode}
							<div><strong>ID:</strong> {selectedNode.id}</div>
							<div><strong>Key:</strong> {selectedNode.key}</div>
							{#if selectedNode.locks.lockedEdit}
								<div class="text-amber-400">🔒 Configuration is locked.</div>
							{:else}
								<label class="block">
									<span class="text-text-muted">Label</span>
									<input type="text" bind:value={selectedNode.label} class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface" />
								</label>
								<label class="block">
									<span class="text-text-muted">Config (JSON)</span>
									<textarea
										rows="8"
										class="mt-1 w-full font-mono text-[11px] px-2 py-1 rounded border border-border bg-surface"
										value={JSON.stringify(selectedNode.config, null, 2)}
										onchange={(e) => {
											try {
												selectedNode.config = JSON.parse((e.target as HTMLTextAreaElement).value);
												jsonError = '';
											} catch (err: any) {
												jsonError = err?.message ?? 'Invalid JSON';
											}
										}}
									></textarea>
								</label>
								{#if jsonError}<div class="text-rose-400">{jsonError}</div>{/if}
							{/if}
						{:else}
							<p class="text-text-muted">Select a node on the canvas to inspect or edit its properties.</p>
						{/if}
					</div>
				</div>
			{/if}
		</Card>
	{:else}
		<div class="space-y-4">
			{#each groupedPipelines as [groupName, items]}
				<Card>
					<h3 class="text-sm font-semibold mb-2">{groupName} ({items.length})</h3>
					<div class="divide-y divide-border">
						{#each items as p}
							<div class="py-2 flex items-center justify-between gap-2">
								<div>
									<div class="font-medium text-sm">{p.name}</div>
									<div class="text-xs text-text-muted">{p.slug} · {p.executionMode} · {p.category}</div>
								</div>
								<div class="flex items-center gap-2">
									{#if !p.locks?.deletable}<Badge>System</Badge>{/if}
									{#if p.locks?.disableable}
										<Button variant="secondary" onclick={() => toggleEnabled(p)}>{p.enabled ? 'Disable' : 'Enable'}</Button>
									{:else}
										<Badge>{p.enabled ? 'Enabled' : 'Disabled'}</Badge>
									{/if}
									<Button variant="secondary" onclick={() => openPipeline(p.id)}>Open Editor</Button>
									{#if p.locks?.deletable}
										<Button variant="secondary" onclick={() => deletePipeline(p)}>Delete</Button>
									{/if}
								</div>
							</div>
						{/each}
					</div>
				</Card>
			{/each}
		</div>
	{/if}

	<ImpactGraphModal
		open={pendingPipelineImpact !== null}
		targetType="pipeline"
		targetId={pendingPipelineImpact?.pipeline.id ?? ''}
		targetLabel={pendingPipelineImpact?.pipeline.name ?? ''}
		action={pendingPipelineImpact?.action ?? 'delete'}
		allSites={scope === 'app'}
		apiClient={api}
		onConfirm={confirmPipelineImpact}
		onClose={() => (pendingPipelineImpact = null)}
	/>
</div>
