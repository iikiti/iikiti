import type {
	CatalogEntry,
	GraphEdge,
	GraphNode,
	NodeGraphData,
	SocketDefinition,
	SocketTypeDescriptor,
} from '../../../shared/lib/nodeGraph';
import { snapToGrid } from '../../../shared/lib/nodeGraph';

export const IDENTIFIER_REGEX = /^[A-Za-z][A-Za-z0-9_.-]{0,127}$/;
export const COORD_MIN = -50000;
export const COORD_MAX = 50000;
export const ZOOM_MIN = 0.1;
export const ZOOM_MAX = 4.0;

export interface WorkflowPosition {
	x: number;
	y: number;
}

export interface WorkflowViewport {
	x: number;
	y: number;
	zoom: number;
}

export interface WorkflowFormField {
	name: string;
	type?: string;
	label?: string;
	required?: boolean;
	options?: Record<string, unknown>;
}

export interface WorkflowFormMetadata {
	label?: string;
	description?: string;
	fields: WorkflowFormField[];
}

export interface WorkflowHumanTask {
	assignmentKey?: string;
	roleKey?: string;
	userId?: string | number;
	label?: string;
}

export interface WorkflowVisibility {
	public?: boolean;
	roles?: string[];
	permissions?: string[];
	allowCreator?: boolean;
	allowTaskAssignee?: boolean;
}

export interface WorkflowPlaceMetadata {
	label?: string;
	form?: WorkflowFormMetadata;
	humanTask?: WorkflowHumanTask;
	mfaFactorKey?: string;
	publishingRole?: string;
	liveState?: boolean;
	visibility?: WorkflowVisibility;
	position?: WorkflowPosition;
}

export interface WorkflowPlaceObject {
	id: string;
	metadata?: WorkflowPlaceMetadata;
}

export interface WorkflowTransitionMetadata {
	label?: string;
	automatic?: boolean;
	navigation?: 'forward' | 'back';
	assetOperation?: 'start' | 'complete' | 'fail' | 'skip';
	incrementAttempts?: boolean;
	clearLastError?: boolean;
	setLastError?: boolean;
	actionKey?: string;
	guardKeys?: string[];
}

export interface WorkflowTransition {
	name: string;
	from: string[];
	to: string[];
	metadata?: WorkflowTransitionMetadata;
}

export interface WorkflowDocumentMetadata {
	label?: string;
	policyKey?: string;
	mode?: 'durable' | 'session';
	assetProcessor?: Record<string, unknown>;
	contentPublishing?: boolean;
	viewport?: WorkflowViewport;
}

export interface WorkflowGraphDocument {
	type?: 'workflow';
	places: Array<string | WorkflowPlaceObject>;
	transitions: Array<{
		name: string;
		from: string | string[];
		to: string | string[];
		metadata?: WorkflowTransitionMetadata;
	}>;
	initialPlaces: string | string[];
	finalPlaces: string | string[];
	metadata?: WorkflowDocumentMetadata;
}

export interface WorkflowEditorPlace {
	id: string;
	metadata: WorkflowPlaceMetadata;
	position: WorkflowPosition;
}

export interface WorkflowEditorState {
	places: WorkflowEditorPlace[];
	transitions: WorkflowTransition[];
	initialPlaces: string[];
	finalPlaces: string[];
	metadata: WorkflowDocumentMetadata;
	viewport: WorkflowViewport;
}

export interface WorkflowValidationError {
	code: string;
	message: string;
}

const IN_SOCKET: SocketDefinition = {
	name: 'in',
	label: 'In',
	direction: 'input',
	type: 'workflow.transition',
	accepts: [],
	rejects: [],
	required: false,
	maxConnections: null,
	sensitive: false,
};

const OUT_SOCKET: SocketDefinition = {
	name: 'out',
	label: 'Out',
	direction: 'output',
	type: 'workflow.transition',
	accepts: [],
	rejects: [],
	required: false,
	maxConnections: null,
	sensitive: false,
};

