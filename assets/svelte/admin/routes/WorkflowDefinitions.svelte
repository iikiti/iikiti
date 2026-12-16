<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';
	import { PageHeader, Button, Badge, Card, NodeGraphCanvas } from '../../shared/components';
	import type { CatalogEntry, GraphEdge, GraphNode, NodeGraphData } from '../../shared/lib/nodeGraph';
	import {
		IDENTIFIER_REGEX,
		WORKFLOW_CATALOG_BY_KEY,
		WORKFLOW_NODE_CATALOG,
		WORKFLOW_SOCKET_TYPES,
		computeAutoLayout,
		deletePlace,
		deleteTransitionWire,
		editorStateToCanvasGraph,
		editorStateToWorkflowDocument,
		generateUniquePlaceId,
		generateUniqueTransitionName,
		renamePlaceId,
		validateWorkflowDocumentClient,
		workflowDocumentToEditorState,
		type WorkflowEditorState,
		type WorkflowGraphDocument,
		type WorkflowPlaceMetadata,
		type WorkflowTransition,
		type WorkflowValidationError,
	} from './workflows/workflowGraphAdapter';
	import WorkflowPlaceInspector from './workflows/WorkflowPlaceInspector.svelte';
	import WorkflowTransitionInspector from './workflows/WorkflowTransitionInspector.svelte';

	interface Props {
		api: ApiClient;
		debug?: boolean;
	}

	interface SiteOption {
		id: string | number;
		name: string;
		domain: string;
	}

	interface DefinitionVersion {
		id: string | number;
		version: number;
		policyKey: string | null;
	}

	interface WorkflowDefinition {
		id: string | number;
		key: string;
		name: string;
		ownerType: 'core' | 'site' | 'plugin';
		ownerKey: string;
		currentVersion: number;
		enabled: boolean;
		archived: boolean;
		canEdit: boolean;
		siteIds: Array<string | number>;
		versions: DefinitionVersion[];
		graph?: WorkflowGraphDocument;
	}

	interface WorkflowRecommendation {
		pluginSlug: string;
		key: string;
		title: string;
		description: string;
		kind: string;
		targetWorkflowKey: string | null;
		targetObjectType: string | null;
		status: 'pending' | 'applied' | 'dismissed';
		operations?: Array<Record<string, unknown>>;
		dryRun?: Record<string, unknown> | null;
	}

	let { api }: Props = $props();
	let sites = $state<SiteOption[]>([]);
	let definitions = $state<WorkflowDefinition[]>([]);
	let recommendations = $state<WorkflowRecommendation[]>([]);
	let activeRec = $state<WorkflowRecommendation | null>(null);
	let forkIfShared = $state(true);
	let selectedSiteId = $state('');
	let search = $state('');
	let showAllDefinitions = $state(false);
	let canCreateCore = $state(false);

	// Editor state
	let editorOpen = $state(false);
	let selected = $state<WorkflowDefinition | null>(null);
	let key = $state('');
	let name = $state('');
	let ownerType = $state<'site' | 'core'>('site');
	let executionMode = $state<'durable' | 'session'>('durable');
	let activeTab = $state<'canvas' | 'json'>('canvas');
	let editorState = $state<WorkflowEditorState>(
		workflowDocumentToEditorState({
			type: 'workflow',
			places: [
				{ id: 'start', metadata: { label: 'Start' } },
				{ id: 'complete', metadata: { label: 'Complete' } },
			],
			transitions: [{ name: 'finish', from: 'start', to: 'complete' }],
			initialPlaces: ['start'],
			finalPlaces: ['complete'],
			metadata: { mode: 'durable', policyKey: 'core.site_workflow' },
		}),
	);
	let canvasGraph = $state<NodeGraphData>(editorStateToCanvasGraph(editorState));
	let selectedNodeId = $state<string | null>(null);
	let selectedEdgeId = $state<string | null>(null);
	let graphText = $state('');
	let jsonSyncError = $state('');
	let validationErrors = $state<WorkflowValidationError[]>([]);

	// Catalog
	let policyKeys = $state<string[]>([]);
	let actions = $state<string[]>([]);
	let assignmentResolvers = $state<string[]>([]);
	let mfaFactors = $state<string[]>([]);
	let assetProcessors = $state<string[]>([]);
	let subjectResolvers = $state<string[]>([]);
	let formFieldTypes = $state<string[]>(['text', 'textarea', 'email', 'number', 'choice', 'checkbox']);

	let loading = $state(true);
	let saving = $state(false);
	let error = $state('');
	let message = $state('');

	let isMfaWorkflow = $derived(key === 'mfa_authentication' || editorState.metadata.policyKey === 'core.mfa_proof_gate');
	let editable = $derived(selected === null ? true : selected.canEdit);

	let filteredDefinitions = $derived.by(() => {
		const q = search.trim().toLowerCase();
		if (!q) return definitions;
		return definitions.filter((d) => `${d.name} ${d.key} ${d.ownerType} ${d.ownerKey}`.toLowerCase().includes(q));
	});

	let selectedPlace = $derived(
		selectedNodeId ? editorState.places.find((p) => p.id === selectedNodeId) ?? null : null,
	);

	let selectedTransition = $derived.by((): WorkflowTransition | null => {
		if (!selectedEdgeId) return null;
		const edge = canvasGraph.edges.find((e) => e.id === selectedEdgeId);
		const tName = typeof edge?.data?.transitionName === 'string' ? edge.data.transitionName : null;
		if (!tName) return null;
		return editorState.transitions.find((t) => t.name === tName) ?? null;
	});

	function defaultDocument(): WorkflowGraphDocument {
		return {
			type: 'workflow',
			places: [
				{ id: 'start', metadata: { label: 'Start' } },
				{ id: 'complete', metadata: { label: 'Complete' } },
			],
			transitions: [{ name: 'finish', from: 'start', to: 'complete' }],
			initialPlaces: ['start'],
			finalPlaces: ['complete'],
			metadata: { mode: 'durable', policyKey: 'core.site_workflow' },
		};
	}

	function syncPositionsFromCanvas(): void {
		const posById = new Map<string, { x: number; y: number }>();
		for (const node of canvasGraph.nodes) {
			posById.set(node.id, { x: node.position.x, y: node.position.y });
		}
		editorState = {
			...editorState,
			places: editorState.places.map((p) => ({
				...p,
				position: posById.get(p.id) ?? p.position,
			})),
			viewport: {
				x: canvasGraph.viewport.x,
				y: canvasGraph.viewport.y,
				zoom: canvasGraph.viewport.zoom,
			},
		};
	}

	function applyEditorState(next: WorkflowEditorState): void {
		editorState = next;
		canvasGraph = editorStateToCanvasGraph(next);
		validationErrors = [];
	}

	function loadDocumentIntoEditor(doc: WorkflowGraphDocument): void {
		const next = workflowDocumentToEditorState(doc);
		applyEditorState(next);
		const mfa = key === 'mfa_authentication' || next.metadata.policyKey === 'core.mfa_proof_gate';
		executionMode = mfa || next.metadata.mode === 'session' ? 'session' : 'durable';
		graphText = JSON.stringify(editorStateToWorkflowDocument(next), null, 2);
		selectedNodeId = null;
		selectedEdgeId = null;
		jsonSyncError = '';
		validationErrors = [];
	}

	async function loadSites(): Promise<void> {
		const response = await api.request('/admin/workflows/sites');
		sites = response.sites ?? [];
		canCreateCore = response.canCreateCore ?? false;
		if ('' === selectedSiteId) {
			selectedSiteId = String(response.defaultSiteId ?? sites[0]?.id ?? '');
		}
	}

	async function loadDefinitions(): Promise<void> {
		if ('' === selectedSiteId) {
			definitions = [];
			return;
		}
		const query = showAllDefinitions ? '?all=1' : `?siteId=${encodeURIComponent(selectedSiteId)}`;
		const [defResponse, recResponse] = await Promise.all([
			api.request(`/admin/workflows/definitions${query}`),
			api.request(`/admin/workflows/recommendations?siteId=${encodeURIComponent(selectedSiteId)}`).catch(() => ({ recommendations: [] })),
		]);
		definitions = defResponse.definitions ?? [];
		recommendations = recResponse.recommendations ?? [];
	}

	async function loadCatalog(): Promise<void> {
		const response = await api.request('/admin/workflows/catalog');
		policyKeys = response.policies ?? [];
		actions = response.actions ?? [];
		assignmentResolvers = response.assignmentResolvers ?? [];
		mfaFactors = response.mfaFactors ?? [];
		assetProcessors = response.assetProcessors ?? [];
		subjectResolvers = response.subjectResolvers ?? [];
		if (Array.isArray(response.formFieldTypes) && response.formFieldTypes.length > 0) {
			formFieldTypes = response.formFieldTypes;
		}
	}

	async function load(): Promise<void> {
		loading = true;
		error = '';
		try {
			await loadSites();
			await Promise.all([loadDefinitions(), loadCatalog()]);
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to load workflow definitions.';
		} finally {
			loading = false;
		}
	}

	async function openDefinition(definition: WorkflowDefinition): Promise<void> {
		error = '';
		message = '';
		try {
			const scope = showAllDefinitions ? '?siteId=' : `?siteId=${encodeURIComponent(selectedSiteId)}`;
			const response: WorkflowDefinition = await api.request(`/admin/workflows/definitions/${definition.id}${scope}`);
			selected = response;
			key = response.key;
			name = response.name;
			ownerType = response.ownerType === 'core' ? 'core' : 'site';
			activeTab = 'canvas';
			loadDocumentIntoEditor(response.graph ?? defaultDocument());
			if (key === 'mfa_authentication') {
				executionMode = 'session';
			}
			editorOpen = true;
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to load the selected definition.';
		}
	}

	function newDefinition(): void {
		selected = null;
		key = '';
		name = '';
		ownerType = 'site';
		executionMode = 'durable';
		activeTab = 'canvas';
		error = '';
		message = '';
		loadDocumentIntoEditor(defaultDocument());
		editorOpen = true;
	}

	function closeEditor(): void {
		editorOpen = false;
		selected = null;
		selectedNodeId = null;
		selectedEdgeId = null;
		validationErrors = [];
		jsonSyncError = '';
	}

	function switchTab(target: 'canvas' | 'json'): void {
		if (target === activeTab) return;
		jsonSyncError = '';
		if (target === 'json') {
			syncPositionsFromCanvas();
			const doc = editorStateToWorkflowDocument({
				...editorState,
				metadata: {
					...editorState.metadata,
					mode: isMfaWorkflow ? 'session' : executionMode,
					...(isMfaWorkflow ? { policyKey: 'core.mfa_proof_gate' } : {}),
				},
			});
			graphText = JSON.stringify(doc, null, 2);
			activeTab = 'json';
			return;
		}
		// JSON -> Canvas: parse & validate structure; block switch if invalid
		try {
			const parsed = JSON.parse(graphText);
			if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed) || !Array.isArray(parsed.places) || !Array.isArray(parsed.transitions)) {
				jsonSyncError = 'Graph JSON must be an object with "places" and "transitions" arrays.';
				return;
			}
			const seenPlaceIds = new Set<string>();
			for (const p of parsed.places) {
				const pid = typeof p === 'string' ? p : typeof p?.id === 'string' ? p.id : '';
				if (!pid || seenPlaceIds.has(pid)) {
					jsonSyncError = pid ? `Duplicate place ID "${pid}" in JSON.` : 'Every place must have a non-empty string ID.';
					return;
				}
				seenPlaceIds.add(pid);
			}
			const seenTransitionNames = new Set<string>();
			for (const t of parsed.transitions) {
				const tname = typeof t?.name === 'string' ? t.name : '';
				if (!tname || seenTransitionNames.has(tname)) {
					jsonSyncError = tname ? `Duplicate transition name "${tname}" in JSON.` : 'Every transition must have a non-empty string name.';
					return;
				}
				seenTransitionNames.add(tname);
			}
			loadDocumentIntoEditor(parsed as WorkflowGraphDocument);
			activeTab = 'canvas';
		} catch (e: any) {
			jsonSyncError = e?.message ? `Invalid JSON: ${e.message}` : 'Graph JSON is invalid.';
		}
	}

	function addPlacePreset(entry: CatalogEntry): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		const baseMap: Record<string, string> = {
			'place.initial': 'start',
			'place.standard': 'step',
			'place.human_task': 'review',
			'place.form': 'form_step',
			'place.mfa': 'mfa_step',
			'place.final': 'complete',
		};
		const id = generateUniquePlaceId(
			editorState.places.map((p) => p.id),
			baseMap[entry.key] ?? 'place',
		);
		const meta: WorkflowPlaceMetadata = { label: entry.label };
		if (entry.key === 'place.human_task') {
			meta.humanTask =
				assignmentResolvers.length > 0
					? { assignmentKey: assignmentResolvers[0], label: entry.label }
					: { roleKey: 'ROLE_SITE_MANAGER', label: entry.label };
		} else if (entry.key === 'place.form') {
			meta.form = { fields: [] };
			const effectiveMode = isMfaWorkflow ? 'session' : executionMode;
			if (effectiveMode === 'durable') {
				meta.humanTask =
					assignmentResolvers.length > 0
						? { assignmentKey: assignmentResolvers[0], label: entry.label }
						: { roleKey: 'ROLE_SITE_MANAGER', label: entry.label };
			}
		} else if (entry.key === 'place.mfa' && mfaFactors.length > 0) {
			meta.mfaFactorKey = mfaFactors[0];
		}

		const nextPos = {
			x: 80 + editorState.places.length * 40,
			y: 80 + editorState.places.length * 30,
		};
		const nextState: WorkflowEditorState = {
			...editorState,
			places: [...editorState.places, { id, metadata: meta, position: nextPos }],
			initialPlaces: entry.key === 'place.initial' ? [...editorState.initialPlaces, id] : editorState.initialPlaces,
			finalPlaces: entry.key === 'place.final' ? [...editorState.finalPlaces, id] : editorState.finalPlaces,
		};
		applyEditorState(nextState);
		selectedNodeId = id;
		selectedEdgeId = null;
		message = '';
	}

	function handleEdgeCreate(edge: GraphEdge): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		const tName = generateUniqueTransitionName(
			editorState.transitions.map((t) => t.name),
			`${edge.sourceNodeId}_to_${edge.targetNodeId}`,
		);
		const nextTransition: WorkflowTransition = {
			name: tName,
			from: [edge.sourceNodeId],
			to: [edge.targetNodeId],
			metadata: {},
		};
		const nextState: WorkflowEditorState = {
			...editorState,
			transitions: [...editorState.transitions, nextTransition],
		};
		applyEditorState(nextState);
		selectedNodeId = null;
		selectedEdgeId = `tr:${tName}:${edge.sourceNodeId}->${edge.targetNodeId}`;
		message = '';
	}

	function handleEdgeDelete(edge: GraphEdge): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		const res = deleteTransitionWire(editorState, edge);
		if (!res.ok) {
			error = res.error;
			return;
		}
		error = '';
		applyEditorState(res.state);
		selectedEdgeId = null;
		message = '';
	}

	function handleNodeDelete(node: GraphNode): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		applyEditorState(deletePlace(editorState, node.id));
		if (selectedNodeId === node.id) selectedNodeId = null;
		selectedEdgeId = null;
		message = '';
	}

	function runAutoLayout(): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		const positions = computeAutoLayout(
			editorState.places.map((p) => p.id),
			editorState.transitions,
			editorState.initialPlaces,
			editorState.finalPlaces,
		);
		applyEditorState({
			...editorState,
			places: editorState.places.map((p) => ({
				...p,
				position: positions[p.id] ?? p.position,
			})),
			viewport: { x: 40, y: 40, zoom: 1 },
		});
		message = '';
	}

	function handlePlaceRename(oldId: string, newId: string): string | null {
		if (!editable) return 'Read-only workflow.';
		syncPositionsFromCanvas();
		const res = renamePlaceId(editorState, oldId, newId);
		if (!res.ok) return res.error;
		applyEditorState(res.state);
		selectedNodeId = newId;
		return null;
	}

	function handlePlaceToggleInitial(placeId: string, checked: boolean): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		const next = checked
			? Array.from(new Set([...editorState.initialPlaces, placeId]))
			: editorState.initialPlaces.filter((id) => id !== placeId);
		applyEditorState({ ...editorState, initialPlaces: next });
	}

	function handlePlaceToggleFinal(placeId: string, checked: boolean): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		const next = checked
			? Array.from(new Set([...editorState.finalPlaces, placeId]))
			: editorState.finalPlaces.filter((id) => id !== placeId);
		applyEditorState({ ...editorState, finalPlaces: next });
	}

	function handlePlaceUpdateMetadata(placeId: string, nextMeta: WorkflowPlaceMetadata): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		applyEditorState({
			...editorState,
			places: editorState.places.map((p) => (p.id === placeId ? { ...p, metadata: nextMeta } : p)),
		});
	}

	function handleTransitionRename(oldName: string, newName: string): string | null {
		if (!editable) return 'Read-only workflow.';
		if (!IDENTIFIER_REGEX.test(newName)) {
			return 'Transition name must start with a letter and contain only letters, digits, _, ., or -.';
		}
		if (newName === oldName) return null;
		if (editorState.transitions.some((t) => t.name === newName)) {
			return `Transition "${newName}" already exists.`;
		}
		syncPositionsFromCanvas();
		const nextTransitions = editorState.transitions.map((t) => (t.name === oldName ? { ...t, name: newName } : t));
		applyEditorState({ ...editorState, transitions: nextTransitions });
		const updated = nextTransitions.find((t) => t.name === newName);
		if (updated && updated.from[0] && updated.to[0]) {
			selectedEdgeId = `tr:${newName}:${updated.from[0]}->${updated.to[0]}`;
		}
		return null;
	}

	function handleTransitionUpdate(nameToUpdate: string, nextTransition: WorkflowTransition): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		applyEditorState({
			...editorState,
			transitions: editorState.transitions.map((t) => (t.name === nameToUpdate ? nextTransition : t)),
		});
		if (nextTransition.from[0] && nextTransition.to[0]) {
			selectedEdgeId = `tr:${nextTransition.name}:${nextTransition.from[0]}->${nextTransition.to[0]}`;
		}
	}

	function handleTransitionDelete(nameToDelete: string): void {
		if (!editable) return;
		syncPositionsFromCanvas();
		applyEditorState({
			...editorState,
			transitions: editorState.transitions.filter((t) => t.name !== nameToDelete),
		});
		selectedEdgeId = null;
	}

	async function save(): Promise<void> {
		if (!editable) return;
		error = '';
		message = '';
		validationErrors = [];

		let graph: WorkflowGraphDocument;
		if (activeTab === 'json') {
			try {
				const parsed = JSON.parse(graphText);
				if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
					error = 'Graph JSON must be an object.';
					return;
				}
				graph = parsed as WorkflowGraphDocument;
			} catch {
				error = 'Graph JSON is invalid.';
				return;
			}
			const metadata = (graph.metadata && typeof graph.metadata === 'object' ? { ...graph.metadata } : {}) as Record<string, unknown>;
			if (isMfaWorkflow || metadata.policyKey === 'core.mfa_proof_gate') {
				metadata.mode = 'session';
				metadata.policyKey = 'core.mfa_proof_gate';
				executionMode = 'session';
			} else if (metadata.mode === 'durable' || metadata.mode === 'session') {
				executionMode = metadata.mode;
			} else {
				metadata.mode = executionMode;
			}
			graph.metadata = metadata;
			graphText = JSON.stringify(graph, null, 2);
		} else {
			syncPositionsFromCanvas();
			const nextMeta = {
				...editorState.metadata,
				mode: isMfaWorkflow ? ('session' as const) : executionMode,
				...(isMfaWorkflow ? { policyKey: 'core.mfa_proof_gate' } : {}),
			};
			graph = editorStateToWorkflowDocument({ ...editorState, metadata: nextMeta });
			const clientErrors = validateWorkflowDocumentClient(graph);
			if (clientErrors.length > 0) {
				validationErrors = clientErrors;
				return;
			}
			graphText = JSON.stringify(graph, null, 2);
		}

		saving = true;
		try {
			if (selected) {
				const response = await api.request(`/admin/workflows/definitions/${selected.id}`, {
					method: 'PUT',
					body: JSON.stringify({ siteId: selectedSiteId, name, graph }),
				});
				selected = { ...selected, name, currentVersion: response.version.version };
				message = `Saved version ${response.version.version}.`;
			} else {
				const payload: Record<string, unknown> = { ownerType, key, name, graph, siteId: selectedSiteId };
				if ('core' === ownerType) {
					payload.siteIds = [selectedSiteId];
				}
				const response = await api.request('/admin/workflows/definitions', { method: 'POST', body: JSON.stringify(payload) });
				selected = response;
				message = `Created ${response.key} version ${response.currentVersion}.`;
			}
			await loadDefinitions();
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to save workflow definition.';
		} finally {
			saving = false;
		}
	}

	async function assignToSite(definition: WorkflowDefinition): Promise<void> {
		error = '';
		try {
			await api.request(`/admin/workflows/definitions/${definition.id}/assignments/${encodeURIComponent(selectedSiteId)}`, { method: 'POST' });
			message = 'Workflow assigned to this site.';
			await loadDefinitions();
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to assign workflow.';
		}
	}

	async function forkDefinition(definition: WorkflowDefinition): Promise<void> {
		error = '';
		try {
			const forkKey = `site.${selectedSiteId}.${definition.key}`.replaceAll('/', '.');
			const response = await api.request(`/admin/workflows/definitions/${definition.id}/fork`, {
				method: 'POST',
				body: JSON.stringify({ siteId: selectedSiteId, key: forkKey, name: `${definition.name} (site copy)` }),
			});
			await loadDefinitions();
			await openDefinition(response);
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to fork workflow.';
		}
	}

	async function applyRecommendation(rec: WorkflowRecommendation): Promise<void> {
		if (!selectedSiteId) return;
		error = '';
		message = '';
		try {
			await api.request(`/admin/workflows/recommendations/${encodeURIComponent(rec.pluginSlug)}/${encodeURIComponent(rec.key)}/apply`, {
				method: 'POST',
				body: JSON.stringify({ siteId: Number(selectedSiteId), forkIfShared }),
			});
			activeRec = null;
			message = `Applied recommendation "${rec.title}".`;
			await loadDefinitions();
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to apply recommendation.';
		}
	}

	async function dismissRecommendation(rec: WorkflowRecommendation): Promise<void> {
		if (!selectedSiteId) return;
		error = '';
		message = '';
		try {
			await api.request(`/admin/workflows/recommendations/${encodeURIComponent(rec.pluginSlug)}/${encodeURIComponent(rec.key)}/dismiss`, {
				method: 'POST',
				body: JSON.stringify({ siteId: Number(selectedSiteId) }),
			});
			activeRec = null;
			message = `Dismissed recommendation "${rec.title}".`;
			await loadDefinitions();
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to dismiss recommendation.';
		}
	}

	onMount(() => {
		void load();
	});
