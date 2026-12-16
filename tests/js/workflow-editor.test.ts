import { describe, expect, it } from 'bun:test';
import { computeEdgeCurveOffset, computeEdgeCurveOffsets, type GraphEdge } from '../../assets/svelte/shared/lib/nodeGraph';
import {
	computeAutoLayout,
	deletePlace,
	deleteTransitionWire,
	editorStateToCanvasGraph,
	editorStateToWorkflowDocument,
	renamePlaceId,
	validateWorkflowDocumentClient,
	workflowDocumentToEditorState,
	type WorkflowGraphDocument,
} from '../../assets/svelte/admin/routes/workflows/workflowGraphAdapter';

describe('Workflow Visual Editor Adapter & Helpers', () => {
	it('round-trips cyclic, multi-place, form/options, and assetProcessor metadata losslessly', () => {
		const doc: WorkflowGraphDocument = {
			type: 'workflow',
			places: [
				{
					id: 'draft',
					metadata: {
						label: 'Draft',
						position: { x: 80, y: 100 },
						humanTask: { roleKey: 'ROLE_EDITOR', label: 'Edit draft' },
						form: {
							label: 'Draft form',
							description: 'Enter details',
							fields: [
								{
									name: 'priority',
									type: 'choice',
									label: 'Priority',
									required: true,
									options: { choices: { normal: 'Normal', urgent: 'Urgent' }, help: 'Pick one' },
								},
							],
						},
					},
				},
				{ id: 'review_a', metadata: { label: 'Review A', position: { x: 360, y: 60 } } },
				{ id: 'review_b', metadata: { label: 'Review B', position: { x: 360, y: 200 } } },
				{ id: 'published', metadata: { label: 'Published', liveState: true, visibility: { public: true }, position: { x: 640, y: 120 } } },
			],
			transitions: [
				{ name: 'submit', from: ['draft'], to: ['review_a', 'review_b'], metadata: { label: 'Submit' } },
				{ name: 'request_changes', from: ['review_a'], to: ['draft'], metadata: { navigation: 'back' } },
				{ name: 'approve_all', from: ['review_a', 'review_b'], to: ['published'], metadata: { automatic: true } },
			],
			initialPlaces: ['draft'],
			finalPlaces: ['published'],
			metadata: {
				label: 'Editorial',
				mode: 'durable',
				policyKey: 'core.site_workflow',
				contentPublishing: true,
				assetProcessor: { processorKey: 'core.thumbnail', mimePattern: 'image/*', options: { width: 400 } },
				viewport: { x: 20, y: 30, zoom: 1.1 },
			},
		};

		const state = workflowDocumentToEditorState(doc);
		const canvas = editorStateToCanvasGraph(state);

		expect(canvas.nodes).toHaveLength(4);
		expect(canvas.nodes.find((n) => n.id === 'published')?.key).toBe('place.final');
		// submit (1->2 = 2 edges) + request_changes (1->1 = 1 edge) + approve_all (2->1 = 2 edges) = 5 edges
		expect(canvas.edges).toHaveLength(5);

		const serialized = editorStateToWorkflowDocument(state);
		expect(serialized.transitions).toHaveLength(3);
		expect(serialized.transitions[0].to).toEqual(['review_a', 'review_b']);
		expect(serialized.transitions[2].from).toEqual(['review_a', 'review_b']);
		expect(serialized.metadata?.label).toBe('Editorial');
		expect(serialized.metadata?.assetProcessor).toEqual({ processorKey: 'core.thumbnail', mimePattern: 'image/*', options: { width: 400 } });
		const draftPlace = serialized.places[0] as { id: string; metadata: any };
		expect(draftPlace.metadata.form.label).toBe('Draft form');
		expect(draftPlace.metadata.form.fields[0].options).toEqual({ choices: { normal: 'Normal', urgent: 'Urgent' }, help: 'Pick one' });
	});

	it('auto-layouts places without saved positions and clamps out-of-range coordinates', () => {
		const positions = computeAutoLayout(
			['start', 'mid', 'end'],
			[
				{ name: 't1', from: ['start'], to: ['mid'] },
				{ name: 't2', from: ['mid'], to: ['end'] },
				{ name: 'retry', from: ['mid'], to: ['start'] },
			],
			['start'],
			['end'],
		);
		expect(positions.start.x).toBeLessThan(positions.mid.x);
		expect(positions.mid.x).toBeLessThan(positions.end.x);

		const state = workflowDocumentToEditorState({
			type: 'workflow',
			places: ['start', 'end'],
			transitions: [{ name: 'finish', from: 'start', to: 'end' }],
			initialPlaces: ['start'],
			finalPlaces: ['end'],
		});
		state.places[0].position = { x: 999999, y: -999999 };
		state.viewport = { x: 80000, y: -80000, zoom: 99 };

		const serialized = editorStateToWorkflowDocument(state);
		const p0 = serialized.places[0] as { id: string; metadata: { position: { x: number; y: number } } };
		expect(p0.metadata.position).toEqual({ x: 50000, y: -50000 });
		expect(serialized.metadata?.viewport).toEqual({ x: 50000, y: -50000, zoom: 4 });
	});

	it('renames places atomically and handles multi-place wire deletion safely', () => {
		const state = workflowDocumentToEditorState({
			type: 'workflow',
			places: ['a', 'b', 'c'],
			transitions: [
				{ name: 'join_ab', from: ['a', 'b'], to: ['c'] },
				{ name: 'ab_to_bc', from: ['a', 'b'], to: ['b', 'c'] },
			],
			initialPlaces: ['a', 'b'],
			finalPlaces: ['c'],
		});

		const renamed = renamePlaceId(state, 'a', 'alpha');
		expect(renamed.ok).toBe(true);
		if (renamed.ok) {
			expect(renamed.state.initialPlaces).toEqual(['alpha', 'b']);
			expect(renamed.state.transitions[0].from).toEqual(['alpha', 'b']);

			const trimmed = deleteTransitionWire(renamed.state, {
				id: 'tr:join_ab:alpha->c',
				sourceNodeId: 'alpha',
				sourceSocket: 'out',
				targetNodeId: 'c',
				targetSocket: 'in',
				locked: false,
				data: { transitionName: 'join_ab' },
			});
			expect(trimmed.ok).toBe(true);
			if (trimmed.ok) {
				expect(trimmed.state.transitions[0].from).toEqual(['b']);
			}

			const blocked = deleteTransitionWire(renamed.state, {
				id: 'tr:ab_to_bc:alpha->b',
				sourceNodeId: 'alpha',
				sourceSocket: 'out',
				targetNodeId: 'b',
				targetSocket: 'in',
				locked: false,
				data: { transitionName: 'ab_to_bc' },
			});
			expect(blocked.ok).toBe(false);

			const afterDelete = deletePlace(renamed.state, 'alpha');
			expect(afterDelete.places.map((p) => p.id)).toEqual(['b', 'c']);
		}
	});

	it('validates durable form + humanTask and offsets bidirectional/parallel wires', () => {
		const errs = validateWorkflowDocumentClient({
			type: 'workflow',
			places: [
				{ id: 'start', metadata: { form: { fields: [] } } },
				{ id: 'done' },
			],
			transitions: [{ name: 'go', from: 'start', to: 'done', metadata: { automatic: true } }],
			initialPlaces: ['start'],
			finalPlaces: ['done'],
			metadata: { mode: 'durable' },
		});
		expect(errs.some((e) => e.code === 'durable_form_requires_task')).toBe(true);
		expect(errs.some((e) => e.code === 'invalid_interactive_transition')).toBe(true);

		const edges: GraphEdge[] = [
			{ id: 'e1', sourceNodeId: 'a', sourceSocket: 'out', targetNodeId: 'b', targetSocket: 'in', locked: false },
			{ id: 'e2', sourceNodeId: 'b', sourceSocket: 'out', targetNodeId: 'a', targetSocket: 'in', locked: false },
		];
		expect(computeEdgeCurveOffset(edges, edges[0])).toBe(-14);
		expect(computeEdgeCurveOffset(edges, edges[1])).toBe(14);
	});

	it('validates assetProcessor multi-source start transitions and deduplicates from/to', () => {
		const assetDoc: WorkflowGraphDocument = {
			type: 'workflow',
			places: ['pending', 'running', 'failed', 'skipped', 'complete'],
			transitions: [
				{ name: 'start', from: ['pending', 'running', 'failed', 'skipped', 'pending'], to: ['running', 'running'] },
				{ name: 'complete', from: ['running'], to: ['complete'] },
				{ name: 'fail', from: ['running'], to: ['failed'] },
				{ name: 'skip', from: ['running'], to: ['skipped'] },
			],
			initialPlaces: ['pending'],
			finalPlaces: ['complete'],
			metadata: {
				mode: 'durable',
				assetProcessor: { processorKey: 'core.thumbnail', mimePattern: 'image/*' },
			},
		};
		expect(validateWorkflowDocumentClient(assetDoc)).toEqual([]);

		const state = workflowDocumentToEditorState(assetDoc);
		expect(state.transitions[0].from).toEqual(['pending', 'running', 'failed', 'skipped']);
		expect(state.transitions[0].to).toEqual(['running']);
		const canvas = editorStateToCanvasGraph(state);
		const edgeIds = canvas.edges.map((e) => e.id);
		expect(new Set(edgeIds).size).toBe(edgeIds.length);
	});

	it('separates unreachable places from final column, handles load-time clamping, and computes O(E) offsets', () => {
		expect(computeAutoLayout([], [], [], [])).toEqual({});
		const layout = computeAutoLayout(
			['start', 'orphan', 'done'],
			[{ name: 'go', from: ['start'], to: ['done'] }],
			['start'],
			['done'],
		);
		expect(layout.start.x).toBeLessThan(layout.orphan.x);
		expect(layout.orphan.x).toBeLessThan(layout.done.x);

		const loaded = workflowDocumentToEditorState({
			type: 'workflow',
			places: [{ id: 'start', metadata: { position: { x: 999999, y: -999999 } } }, 'done'],
			transitions: [{ name: 'go', from: 'start', to: 'done' }],
			initialPlaces: ['start'],
			finalPlaces: ['done'],
			metadata: { viewport: { x: -999999, y: 999999, zoom: 0.01 } },
		});
		expect(loaded.places[0].position).toEqual({ x: 50000, y: -50000 });
		expect(loaded.viewport).toEqual({ x: -50000, y: 50000, zoom: 0.1 });

		const offsets = computeEdgeCurveOffsets([
			{ id: 'single', sourceNodeId: 'x', sourceSocket: 'out', targetNodeId: 'y', targetSocket: 'in', locked: false },
			{ id: 'l1', sourceNodeId: 'a', sourceSocket: 'out', targetNodeId: 'a', targetSocket: 'in', locked: false },
			{ id: 'l2', sourceNodeId: 'a', sourceSocket: 'out', targetNodeId: 'a', targetSocket: 'in', locked: false },
		]);
		expect(offsets.get('single')).toBe(0);
		expect(offsets.get('l1')).toBe(0);
		expect(offsets.get('l2')).toBe(28);
	});

	it('covers renamePlaceId error paths, deletePlace cleanup, and deleteTransitionWire 1->1 and 1->N', () => {
		const state = workflowDocumentToEditorState({
			type: 'workflow',
			places: ['start', 'b', 'c'],
			transitions: [
				{ name: 'fork', from: ['start'], to: ['b', 'c'] },
				{ name: 'finish_b', from: ['b'], to: ['c'] },
			],
			initialPlaces: ['start'],
			finalPlaces: ['c'],
		});

		expect(renamePlaceId(state, 'start', '123bad').ok).toBe(false);
		expect(renamePlaceId(state, 'start', 'b').ok).toBe(false);
		expect(renamePlaceId(state, 'start', 'start').ok).toBe(true);

		const trimmedFork = deleteTransitionWire(state, {
			id: 'tr:fork:start->b',
			sourceNodeId: 'start',
			sourceSocket: 'out',
			targetNodeId: 'b',
			targetSocket: 'in',
			locked: false,
			data: { transitionName: 'fork' },
		});
		expect(trimmedFork.ok).toBe(true);
		if (trimmedFork.ok) {
			expect(trimmedFork.state.transitions[0].to).toEqual(['c']);
		}

		const removedOneToOne = deleteTransitionWire(state, {
			id: 'tr:finish_b:b->c',
			sourceNodeId: 'b',
			sourceSocket: 'out',
			targetNodeId: 'c',
			targetSocket: 'in',
			locked: false,
			data: { transitionName: 'finish_b' },
		});
		expect(removedOneToOne.ok).toBe(true);
		if (removedOneToOne.ok) {
			expect(removedOneToOne.state.transitions.map((t) => t.name)).toEqual(['fork']);
		}

		const missingName = deleteTransitionWire(state, {
			id: 'bad',
			sourceNodeId: 'b',
			sourceSocket: 'out',
			targetNodeId: 'c',
			targetSocket: 'in',
			locked: false,
		});
		expect(missingName.ok).toBe(false);

		const afterDelete = deletePlace(state, 'b');
		expect(afterDelete.transitions.map((t) => t.name)).toEqual(['fork']);
		expect(afterDelete.transitions[0].to).toEqual(['c']);
	});
});