export const WORKFLOW_SOCKET_TYPES: Record<string, SocketTypeDescriptor> = {
	'workflow.transition': {
		key: 'workflow.transition',
		label: 'Transition',
		colorToken: 'sky',
		acceptsFrom: [],
		pluginSlug: 'core',
	},
};

export const WORKFLOW_NODE_CATALOG: CatalogEntry[] = [
	{
		key: 'place.initial',
		label: 'Initial Place',
		kind: 'place',
		pluginSlug: 'core',
		group: 'Places',
		description: 'Starting state where a workflow instance begins.',
		executionModes: ['durable', 'session'],
		inputSockets: [IN_SOCKET],
		outputSockets: [OUT_SOCKET],
		configSchema: {},
	},
	{
		key: 'place.standard',
		label: 'Place',
		kind: 'place',
		pluginSlug: 'core',
		group: 'Places',
		description: 'Standard workflow state.',
		executionModes: ['durable', 'session'],
		inputSockets: [IN_SOCKET],
		outputSockets: [OUT_SOCKET],
		configSchema: {},
	},
	{
		key: 'place.human_task',
		label: 'Human Task',
		kind: 'place',
		pluginSlug: 'core',
		group: 'Places',
		description: 'State that assigns a task to a user, role, or resolver.',
		executionModes: ['durable'],
		inputSockets: [IN_SOCKET],
		outputSockets: [OUT_SOCKET],
		configSchema: {},
	},
	{
		key: 'place.form',
		label: 'Form Step',
		kind: 'place',
		pluginSlug: 'core',
		group: 'Places',
		description: 'State that collects validated form fields.',
		executionModes: ['durable', 'session'],
		inputSockets: [IN_SOCKET],
		outputSockets: [OUT_SOCKET],
		configSchema: {},
	},
	{
		key: 'place.mfa',
		label: 'MFA Factor',
		kind: 'place',
		pluginSlug: 'core',
		group: 'Places',
		description: 'Interactive MFA factor challenge step.',
		executionModes: ['session'],
		inputSockets: [IN_SOCKET],
		outputSockets: [OUT_SOCKET],
		configSchema: {},
	},
	{
		key: 'place.final',
		label: 'Final Place',
		kind: 'place',
		pluginSlug: 'core',
		group: 'Places',
		description: 'Terminal state (no outgoing transitions allowed).',
		executionModes: ['durable', 'session'],
		inputSockets: [IN_SOCKET],
		outputSockets: [],
		configSchema: {},
	},
];

export const WORKFLOW_CATALOG_BY_KEY: Record<string, CatalogEntry> = Object.fromEntries(
	WORKFLOW_NODE_CATALOG.map((entry) => [entry.key, entry]),
);

function clampNumber(value: unknown, min: number, max: number, fallback: number): number {
	const num = typeof value === 'number' ? value : Number(value);
	if (!Number.isFinite(num)) return fallback;
	return Math.min(max, Math.max(min, num));
}

function asStringList(value: string | string[] | undefined): string[] {
	if (typeof value === 'string') return value ? [value] : [];
	if (Array.isArray(value)) {
		return Array.from(new Set(value.filter((v): v is string => typeof v === 'string' && v.length > 0)));
	}
	return [];
}

function isValidPosition(pos: unknown): pos is WorkflowPosition {
	if (!pos || typeof pos !== 'object') return false;
	const p = pos as Record<string, unknown>;
	return typeof p.x === 'number' && Number.isFinite(p.x) && typeof p.y === 'number' && Number.isFinite(p.y);
}

function cloneJson<T>(value: T): T {
	return JSON.parse(JSON.stringify(value));
}

