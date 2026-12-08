import { describe, it, expect } from 'bun:test';
import * as Y from 'yjs';
import {
	seedSettingsDoc,
	setSettingsField,
	yjsToSettingsValues,
	createSettingsUndoManager,
} from '../../assets/svelte/admin/settings/yjsSettings.ts';
import {
	seedFormDoc,
	setFormMeta,
	upsertFormField,
	yjsToFormPayload,
	createFormUndoManager,
} from '../../plugins/iikiti-forms/assets/admin/yjsForm.ts';

describe('Yjs Settings CRDT', () => {
	it('excludes sensitive keys and converges concurrent edits with per-user undo', () => {
		const fields = [
			{ key: 'enabled', type: 'bool', label: 'Enabled' },
			{ key: 'maxItems', type: 'int', label: 'Max Items' },
			{ key: 'apiKey', type: 'secret', label: 'API Key', sensitive: true },
		];
		const docA = new Y.Doc();
		const docB = new Y.Doc();

		seedSettingsDoc(docA, { enabled: true, maxItems: 10, apiKey: 'super-secret' }, fields);
		Y.applyUpdate(docB, Y.encodeStateAsUpdate(docA));
		// Second seed is a no-op because seeded === true
		seedSettingsDoc(docB, { enabled: false, maxItems: 99, apiKey: 'other' }, fields);

		const sensitiveKeys = new Set(['apiKey']);
		const undoA = createSettingsUndoManager(docA);

		setSettingsField(docA, 'enabled', false, sensitiveKeys);
		setSettingsField(docB, 'maxItems', 42, sensitiveKeys);
		setSettingsField(docA, 'apiKey', 'leaked', sensitiveKeys);

		Y.applyUpdate(docA, Y.encodeStateAsUpdate(docB), 'remote');
		Y.applyUpdate(docB, Y.encodeStateAsUpdate(docA), 'remote');

		const outA = yjsToSettingsValues(docA);
		const outB = yjsToSettingsValues(docB);
		expect(outA).toEqual(outB);
		expect(outA.enabled).toBe(false);
		expect(outA.maxItems).toBe(42);
		expect(outA.apiKey).toBeUndefined();

		// Undo on A only reverts A's local edit, not B's edit
		undoA.undo();
		expect(yjsToSettingsValues(docA).enabled).toBe(true);
		expect(yjsToSettingsValues(docA).maxItems).toBe(42);
	});
});

describe('Yjs Form CRDT', () => {
	it('converges concurrent field and metadata edits without duplicating fields', () => {
		const docA = new Y.Doc();
		const docB = new Y.Doc();

		seedFormDoc(docA, {
			title: 'Contact',
			slug: 'contact',
			fieldsSchema: [{ id: 'f1', name: 'name', label: 'Name', type: 'text' }],
		});
		Y.applyUpdate(docB, Y.encodeStateAsUpdate(docA));
		seedFormDoc(docB, {
			title: 'Contact',
			slug: 'contact',
			fieldsSchema: [{ id: 'f1', name: 'name', label: 'Name', type: 'text' }],
		});

		const undoA = createFormUndoManager(docA);
		setFormMeta(docA, 'title', 'Support Form');
		upsertFormField(docB, { id: 'f2', name: 'email', label: 'Email', type: 'email' });

		Y.applyUpdate(docA, Y.encodeStateAsUpdate(docB), 'remote');
		Y.applyUpdate(docB, Y.encodeStateAsUpdate(docA), 'remote');

		const pA = yjsToFormPayload(docA);
		const pB = yjsToFormPayload(docB);
		expect(pA.title).toBe('Support Form');
		expect(pB.title).toBe('Support Form');
		expect(pA.fieldsSchema.map((f) => f.id)).toEqual(['f1', 'f2']);
		expect(pB.fieldsSchema.map((f) => f.id)).toEqual(['f1', 'f2']);

		undoA.undo();
		expect(yjsToFormPayload(docA).title).toBe('Contact');
		expect(yjsToFormPayload(docA).fieldsSchema.map((f) => f.id)).toEqual(['f1', 'f2']);
	});
});
