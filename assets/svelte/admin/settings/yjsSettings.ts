import * as Y from 'yjs';

export const ORIGIN_LOCAL = 'local';
export const ORIGIN_SEED = 'seed';

export interface SettingsSchemaField {
	key: string;
	type: string;
	label: string;
	sensitive?: boolean;
}

/**
 * Atomically seeds a Y.Doc with non-sensitive settings values.
 * Uses a `seeded` guard in `meta` so simultaneous openers never overwrite peer edits.
 */
export function seedSettingsDoc(
	doc: Y.Doc,
	values: Record<string, unknown>,
	fields: SettingsSchemaField[],
): void {
	const meta = doc.getMap('meta');
	if (meta.get('seeded') === true) {
		return;
	}
	const sensitiveKeys = new Set(fields.filter((f) => f.sensitive || f.type === 'secret').map((f) => f.key));
	doc.transact(() => {
		if (meta.get('seeded') === true) {
			return;
		}
		const map = doc.getMap('values');
		for (const [k, v] of Object.entries(values)) {
			if (sensitiveKeys.has(k)) {
				continue;
			}
			map.set(k, structuredClone(v));
		}
		meta.set('seeded', true);
	}, ORIGIN_SEED);
}

export function setSettingsField(
	doc: Y.Doc,
	key: string,
	value: unknown,
	sensitiveKeys: Set<string>,
): void {
	if (sensitiveKeys.has(key)) {
		return;
	}
	doc.transact(() => {
		doc.getMap('values').set(key, structuredClone(value));
	}, ORIGIN_LOCAL);
}

export function yjsToSettingsValues(doc: Y.Doc, sensitiveKeys: Set<string> = new Set()): Record<string, unknown> {
	const out: Record<string, unknown> = {};
	doc.getMap('values').forEach((v, k) => {
		if (sensitiveKeys.has(k)) {
			return;
		}
		out[k] = structuredClone(v);
	});
	return out;
}

export function createSettingsUndoManager(doc: Y.Doc): Y.UndoManager {
	return new Y.UndoManager([doc.getMap('values')], {
		trackedOrigins: new Set([ORIGIN_LOCAL]),
	});
}