export function computeAutoLayout(
	placeIds: string[],
	transitions: WorkflowTransition[],
	initialPlaces: string[],
	finalPlaces: string[],
): Record<string, WorkflowPosition> {
	const initialSet = new Set(initialPlaces);
	const finalSet = new Set(finalPlaces);
	const adjacency = new Map<string, string[]>();
	for (const id of placeIds) adjacency.set(id, []);
	for (const t of transitions) {
		for (const src of t.from) {
			const list = adjacency.get(src);
			if (!list) continue;
			for (const tgt of t.to) {
				if (!list.includes(tgt)) list.push(tgt);
			}
		}
	}

	const depth = new Map<string, number>();
	const queue: string[] = [];
	for (const id of initialPlaces) {
		if (adjacency.has(id) && !depth.has(id)) {
			depth.set(id, 0);
			queue.push(id);
		}
	}
	if (queue.length === 0 && placeIds.length > 0) {
		depth.set(placeIds[0], 0);
		queue.push(placeIds[0]);
	}

	while (queue.length > 0) {
		const cur = queue.shift()!;
		const curDepth = depth.get(cur) ?? 0;
		for (const next of adjacency.get(cur) ?? []) {
			if (!depth.has(next)) {
				depth.set(next, curDepth + 1);
				queue.push(next);
			}
		}
	}

	let maxNonFinalCol = 0;
	let hasUnreachableNonFinal = false;
	for (const id of placeIds) {
		const d = depth.get(id);
		if (d !== undefined && !finalSet.has(id)) {
			maxNonFinalCol = Math.max(maxNonFinalCol, d);
		} else if (d === undefined && !finalSet.has(id) && !initialSet.has(id)) {
			hasUnreachableNonFinal = true;
		}
	}

	// Place unreachable non-final nodes in their own column before final nodes.
	const columns = new Map<number, string[]>();
	const unreachableCol = maxNonFinalCol + 1;
	const finalCol = hasUnreachableNonFinal ? maxNonFinalCol + 2 : Math.max(1, maxNonFinalCol + 1);
	for (const id of placeIds) {
		let col: number;
		if (initialSet.has(id) && !finalSet.has(id)) {
			col = 0;
		} else if (finalSet.has(id)) {
			col = finalCol;
		} else if (depth.has(id)) {
			col = depth.get(id)!;
		} else {
			col = unreachableCol;
		}
		const bucket = columns.get(col) ?? [];
		bucket.push(id);
		columns.set(col, bucket);
	}

	const positions: Record<string, WorkflowPosition> = Object.create(null);
	for (const [col, ids] of columns.entries()) {
		ids.forEach((id, row) => {
			positions[id] = {
				x: snapToGrid(60 + col * 280),
				y: snapToGrid(60 + row * 150),
			};
		});
	}
	return positions;
}

export function resolvePlacePresetKey(place: WorkflowEditorPlace, initialSet: Set<string>, finalSet: Set<string>): string {
	if (finalSet.has(place.id)) return 'place.final';
	if (place.metadata.mfaFactorKey) return 'place.mfa';
	if (place.metadata.humanTask) return 'place.human_task';
	if (place.metadata.form) return 'place.form';
	if (initialSet.has(place.id)) return 'place.initial';
	return 'place.standard';
}

function headerClassForPreset(presetKey: string): string {
	switch (presetKey) {
		case 'place.initial':
			return 'bg-emerald-900/85';
		case 'place.human_task':
			return 'bg-purple-900/85';
		case 'place.form':
			return 'bg-amber-900/85';
		case 'place.mfa':
			return 'bg-rose-900/85';
		case 'place.final':
			return 'bg-teal-950/90';
		default:
			return 'bg-sky-900/85';
	}
}

