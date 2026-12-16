import { describe, expect, it } from 'bun:test';
import { isSocketCompatible, snapToGrid, wouldCreateCycle, type SocketDefinition, type SocketTypeDescriptor } from '../../assets/svelte/admin/routes/pipelines/types';

describe('Pipeline Visual Editor Graph Helpers', () => {
	const socketTypes: Record<string, SocketTypeDescriptor> = {
		'core.string': { key: 'core.string', label: 'String', colorToken: 'emerald', acceptsFrom: ['core.number'], pluginSlug: 'core' },
		'core.email': { key: 'core.email', label: 'Email', colorToken: 'teal', acceptsFrom: ['core.user'], pluginSlug: 'core' },
		'core.mfa_proof': { key: 'core.mfa_proof', label: 'MFA Proof', colorToken: 'red', acceptsFrom: [], pluginSlug: 'core' },
	};

	it('validates socket compatibility, coercion, and explicit rejects', () => {
		const outUser: SocketDefinition = { name: 'u', label: 'User', direction: 'output', type: 'core.user', accepts: [], rejects: [], required: false, maxConnections: null, sensitive: false };
		const inEmail: SocketDefinition = { name: 'e', label: 'Email', direction: 'input', type: 'core.email', accepts: [], rejects: [], required: false, maxConnections: 1, sensitive: false };
		expect(isSocketCompatible(outUser, inEmail, socketTypes).ok).toBe(true);

		const outStr: SocketDefinition = { name: 's', label: 'Str', direction: 'output', type: 'core.string', accepts: [], rejects: [], required: false, maxConnections: null, sensitive: false };
		const inProof: SocketDefinition = { name: 'p', label: 'Proof', direction: 'input', type: 'core.mfa_proof', accepts: [], rejects: ['core.string'], required: true, maxConnections: 1, sensitive: false };
		expect(isSocketCompatible(outStr, inProof, socketTypes).ok).toBe(false);
	});

	it('detects cycles and snaps coordinates to grid', () => {
		const edges = [{ id: 'e1', sourceNodeId: 'a', sourceSocket: 'out', targetNodeId: 'b', targetSocket: 'in', locked: false }];
		expect(wouldCreateCycle(edges, 'b', 'a')).toBe(true);
		expect(wouldCreateCycle(edges, 'b', 'c')).toBe(false);
		expect(snapToGrid(33, 20)).toBe(40);
	});
});
