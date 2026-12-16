<script lang="ts">
	import type { CatalogEntry, GraphEdge, GraphNode, PipelineGraphData, SocketDefinition, SocketTypeDescriptor } from './types';
	import { isSocketCompatible, snapToGrid, socketColor, wouldCreateCycle } from './types';

	let {
		graph = $bindable<PipelineGraphData>(),
		catalogByKey,
		socketTypes,
		editable = true,
		selectedNodeId = $bindable<string | null>(null),
		runStepStatus = {},
		onMutate,
	}: {
		graph: PipelineGraphData;
		catalogByKey: Record<string, CatalogEntry>;
		socketTypes: Record<string, SocketTypeDescriptor>;
		editable?: boolean;
		selectedNodeId?: string | null;
		runStepStatus?: Record<string, string>;
		onMutate?: () => void;
	} = $props();

	const gridPatternId = `pipeline-grid-${Math.random().toString(36).slice(2, 8)}`;

	let draggingNodeId = $state<string | null>(null);
	let dragOffset = $state({ x: 0, y: 0 });
	let wiringFrom = $state<{ nodeId: string; socket: SocketDefinition; x: number; y: number } | null>(null);
	let pointerPos = $state({ x: 0, y: 0 });
	let selectedEdgeId = $state<string | null>(null);
	let isPanning = $state(false);
	let panStart = $state({ x: 0, y: 0 });
	let canvasEl: HTMLDivElement | undefined = $state();

	function startNodeDrag(e: PointerEvent, node: GraphNode) {
		e.stopPropagation();
		// Always allow selecting locked/read-only nodes for inspection
		selectedNodeId = node.id;
		selectedEdgeId = null;
		if (!editable || node.locks.lockedPosition) return;
		draggingNodeId = node.id;
		const zoom = graph.viewport.zoom || 1;
		dragOffset = {
			x: e.clientX / zoom - node.position.x,
			y: e.clientY / zoom - node.position.y,
		};
	}

	function startPan(e: PointerEvent) {
		selectedEdgeId = null;
		if (e.button === 1 || e.shiftKey || e.target === canvasEl) {
			isPanning = true;
			panStart = { x: e.clientX - graph.viewport.x, y: e.clientY - graph.viewport.y };
		}
	}

	function onPointerMove(e: PointerEvent) {
		if (isPanning) {
			graph.viewport = { ...graph.viewport, x: e.clientX - panStart.x, y: e.clientY - panStart.y };
			return;
		}
		if (draggingNodeId) {
			const zoom = graph.viewport.zoom || 1;
			const node = graph.nodes.find((n) => n.id === draggingNodeId);
			if (node) {
				node.position = {
					x: snapToGrid(e.clientX / zoom - dragOffset.x),
					y: snapToGrid(e.clientY / zoom - dragOffset.y),
				};
				onMutate?.();
			}
			return;
		}
		if (wiringFrom && canvasEl) {
			const rect = canvasEl.getBoundingClientRect();
			const zoom = graph.viewport.zoom || 1;
			pointerPos = {
				x: (e.clientX - rect.left - graph.viewport.x) / zoom,
				y: (e.clientY - rect.top - graph.viewport.y) / zoom,
			};
		}
	}

	function onPointerUp() {
		draggingNodeId = null;
		isPanning = false;
		wiringFrom = null;
	}

	function startWire(e: PointerEvent, node: GraphNode, socket: SocketDefinition) {
		if (!editable || node.locks.lockedConnections) return;
		e.stopPropagation();
		const pos = getSocketAnchor(node, socket.name, 'output');
		wiringFrom = { nodeId: node.id, socket, x: pos.x, y: pos.y };
		pointerPos = { x: pos.x, y: pos.y };
	}

	function canConnect(targetNode: GraphNode, targetSocket: SocketDefinition): { ok: boolean; reason?: string } {
		if (!wiringFrom) return { ok: false };
		if (targetNode.locks.lockedConnections) return { ok: false, reason: 'Connections locked on target node' };
		const compat = isSocketCompatible(wiringFrom.socket, targetSocket, socketTypes);
		if (!compat.ok) return compat;
		if (wouldCreateCycle(graph.edges, wiringFrom.nodeId, targetNode.id)) {
			return { ok: false, reason: 'Would create a cycle' };
		}
		const duplicate = graph.edges.some(
			(ed) => ed.sourceNodeId === wiringFrom!.nodeId && ed.sourceSocket === wiringFrom!.socket.name && ed.targetNodeId === targetNode.id && ed.targetSocket === targetSocket.name,
		);
		if (duplicate) return { ok: false, reason: 'Connection already exists' };
		if (targetSocket.maxConnections !== null) {
			const currentCount = graph.edges.filter((ed) => ed.targetNodeId === targetNode.id && ed.targetSocket === targetSocket.name).length;
			if (currentCount >= targetSocket.maxConnections) {
				return { ok: false, reason: `Max ${targetSocket.maxConnections} connection(s)` };
			}
		}
		return { ok: true };
	}

	function completeWire(e: PointerEvent, targetNode: GraphNode, targetSocket: SocketDefinition) {
		if (!editable || !wiringFrom) return;
		e.stopPropagation();
		if (!canConnect(targetNode, targetSocket).ok) {
			wiringFrom = null;
			return;
		}
		const newEdge: GraphEdge = {
			id: `e_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
			sourceNodeId: wiringFrom.nodeId,
			sourceSocket: wiringFrom.socket.name,
			targetNodeId: targetNode.id,
			targetSocket: targetSocket.name,
			locked: false,
		};
		graph.edges = [...graph.edges, newEdge];
		wiringFrom = null;
		onMutate?.();
	}

	function removeSelectedEdge() {
		if (!editable || !selectedEdgeId) return;
		const edge = graph.edges.find((e) => e.id === selectedEdgeId);
		if (!edge || edge.locked) return;
		const srcNode = graph.nodes.find((n) => n.id === edge.sourceNodeId);
		const tgtNode = graph.nodes.find((n) => n.id === edge.targetNodeId);
		if (srcNode?.locks.lockedConnections || tgtNode?.locks.lockedConnections) return;
		graph.edges = graph.edges.filter((e) => e.id !== edge.id);
		selectedEdgeId = null;
		onMutate?.();
	}

	function removeNode(node: GraphNode) {
		if (!editable || node.locks.lockedDelete) return;
		graph.nodes = graph.nodes.filter((n) => n.id !== node.id);
		graph.edges = graph.edges.filter((e) => e.sourceNodeId !== node.id && e.targetNodeId !== node.id);
		if (selectedNodeId === node.id) selectedNodeId = null;
		onMutate?.();
	}

	function getSocketAnchor(node: GraphNode, socketName: string, dir: 'input' | 'output'): { x: number; y: number } {
		const entry = catalogByKey[node.key];
		const list = dir === 'input' ? (entry?.inputSockets ?? []) : (entry?.outputSockets ?? []);
		const idx = Math.max(0, list.findIndex((s) => s.name === socketName));
		return {
			x: node.position.x + (dir === 'input' ? 0 : 220),
			y: node.position.y + 44 + idx * 24,
		};
	}

	function bezierPath(x1: number, y1: number, x2: number, y2: number): string {
		const dx = Math.max(60, Math.abs(x2 - x1) * 0.5);
		return `M ${x1} ${y1} C ${x1 + dx} ${y1}, ${x2 - dx} ${y2}, ${x2} ${y2}`;
	}

	function zoomBy(delta: number) {
		const next = Math.min(2, Math.max(0.4, (graph.viewport.zoom || 1) + delta));
		graph.viewport = { ...graph.viewport, zoom: Number(next.toFixed(2)) };
	}
</script>

<div
	bind:this={canvasEl}
	role="application"
	aria-label="Visual Pipeline Node Graph Canvas"
	class="relative w-full h-[640px] overflow-hidden rounded-lg border border-border bg-neutral-950 select-none"
	onpointerdown={startPan}
	onpointermove={onPointerMove}
	onpointerup={onPointerUp}
>
	<!-- Grid background -->
	<svg class="absolute inset-0 w-full h-full pointer-events-none opacity-25">
		<defs>
			<pattern id={gridPatternId} width="20" height="20" patternUnits="userSpaceOnUse">
				<circle cx="1" cy="1" r="1" fill="#94a3b8" />
			</pattern>
		</defs>
		<rect width="100%" height="100%" fill="url(#{gridPatternId})" />
	</svg>

	<!-- Zoom & Edge Controls -->
	<div class="absolute top-3 right-3 z-20 flex items-center gap-1 rounded-md bg-neutral-900/90 border border-neutral-700 p-1 text-xs text-neutral-200">
		{#if selectedEdgeId && editable}
			<button type="button" class="px-2 py-1 bg-rose-700 hover:bg-rose-600 rounded text-white mr-1" onclick={removeSelectedEdge}>Delete Wire</button>
		{/if}
		<button type="button" class="px-2 py-1 hover:bg-neutral-800 rounded" onclick={() => zoomBy(-0.1)}>−</button>
		<span class="px-1.5 font-mono">{Math.round((graph.viewport.zoom || 1) * 100)}%</span>
		<button type="button" class="px-2 py-1 hover:bg-neutral-800 rounded" onclick={() => zoomBy(0.1)}>+</button>
	</div>

	<!-- Transformed Viewport (CSP-safe style: directives) -->
	<div
		class="absolute inset-0 origin-top-left"
		style:transform={`translate(${graph.viewport.x}px, ${graph.viewport.y}px) scale(${graph.viewport.zoom || 1})`}
	>
		<!-- Edges SVG -->
		<svg class="absolute inset-0 overflow-visible pointer-events-none" width="1" height="1">
			{#each graph.edges as edge (edge.id)}
				{@const src = graph.nodes.find((n) => n.id === edge.sourceNodeId)}
				{@const tgt = graph.nodes.find((n) => n.id === edge.targetNodeId)}
				{#if src && tgt}
					{@const p1 = getSocketAnchor(src, edge.sourceSocket, 'output')}
					{@const p2 = getSocketAnchor(tgt, edge.targetSocket, 'input')}
					{@const srcSock = catalogByKey[src.key]?.outputSockets?.find((s) => s.name === edge.sourceSocket)}
					{@const stroke = selectedEdgeId === edge.id ? '#38bdf8' : socketColor(socketTypes[srcSock?.type ?? 'core.flow']?.colorToken ?? 'zinc')}
					<!-- Wide transparent hit-target -->
					<path
						d={bezierPath(p1.x, p1.y, p2.x, p2.y)}
						fill="none"
						stroke="transparent"
						stroke-width="14"
						class="pointer-events-auto cursor-pointer"
						onclick={(e) => { e.stopPropagation(); selectedEdgeId = edge.id; selectedNodeId = null; }}
					/>
					<path
						d={bezierPath(p1.x, p1.y, p2.x, p2.y)}
						fill="none"
						stroke={stroke}
						stroke-width={selectedEdgeId === edge.id ? 3.5 : edge.locked ? 3 : 2}
						stroke-dasharray={edge.locked ? '6 3' : undefined}
						class="pointer-events-none"
					/>
				{/if}
			{/each}

			{#if wiringFrom}
				<path
					d={bezierPath(wiringFrom.x, wiringFrom.y, pointerPos.x, pointerPos.y)}
					fill="none"
					stroke="#38bdf8"
					stroke-width="2"
					stroke-dasharray="4 4"
				/>
			{/if}
		</svg>

		<!-- Nodes -->
		{#each graph.nodes as node (node.id)}
			{@const entry = catalogByKey[node.key]}
			{@const status = runStepStatus[node.id]}
			<div
				class="absolute w-[220px] rounded-md border bg-neutral-900 text-neutral-100 shadow-lg {selectedNodeId === node.id ? 'border-sky-400 ring-1 ring-sky-400' : 'border-neutral-700'}"
				style:left={`${node.position.x}px`}
				style:top={`${node.position.y}px`}
				onpointerdown={(e) => startNodeDrag(e, node)}
			>
				<div class="flex items-center justify-between px-2.5 py-1.5 rounded-t-md text-xs font-semibold {node.kind === 'trigger' ? 'bg-emerald-900/80' : node.kind === 'condition' ? 'bg-amber-900/80' : node.kind === 'flow_control' ? 'bg-purple-900/80' : 'bg-sky-900/80'}">
					<span class="truncate">{node.label || entry?.label || node.key}</span>
					<div class="flex items-center gap-1">
						{#if node.locks.lockedEdit || node.locks.lockedDelete}
							<span title="Locked node" class="text-[10px]">🔒</span>
						{/if}
						{#if status}
							<span class="px-1 rounded text-[10px] {status === 'completed' ? 'bg-emerald-600' : status === 'failed' ? 'bg-rose-600' : 'bg-neutral-700'}">{status}</span>
						{/if}
						{#if editable && !node.locks.lockedDelete}
							<button type="button" class="text-neutral-300 hover:text-rose-400 ml-1" onclick={(e) => { e.stopPropagation(); removeNode(node); }}>×</button>
						{/if}
					</div>
				</div>

				<div class="flex justify-between px-2 py-2 text-[11px] gap-2">
					<div class="flex flex-col gap-1.5">
						{#each entry?.inputSockets ?? [] as sock}
							{@const compat = wiringFrom ? canConnect(node, sock) : null}
							<div
								class="flex items-center gap-1.5 cursor-pointer {compat ? (compat.ok ? 'text-emerald-300 font-semibold' : 'opacity-40') : ''}"
								title={compat && !compat.ok ? compat.reason : `${sock.label} (${sock.type})`}
								onpointerup={(e) => completeWire(e, node, sock)}
							>
								<span
									class="inline-block w-2.5 h-2.5 rounded-full border border-neutral-950 {compat?.ok ? 'ring-2 ring-emerald-400' : ''}"
									style:background={socketColor(socketTypes[sock.type]?.colorToken ?? 'slate')}
								></span>
								<span>{sock.label}</span>
							</div>
						{/each}
					</div>
					<div class="flex flex-col gap-1.5 items-end">
						{#each entry?.outputSockets ?? [] as sock}
							<div
								class="flex items-center gap-1.5 cursor-crosshair"
								title={`${sock.label} (${sock.type})`}
								onpointerdown={(e) => startWire(e, node, sock)}
							>
								<span>{sock.label}</span>
								<span
									class="inline-block w-2.5 h-2.5 rounded-full border border-neutral-950"
									style:background={socketColor(socketTypes[sock.type]?.colorToken ?? 'slate')}
								></span>
							</div>
						{/each}
					</div>
				</div>
			</div>
		{/each}
	</div>
</div>