export function workflowDocumentToEditorState(doc: WorkflowGraphDocument): WorkflowEditorState {
	const rawPlaces = Array.isArray(doc?.places) ? doc.places : [];
	const initialPlaces = asStringList(doc?.initialPlaces);
	const finalPlaces = asStringList(doc?.finalPlaces);
	const transitions: WorkflowTransition[] = (Array.isArray(doc?.transitions) ? doc.transitions : []).map((t) => ({
		name: String(t.name ?? ''),
		from: asStringList(t.from),
		to: asStringList(t.to),
		metadata: t.metadata && typeof t.metadata === 'object' ? cloneJson(t.metadata) : {},
	}));

	const normalizedPlaces: Array<{ id: string; metadata: WorkflowPlaceMetadata }> = rawPlaces.map((p) => {
		if (typeof p === 'string') {
			return { id: p, metadata: {} };
		}
		return {
			id: String(p.id ?? ''),
			metadata: p.metadata && typeof p.metadata === 'object' ? cloneJson(p.metadata) : {},
		};
	});

	const autoPositions = computeAutoLayout(
		normalizedPlaces.map((p) => p.id),
		transitions,
		initialPlaces,
		finalPlaces,
	);

	const places: WorkflowEditorPlace[] = normalizedPlaces.map((p) => {
		const pos = isValidPosition(p.metadata.position)
			? {
					x: clampNumber(p.metadata.position.x, COORD_MIN, COORD_MAX, 60),
					y: clampNumber(p.metadata.position.y, COORD_MIN, COORD_MAX, 60),
				}
			: autoPositions[p.id] ?? { x: 60, y: 60 };
		return {
			id: p.id,
			metadata: p.metadata,
			position: pos,
		};
	});

	const rawMeta = doc?.metadata && typeof doc.metadata === 'object' ? cloneJson(doc.metadata) : {};
	const rawVp = rawMeta.viewport;
	const viewport: WorkflowViewport =
		rawVp && typeof rawVp === 'object'
			? {
					x: clampNumber(rawVp.x, COORD_MIN, COORD_MAX, 40),
					y: clampNumber(rawVp.y, COORD_MIN, COORD_MAX, 40),
					zoom: clampNumber(rawVp.zoom, ZOOM_MIN, ZOOM_MAX, 1),
				}
			: { x: 40, y: 40, zoom: 1 };

	return {
		places,
		transitions,
		initialPlaces,
		finalPlaces,
		metadata: rawMeta,
		viewport,
	};
}

export function editorStateToCanvasGraph(state: WorkflowEditorState): NodeGraphData {
	const initialSet = new Set(state.initialPlaces);
	const finalSet = new Set(state.finalPlaces);

	const nodes: GraphNode[] = state.places.map((place) => {
		const presetKey = resolvePlacePresetKey(place, initialSet, finalSet);
		const badges: string[] = [];
		if (initialSet.has(place.id)) badges.push('Initial');
		if (finalSet.has(place.id)) badges.push('Final');
		if (place.metadata.humanTask) badges.push('Task');
		if (place.metadata.form) badges.push('Form');
		if (place.metadata.mfaFactorKey) badges.push('MFA');
		if (place.metadata.liveState) badges.push('Live');

		return {
			id: place.id,
			key: presetKey,
			kind: 'place',
			label: place.metadata.label || place.id,
			config: { placeId: place.id },
			position: { x: place.position.x, y: place.position.y },
			locks: {
				lockedDelete: false,
				lockedEdit: false,
				lockedConnections: false,
				lockedPosition: false,
			},
			badges,
			headerClass: headerClassForPreset(presetKey),
		};
	});

	const edges: GraphEdge[] = [];
	for (const transition of state.transitions) {
		const isMulti = transition.from.length > 1 || transition.to.length > 1;
		const baseLabel = transition.metadata?.label || transition.name;
		const label = isMulti ? `${baseLabel} (${transition.from.length}→${transition.to.length})` : baseLabel;
		for (const src of transition.from) {
			for (const tgt of transition.to) {
				edges.push({
					id: `tr:${transition.name}:${src}->${tgt}`,
					sourceNodeId: src,
					sourceSocket: 'out',
					targetNodeId: tgt,
					targetSocket: 'in',
					locked: false,
					label,
					data: { transitionName: transition.name },
				});
			}
		}
	}

	return {
		nodes,
		edges,
		viewport: {
			x: state.viewport.x,
			y: state.viewport.y,
			zoom: state.viewport.zoom,
		},
	};
}

