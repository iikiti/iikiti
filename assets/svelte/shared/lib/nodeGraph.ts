export interface SocketDefinition {
	name: string;
	label: string;
	direction: 'input' | 'output';
	type: string;
	accepts: string[];
	rejects: string[];
	required: boolean;
	maxConnections: number | null;
	sensitive: boolean;
}

export interface SocketTypeDescriptor {
	key: string;
	label: string;
	colorToken: string;
	acceptsFrom: string[];
	pluginSlug: string;
}

export interface NodeLocks {
	lockedDelete: boolean;
	lockedEdit: boolean;
	lockedConnections: boolean;
	lockedPosition: boolean;
}

export interface GraphNode {
	id: string;
	key: string;
	kind: string;
	label: string;
	config: Record<string, unknown>;
	position: { x: number; y: number };
	locks: NodeLocks;
	badges?: string[];
	headerClass?: string;
}

export interface GraphEdge {
	id: string;
	sourceNodeId: string;
	sourceSocket: string;
	targetNodeId: string;
	targetSocket: string;
	locked: boolean;
	label?: string;
	data?: Record<string, unknown>;
}

export interface PipelineGraphData {
	nodes: GraphNode[];
	edges: GraphEdge[];
	viewport: { x: number; y: number; zoom: number };
}

export type NodeGraphData = PipelineGraphData;

export interface CatalogEntry {
	key: string;
	label: string;
	kind?: string;
	pluginSlug: string;
	group: string;
	description: string;
	executionModes: string[];
	inputSockets?: SocketDefinition[];
	outputSockets: SocketDefinition[];
	configSchema: Record<string, unknown>;
}

export function isSocketCompatible(
	source: SocketDefinition,
	target: SocketDefinition,
	socketTypes: Record<string, SocketTypeDescriptor>,
): { ok: boolean; reason?: string } {
	if (source.direction !== 'output' || target.direction !== 'input') {
		return { ok: false, reason: 'Must connect output socket to input socket.' };
	}
	if (target.rejects.includes(source.type)) {
		return { ok: false, reason: `Rejects ${source.type}` };
	}
	if (source.type === target.type || target.type === 'core.any') {
		return { ok: true };
	}
	if (target.accepts.includes(source.type)) {
		return { ok: true };
	}
	if (source.type.startsWith('core.list<') && (target.type === 'core.list' || target.type === 'core.list<core.any>')) {
		return { ok: true };
	}
	const desc = Object.hasOwn(socketTypes, target.type) ? socketTypes[target.type] : undefined;
	if (desc && desc.acceptsFrom.includes(source.type)) {
		return { ok: true };
	}
	return { ok: false, reason: `Expects ${target.type}, got ${source.type}` };
}

export function wouldCreateCycle(edges: GraphEdge[], sourceNodeId: string, targetNodeId: string): boolean {
	if (sourceNodeId === targetNodeId) return true;
	const visited = new Set<string>();
	const stack = [targetNodeId];
	while (stack.length > 0) {
		const cur = stack.pop()!;
		if (cur === sourceNodeId) return true;
		if (visited.has(cur)) continue;
		visited.add(cur);
		for (const e of edges) {
			if (e.sourceNodeId === cur) {
				stack.push(e.targetNodeId);
			}
		}
	}
	return false;
}

export function snapToGrid(value: number, gridSize = 20): number {
	return Math.round(value / gridSize) * gridSize;
}

/**
 * Precomputes symmetrical perpendicular curve offsets (in px) for all edges
 * in O(E) time so parallel wires and bidirectional cycles separate cleanly.
 */
export function computeEdgeCurveOffsets(edges: GraphEdge[], step = 28): Map<string, number> {
	const groups = new Map<string, GraphEdge[]>();
	for (const edge of edges) {
		const key =
			edge.sourceNodeId === edge.targetNodeId
				? `loop\0${edge.sourceNodeId}`
				: edge.sourceNodeId < edge.targetNodeId
					? `pair\0${edge.sourceNodeId}\0${edge.targetNodeId}`
					: `pair\0${edge.targetNodeId}\0${edge.sourceNodeId}`;
		const list = groups.get(key);
		if (list) list.push(edge);
		else groups.set(key, [edge]);
	}

	const offsets = new Map<string, number>();
	for (const [key, list] of groups.entries()) {
		if (key.startsWith('loop\0')) {
			list.forEach((edge, idx) => {
				offsets.set(edge.id, idx <= 0 ? 0 : idx * step);
			});
			continue;
		}
		if (list.length <= 1) {
			offsets.set(list[0].id, 0);
			continue;
		}
		list.forEach((edge, idx) => {
			const centered = idx - (list.length - 1) / 2;
			offsets.set(edge.id, Math.round(centered * step));
		});
	}
	return offsets;
}

/**
 * Computes a symmetrical perpendicular curve offset (in px) for a single edge.
 */
export function computeEdgeCurveOffset(edges: GraphEdge[], edge: GraphEdge, step = 28): number {
	return computeEdgeCurveOffsets(edges, step).get(edge.id) ?? 0;
}

export function socketColor(colorToken: string): string {
	const map: Record<string, string> = {
		zinc: '#a1a1aa',
		emerald: '#10b981',
		sky: '#0ea5e9',
		amber: '#f59e0b',
		cyan: '#06b6d4',
		teal: '#14b8a6',
		indigo: '#6366f1',
		violet: '#8b5cf6',
		purple: '#a855f7',
		fuchsia: '#d946ef',
		lime: '#84cc16',
		rose: '#f43f5e',
		blue: '#3b82f6',
		slate: '#64748b',
		orange: '#f97316',
		red: '#ef4444',
		green: '#22c55e',
		yellow: '#eab308',
	};
	return Object.hasOwn(map, colorToken) ? map[colorToken] : '#94a3b8';
}