</script>

<div class="space-y-4">
	<PageHeader
		title="Workflow definitions"
		description="Visual node-graph studio for versioned Symfony Workflow definitions, human tasks, interactive forms, and content publishing."
	/>

	<div class="flex flex-wrap items-center justify-between gap-2">
		<div class="flex flex-wrap items-center gap-2">
			<label class="text-xs text-text-muted" for="workflow-site">Site</label>
			<select
				id="workflow-site"
				class="px-2.5 py-1.5 text-sm rounded border border-border bg-surface"
				bind:value={selectedSiteId}
				onchange={() => { closeEditor(); void loadDefinitions(); }}
			>
				{#each sites as site (site.id)}
					<option value={String(site.id)}>{site.name} ({site.domain})</option>
				{/each}
			</select>
			{#if canCreateCore}
				<label class="flex items-center gap-1.5 text-xs text-text-muted ml-2">
					<input type="checkbox" bind:checked={showAllDefinitions} onchange={() => { closeEditor(); void loadDefinitions(); }} />
					All definitions
				</label>
			{/if}
		</div>
		<div class="flex items-center gap-2">
			{#if !editorOpen}
				<input type="search" bind:value={search} placeholder="Filter workflows…" class="px-3 py-1.5 text-sm rounded border border-border bg-surface" />
			{/if}
			<Button variant="secondary" onclick={load}>Refresh</Button>
			<Button variant="primary" onclick={newDefinition}>+ New Workflow</Button>
		</div>
	</div>

	{#if error}
		<div class="rounded border border-rose-500/40 bg-rose-950/30 px-4 py-3 text-xs text-rose-200">{error}</div>
	{/if}
	{#if message}
		<div class="rounded border border-emerald-500/40 bg-emerald-950/30 px-4 py-3 text-xs text-emerald-200">{message}</div>
	{/if}

	{#if !editorOpen && recommendations.some((r) => r.status === 'pending')}
		<div class="rounded-lg border border-warning/40 bg-warning/5 p-4">
			<div class="flex flex-wrap items-center justify-between gap-2">
				<div>
					<h2 class="text-sm font-semibold text-text">Plugin workflow recommendations</h2>
					<p class="text-xs text-text-muted">Installed plugins suggest workflow or policy updates for this site.</p>
				</div>
			</div>
			<ul class="mt-3 space-y-2">
				{#each recommendations.filter((r) => r.status === 'pending') as rec (`${rec.pluginSlug}:${rec.key}`)}
					<li class="flex flex-wrap items-center justify-between gap-3 rounded border border-border bg-surface p-3">
						<div>
							<div class="text-sm font-medium text-text">{rec.title} <span class="text-xs text-text-muted">({rec.pluginSlug})</span></div>
							<div class="text-xs text-text-muted">{rec.description}</div>
						</div>
						<div class="flex items-center gap-2">
							<Button variant="primary" onclick={() => (activeRec = rec)}>Review &amp; apply</Button>
							<Button variant="secondary" onclick={() => void dismissRecommendation(rec)}>Dismiss</Button>
						</div>
					</li>
				{/each}
			</ul>
		</div>
	{/if}

	{#if activeRec}
		<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
			<div class="w-full max-w-2xl rounded-lg border border-border bg-surface p-5 shadow-xl">
				<h2 class="text-lg font-semibold text-text">{activeRec.title}</h2>
				<p class="mt-1 text-sm text-text-muted">{activeRec.description}</p>
				<pre class="mt-3 max-h-64 overflow-auto rounded border border-border bg-surface-muted p-3 text-xs">{JSON.stringify(activeRec.dryRun ?? activeRec.operations ?? {}, null, 2)}</pre>
				<label class="mt-3 flex items-center gap-2 text-sm text-text">
					<input type="checkbox" bind:checked={forkIfShared} />
					Fork shared core/plugin workflow for this site before patching
				</label>
				<div class="mt-4 flex justify-end gap-2">
					<Button variant="secondary" onclick={() => (activeRec = null)}>Cancel</Button>
					<Button variant="primary" onclick={() => activeRec && void applyRecommendation(activeRec)}>Apply recommendation</Button>
				</div>
			</div>
		</div>
	{/if}

	{#if loading}
		<div class="text-sm text-text-muted">Loading workflows…</div>
	{:else if editorOpen}
		<Card>
			<div class="flex flex-wrap items-center justify-between gap-2 mb-3">
				<div class="flex flex-wrap items-center gap-2">
					<Button variant="secondary" onclick={closeEditor}>← Back</Button>
					<h2 class="text-lg font-semibold">{selected ? selected.name : 'New Workflow'}</h2>
					{#if selected}
						<Badge>v{selected.currentVersion}</Badge>
						<Badge>{selected.ownerType}</Badge>
						{#if !selected.canEdit}<Badge>Read-only</Badge>{/if}
					{/if}
				</div>
				<div class="flex flex-wrap items-center gap-2">
					<Button variant={activeTab === 'canvas' ? 'primary' : 'secondary'} onclick={() => switchTab('canvas')}>Canvas</Button>
					<Button variant={activeTab === 'json' ? 'primary' : 'secondary'} onclick={() => switchTab('json')}>JSON</Button>
					{#if activeTab === 'canvas' && editable}
						<Button variant="secondary" onclick={runAutoLayout}>Auto-Layout</Button>
					{/if}
					{#if selected && !selected.canEdit && selected.ownerType !== 'site'}
						<Button variant="primary" onclick={() => selected && void forkDefinition(selected)}>Fork to this site</Button>
					{/if}
					<Button variant="primary" onclick={() => void save()} disabled={!editable || saving || !key.trim() || !name.trim()}>
						{saving ? 'Saving…' : 'Save version'}
					</Button>
				</div>
			</div>

			<!-- Workflow Metadata Bar -->
			<div class="grid grid-cols-2 md:grid-cols-5 gap-2 mb-3 pb-3 border-b border-border text-xs">
				<label class="block">
					<span class="text-text-muted">Key</span>
					<input type="text" class="mt-1 w-full font-mono px-2 py-1 rounded border border-border bg-surface" bind:value={key} disabled={selected !== null} placeholder="approval.review" />
				</label>
				<label class="block">
					<span class="text-text-muted">Name</span>
					<input type="text" class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface" bind:value={name} disabled={!editable} placeholder="Approval" />
				</label>
				{#if !selected && canCreateCore}
					<label class="block">
						<span class="text-text-muted">Ownership</span>
						<select class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface" bind:value={ownerType}>
							<option value="site">This site</option>
							<option value="core">Core / shared</option>
						</select>
					</label>
				{/if}
				<label class="block">
					<span class="text-text-muted">Execution Mode</span>
					<select
						class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface"
						value={isMfaWorkflow ? 'session' : executionMode}
						disabled={!editable || isMfaWorkflow}
						onchange={(e) => {
							executionMode = (e.target as HTMLSelectElement).value === 'session' ? 'session' : 'durable';
						}}
					>
						<option value="durable">Durable workflow / tasks</option>
						<option value="session">Interactive session flow</option>
					</select>
				</label>
				<label class="block">
					<span class="text-text-muted">Policy Key</span>
					<select
						class="mt-1 w-full px-2 py-1 rounded border border-border bg-surface"
						value={isMfaWorkflow ? 'core.mfa_proof_gate' : (editorState.metadata.policyKey ?? '')}
						disabled={!editable || isMfaWorkflow}
						onchange={(e) => {
							const v = (e.target as HTMLSelectElement).value;
							syncPositionsFromCanvas();
							const nextMeta = { ...editorState.metadata };
							if (v) nextMeta.policyKey = v;
							else delete nextMeta.policyKey;
							editorState = { ...editorState, metadata: nextMeta };
							if (activeTab === 'json') {
								try {
									const parsed = JSON.parse(graphText);
									if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
										const m = (parsed.metadata && typeof parsed.metadata === 'object' ? { ...parsed.metadata } : {}) as Record<string, unknown>;
										if (v) m.policyKey = v;
										else delete m.policyKey;
										parsed.metadata = m;
										graphText = JSON.stringify(parsed, null, 2);
									}
								} catch {
									// Ignore invalid JSON while editing in JSON tab
								}
							}
						}}
					>
						<option value="">None</option>
						{#if editorState.metadata.policyKey && !policyKeys.includes(editorState.metadata.policyKey)}
							<option value={editorState.metadata.policyKey}>{editorState.metadata.policyKey} (unregistered)</option>
						{/if}
						{#each policyKeys as pk}
							<option value={pk}>{pk}</option>
						{/each}
					</select>
				</label>
			</div>

			{#if validationErrors.length > 0}
				<div class="mb-3 rounded border border-rose-500/40 bg-rose-950/30 p-3 text-xs text-rose-200 space-y-1">
					{#each validationErrors as err}
						<div><strong>{err.code}:</strong> {err.message}</div>
					{/each}
				</div>
			{/if}

			{#if jsonSyncError}
				<div class="mb-3 rounded border border-rose-500/40 bg-rose-950/30 p-3 text-xs text-rose-200">{jsonSyncError}</div>
			{/if}

			{#if activeTab === 'json'}
				<div class="space-y-3">
					<textarea
						class="w-full min-h-[34rem] font-mono text-xs p-3 rounded border border-border bg-surface"
						bind:value={graphText}
						disabled={!editable}
						spellcheck="false"
					></textarea>
					<div class="grid gap-3 text-xs text-text-muted sm:grid-cols-3">
						<div><strong class="text-text">Policies</strong><p class="mt-1">{policyKeys.join(', ') || 'None registered'}</p></div>
						<div><strong class="text-text">Actions</strong><p class="mt-1">{actions.join(', ') || 'None registered'}</p></div>
						<div><strong class="text-text">Assignment resolvers</strong><p class="mt-1">{assignmentResolvers.join(', ') || 'None registered'}</p></div>
						<div><strong class="text-text">Subject resolvers</strong><p class="mt-1">{subjectResolvers.join(', ') || 'None registered'}</p></div>
						<div><strong class="text-text">MFA factors</strong><p class="mt-1">{mfaFactors.join(', ') || 'None registered'}</p></div>
						<div><strong class="text-text">Asset processors</strong><p class="mt-1">{assetProcessors.join(', ') || 'None registered'}</p></div>
					</div>
				</div>
			{:else}
				<div class="grid grid-cols-12 gap-3">
					<!-- Left Palette (3 cols) -->
					<div class="col-span-3 max-h-[640px] overflow-y-auto space-y-2 pr-1 text-xs">
						<div class="font-semibold uppercase tracking-wider text-text-muted">Place Presets</div>
						{#each WORKFLOW_NODE_CATALOG.filter((entry) => entry.executionModes.includes(isMfaWorkflow ? 'session' : executionMode)) as entry}
							<button
								type="button"
								class="w-full text-left px-2 py-1.5 rounded border border-border hover:bg-surface-hover disabled:opacity-50"
								disabled={!editable}
								onclick={() => addPlacePreset(entry)}
							>
								<div class="font-medium">{entry.label}</div>
								<div class="text-[10px] text-text-muted">{entry.description}</div>
							</button>
						{/each}
						<div class="pt-3 border-t border-border text-[11px] text-text-muted space-y-1">
							<div class="font-semibold uppercase tracking-wider">Tips</div>
							<p>Drag from an <strong>Out</strong> socket to an <strong>In</strong> socket to create a transition.</p>
							<p>Click any place or transition wire to inspect and configure it.</p>
						</div>
					</div>

					<!-- Center Canvas (6 cols) -->
					<div class="col-span-6">
						<NodeGraphCanvas
							bind:graph={canvasGraph}
							catalogByKey={WORKFLOW_CATALOG_BY_KEY}
							socketTypes={WORKFLOW_SOCKET_TYPES}
							{editable}
							bind:selectedNodeId
							bind:selectedEdgeId
							allowCycles={true}
							allowSelfLoops={true}
							allowMultipleEdgesBetweenSameSockets={true}
							ariaLabel="Visual Workflow Node Graph Canvas"
							onMutate={() => (message = '')}
							onEdgeCreate={handleEdgeCreate}
							onEdgeDelete={handleEdgeDelete}
							onNodeDelete={handleNodeDelete}
						/>
					</div>

					<!-- Right Inspector (3 cols) -->
					<div class="col-span-3 max-h-[640px] overflow-y-auto rounded-lg border border-border p-3">
						{#if selectedPlace}
							<WorkflowPlaceInspector
								place={selectedPlace}
								isInitial={editorState.initialPlaces.includes(selectedPlace.id)}
								isFinal={editorState.finalPlaces.includes(selectedPlace.id)}
								hasOutgoingTransitions={editorState.transitions.some((t) => t.from.includes(selectedPlace.id))}
								{editable}
								executionMode={isMfaWorkflow ? 'session' : executionMode}
								{assignmentResolvers}
								{mfaFactors}
								{formFieldTypes}
								onRename={(newId) => handlePlaceRename(selectedPlace.id, newId)}
								onToggleInitial={(checked) => handlePlaceToggleInitial(selectedPlace.id, checked)}
								onToggleFinal={(checked) => handlePlaceToggleFinal(selectedPlace.id, checked)}
								onUpdateMetadata={(nextMeta) => handlePlaceUpdateMetadata(selectedPlace.id, nextMeta)}
								onDelete={() => {
									if (!editable) return;
									syncPositionsFromCanvas();
									applyEditorState(deletePlace(editorState, selectedPlace.id));
									selectedNodeId = null;
								}}
							/>
						{:else if selectedTransition}
							<WorkflowTransitionInspector
								transition={selectedTransition}
								allPlaceIds={editorState.places.map((p) => p.id)}
								finalPlaces={editorState.finalPlaces}
								{editable}
								{actions}
								{policyKeys}
								isAssetProcessor={Boolean(editorState.metadata.assetProcessor)}
								onRename={(newName) => handleTransitionRename(selectedTransition.name, newName)}
								onUpdate={(next) => handleTransitionUpdate(selectedTransition.name, next)}
								onDelete={() => handleTransitionDelete(selectedTransition.name)}
							/>
						{:else}
							<div class="space-y-2 text-xs">
								<div class="font-semibold uppercase tracking-wider text-text-muted">Workflow Inspector</div>
								<p class="text-text-muted">Select a place or transition wire on the canvas to inspect or edit its properties.</p>
								<div class="pt-2 border-t border-border space-y-1 text-[11px] text-text-muted">
									<div><strong>Places:</strong> {editorState.places.length}</div>
									<div><strong>Transitions:</strong> {editorState.transitions.length}</div>
									<div><strong>Initial:</strong> {editorState.initialPlaces.join(', ') || 'None'}</div>
									<div><strong>Final:</strong> {editorState.finalPlaces.join(', ') || 'None'}</div>
									{#if editorState.metadata.assetProcessor}
										<div><strong>Asset Processor:</strong> {String(editorState.metadata.assetProcessor.processorKey ?? 'configured')}</div>
									{/if}
								</div>
								<label class="flex items-center gap-1.5 pt-2">
									<input
										type="checkbox"
										checked={Boolean(editorState.metadata.contentPublishing)}
										disabled={!editable}
										onchange={(e) => {
											if (!editable) return;
											syncPositionsFromCanvas();
											const nextMeta = { ...editorState.metadata };
											if ((e.target as HTMLInputElement).checked) nextMeta.contentPublishing = true;
											else delete nextMeta.contentPublishing;
											editorState = { ...editorState, metadata: nextMeta };
										}}
									/>
									<span>Content publishing workflow</span>
								</label>
							</div>
						{/if}
					</div>
				</div>
			{/if}
		</Card>
	{:else}
		<Card>
			{#if filteredDefinitions.length === 0}
				<p class="text-sm text-text-muted">No workflow definitions match the current site or filter.</p>
			{:else}
				<div class="divide-y divide-border">
					{#each filteredDefinitions as definition (definition.id)}
						<div class="py-2.5 flex flex-wrap items-center justify-between gap-2">
							<div>
								<div class="font-medium text-sm text-text">{definition.name}</div>
								<div class="text-xs font-mono text-text-muted">{definition.ownerType}:{definition.ownerKey} / {definition.key} · v{definition.currentVersion}</div>
							</div>
							<div class="flex flex-wrap items-center gap-2">
								<Badge>{definition.enabled ? 'Enabled' : 'Disabled'}</Badge>
								{#if !definition.canEdit && !definition.siteIds.some((id) => String(id) === selectedSiteId)}
									<Button variant="secondary" onclick={() => void assignToSite(definition)}>Assign to this site</Button>
								{:else if !definition.canEdit && definition.ownerType !== 'site'}
									<Button variant="secondary" onclick={() => void forkDefinition(definition)}>Fork to this site</Button>
								{/if}
								<Button variant="secondary" onclick={() => void openDefinition(definition)}>Open Editor</Button>
							</div>
						</div>
					{/each}
				</div>
			{/if}
		</Card>
	{/if}
</div>