export function editorStateToWorkflowDocument(state: WorkflowEditorState): WorkflowGraphDocument {
	const places: WorkflowPlaceObject[] = state.places.map((place) => {
		const meta: WorkflowPlaceMetadata = cloneJson(place.metadata);
		meta.position = {
			x: Math.round(clampNumber(place.position.x, COORD_MIN, COORD_MAX, 60)),
			y: Math.round(clampNumber(place.position.y, COORD_MIN, COORD_MAX, 60)),
		};
		return {
			id: place.id,
			metadata: meta,
		};
	});

	const transitions = state.transitions.map((t) => {
		const meta = t.metadata && Object.keys(t.metadata).length > 0 ? cloneJson(t.metadata) : undefined;
		const out: {
			name: string;
			from: string[];
			to: string[];
			metadata?: WorkflowTransitionMetadata;
		} = {
			name: t.name,
			from: [...t.from],
			to: [...t.to],
		};
		if (meta) out.metadata = meta;
		return out;
	});

	const metadata: WorkflowDocumentMetadata = cloneJson(state.metadata);
	metadata.viewport = {
		x: Math.round(clampNumber(state.viewport.x, COORD_MIN, COORD_MAX, 40)),
		y: Math.round(clampNumber(state.viewport.y, COORD_MIN, COORD_MAX, 40)),
		zoom: Number(clampNumber(state.viewport.zoom, ZOOM_MIN, ZOOM_MAX, 1).toFixed(2)),
	};

	return {
		type: 'workflow',
		places,
		transitions,
		initialPlaces: [...state.initialPlaces],
		finalPlaces: [...state.finalPlaces],
		metadata,
	};
}

export function generateUniquePlaceId(existingIds: string[], base = 'place'): string {
	const set = new Set(existingIds);
	const clean = base.replace(/[^A-Za-z0-9_.-]/g, '_').replace(/^[^A-Za-z]+/, '') || 'place';
	if (!set.has(clean)) return clean;
	let i = 2;
	while (set.has(`${clean}_${i}`)) i++;
	return `${clean}_${i}`;
}

export function generateUniqueTransitionName(existingNames: string[], base = 'transition'): string {
	const set = new Set(existingNames);
	const clean = base.replace(/[^A-Za-z0-9_.-]/g, '_').replace(/^[^A-Za-z]+/, '') || 'transition';
	if (!set.has(clean)) return clean;
	let i = 2;
	while (set.has(`${clean}_${i}`)) i++;
	return `${clean}_${i}`;
}

export function renamePlaceId(
	state: WorkflowEditorState,
	oldId: string,
	newId: string,
): { ok: true; state: WorkflowEditorState } | { ok: false; error: string } {
	const trimmed = newId.trim();
	if (!IDENTIFIER_REGEX.test(trimmed)) {
		return { ok: false, error: 'Place ID must start with a letter and contain only letters, digits, _, ., or -.' };
	}
	if (trimmed === oldId) return { ok: true, state };
	if (state.places.some((p) => p.id === trimmed)) {
		return { ok: false, error: `Place "${trimmed}" already exists.` };
	}

	return {
		ok: true,
		state: {
			...state,
			places: state.places.map((p) => (p.id === oldId ? { ...p, id: trimmed } : p)),
			initialPlaces: state.initialPlaces.map((id) => (id === oldId ? trimmed : id)),
			finalPlaces: state.finalPlaces.map((id) => (id === oldId ? trimmed : id)),
			transitions: state.transitions.map((t) => ({
				...t,
				from: t.from.map((id) => (id === oldId ? trimmed : id)),
				to: t.to.map((id) => (id === oldId ? trimmed : id)),
			})),
		},
	};
}

export function deletePlace(state: WorkflowEditorState, placeId: string): WorkflowEditorState {
	const transitions: WorkflowTransition[] = [];
	for (const t of state.transitions) {
		const nextFrom = t.from.filter((id) => id !== placeId);
		const nextTo = t.to.filter((id) => id !== placeId);
		if (nextFrom.length > 0 && nextTo.length > 0) {
			transitions.push({ ...t, from: nextFrom, to: nextTo });
		}
	}
	return {
		...state,
		places: state.places.filter((p) => p.id !== placeId),
		initialPlaces: state.initialPlaces.filter((id) => id !== placeId),
		finalPlaces: state.finalPlaces.filter((id) => id !== placeId),
		transitions,
	};
}

export function deleteTransitionWire(
	state: WorkflowEditorState,
	edge: GraphEdge,
): { ok: true; state: WorkflowEditorState } | { ok: false; error: string } {
	const transitionName = typeof edge.data?.transitionName === 'string' ? edge.data.transitionName : null;
	if (!transitionName) {
		return { ok: false, error: 'Unable to resolve transition for selected wire.' };
	}
	const transition = state.transitions.find((t) => t.name === transitionName);
	if (!transition) {
		return { ok: true, state };
	}
	if (transition.from.length > 1 && transition.to.length > 1) {
		return {
			ok: false,
			error: `Transition "${transition.name}" has multiple sources and targets. Edit its From/To places or delete it in the Transition Inspector.`,
		};
	}
	if (transition.from.length > 1 && transition.to.length === 1) {
		const nextFrom = transition.from.filter((id) => id !== edge.sourceNodeId);
		return {
			ok: true,
			state: {
				...state,
				transitions: state.transitions.map((t) => (t.name === transition.name ? { ...t, from: nextFrom } : t)),
			},
		};
	}
	if (transition.from.length === 1 && transition.to.length > 1) {
		const nextTo = transition.to.filter((id) => id !== edge.targetNodeId);
		return {
			ok: true,
			state: {
				...state,
				transitions: state.transitions.map((t) => (t.name === transition.name ? { ...t, to: nextTo } : t)),
			},
		};
	}
	return {
		ok: true,
		state: {
			...state,
			transitions: state.transitions.filter((t) => t.name !== transition.name),
		},
	};
}

export function validateWorkflowDocumentClient(doc: WorkflowGraphDocument): WorkflowValidationError[] {
	const errors: WorkflowValidationError[] = [];
	const places: Array<{ id: string; metadata: WorkflowPlaceMetadata }> = (Array.isArray(doc.places) ? doc.places : []).map(
		(p) => (typeof p === 'string' ? { id: p, metadata: {} } : { id: p.id, metadata: p.metadata ?? {} }),
	);
	const initialPlaces = asStringList(doc.initialPlaces);
	const finalPlaces = asStringList(doc.finalPlaces);
	const transitions = (Array.isArray(doc.transitions) ? doc.transitions : []).map((t) => ({
		name: t.name,
		from: asStringList(t.from),
		to: asStringList(t.to),
		metadata: t.metadata ?? {},
	}));

	if (places.length === 0) {
		errors.push({ code: 'empty_places', message: 'Workflow must define at least one place.' });
		return errors;
	}
	if (initialPlaces.length === 0) {
		errors.push({ code: 'missing_initial', message: 'Workflow must mark at least one initial place.' });
	}
	if (finalPlaces.length === 0) {
		errors.push({ code: 'missing_final', message: 'Workflow must mark at least one final place.' });
	}

	const placeMap = new Map<string, WorkflowPlaceMetadata>();
	for (const p of places) {
		if (!IDENTIFIER_REGEX.test(p.id)) {
			errors.push({ code: 'invalid_place_id', message: `Place ID "${p.id}" is not a valid identifier.` });
		}
		if (placeMap.has(p.id)) {
			errors.push({ code: 'duplicate_place', message: `Duplicate place ID "${p.id}".` });
		}
		placeMap.set(p.id, p.metadata);
	}

	const mode = doc.metadata?.mode ?? 'durable';
	if (mode === 'durable') {
		for (const p of places) {
			if (p.metadata.form && !p.metadata.humanTask) {
				errors.push({
					code: 'durable_form_requires_task',
					message: `Durable form place "${p.id}" must also configure a Human Task assignment.`,
				});
			}
		}
	}

	const seenTransitions = new Set<string>();
	const outgoing = new Set<string>();
	for (const t of transitions) {
		if (!IDENTIFIER_REGEX.test(t.name)) {
			errors.push({ code: 'invalid_transition_name', message: `Transition name "${t.name}" is not a valid identifier.` });
		}
		if (seenTransitions.has(t.name)) {
			errors.push({ code: 'duplicate_transition', message: `Duplicate transition name "${t.name}".` });
		}
		seenTransitions.add(t.name);
		if (t.from.length === 0 || t.to.length === 0) {
			errors.push({ code: 'incomplete_transition', message: `Transition "${t.name}" must have at least one source and target place.` });
		}
		for (const src of t.from) {
			outgoing.add(src);
			const meta = placeMap.get(src);
			if (meta && (meta.humanTask || meta.form || meta.mfaFactorKey) && (t.from.length > 1 || t.metadata.automatic === true)) {
				errors.push({
					code: 'invalid_interactive_transition',
					message: `Transition "${t.name}" cannot consume human, form, or MFA place "${src}" via a join or automatic transition.`,
				});
			}
		}
	}

	for (const fp of finalPlaces) {
		if (outgoing.has(fp)) {
			errors.push({ code: 'final_has_outgoing', message: `Final place "${fp}" cannot have outgoing transitions.` });
		}
	}

	// Mirror WorkflowGraphCompiler: expand multi-source assetProcessor 'start' transitions into OR-branches for reachability/termination.
	const isAssetProcessor = Boolean(doc.metadata?.assetProcessor && typeof doc.metadata.assetProcessor === 'object');
	const effectiveTransitions: Array<{ from: string[]; to: string[] }> = [];
	for (const t of transitions) {
		const op =
			t.metadata.assetOperation ??
			(isAssetProcessor && ['start', 'complete', 'fail', 'skip'].includes(t.name) ? t.name : null);
		if (isAssetProcessor && op === 'start' && t.from.length > 1) {
			for (const src of t.from) {
				effectiveTransitions.push({ from: [src], to: t.to });
			}
		} else {
			effectiveTransitions.push({ from: t.from, to: t.to });
		}
	}

	// Reachability from initialPlaces
	if (initialPlaces.length > 0 && errors.length === 0) {
		const reachable = new Set<string>(initialPlaces);
		let changed = true;
		while (changed) {
			changed = false;
			for (const t of effectiveTransitions) {
				if (t.from.every((s) => reachable.has(s))) {
					for (const tgt of t.to) {
						if (!reachable.has(tgt)) {
							reachable.add(tgt);
							changed = true;
						}
					}
				}
			}
		}
		for (const p of places) {
			if (!reachable.has(p.id)) {
				errors.push({ code: 'unreachable_place', message: `Place "${p.id}" is unreachable from initial places.` });
				break;
			}
		}
	}

	// Termination to finalPlaces
	if (finalPlaces.length > 0 && errors.length === 0) {
		const canReachFinal = new Set<string>(finalPlaces);
		let changed = true;
		while (changed) {
			changed = false;
			for (const t of effectiveTransitions) {
				if (t.to.every((tgt) => canReachFinal.has(tgt))) {
					for (const src of t.from) {
						if (!canReachFinal.has(src)) {
							canReachFinal.add(src);
							changed = true;
						}
					}
				}
			}
		}
		for (const p of places) {
			if (!canReachFinal.has(p.id)) {
				errors.push({ code: 'non_terminating_place', message: `Place "${p.id}" cannot reach a final place.` });
				break;
			}
		}
	}

	return errors;
}
