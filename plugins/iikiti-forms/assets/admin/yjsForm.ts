import * as Y from 'yjs';

export const ORIGIN_LOCAL = 'local';
export const ORIGIN_SEED = 'seed';

export interface FormFieldDef {
	id: string;
	name?: string;
	label?: string;
	type?: string;
	required?: boolean;
	[key: string]: unknown;
}

export interface FormDocPayload {
	title: string;
	slug: string;
	description: string | null;
	formType: string;
	submissionMode: 'standard' | 'content_intake';
	status: string;
	ajaxEnabled: boolean;
	captureWorkflowKey: string | null;
	fieldsSchema: FormFieldDef[];
	typeConfig: Record<string, unknown>;
	a11yConfig: Record<string, unknown>;
	confirmationConfig: Record<string, unknown>;
	spamConfig: Record<string, unknown>;
	uploadConfig: Record<string, unknown>;
	retentionConfig: Record<string, unknown>;
	saveResumeConfig: Record<string, unknown>;
	pdfConfig: Record<string, unknown>;
	objectMappings: Array<Record<string, unknown>>;
}

const META_KEYS = ['title', 'slug', 'description', 'formType', 'submissionMode', 'status', 'ajaxEnabled', 'captureWorkflowKey'] as const;
const CONFIG_KEYS = ['typeConfig', 'a11yConfig', 'confirmationConfig', 'spamConfig', 'uploadConfig', 'retentionConfig', 'saveResumeConfig', 'pdfConfig', 'objectMappings'] as const;

export function normalizeFieldId(field: Record<string, unknown>, index: number): string {
	if (typeof field.id === 'string' && field.id.trim() !== '') {
		return field.id.trim();
	}
	if (typeof field.name === 'string' && field.name.trim() !== '') {
		return `f_${field.name.trim()}`;
	}
	return `f_${index}`;
}

export function seedFormDoc(doc: Y.Doc, form: Partial<FormDocPayload>): void {
	const meta = doc.getMap('meta');
	if (meta.get('seeded') === true) {
		return;
	}
	doc.transact(() => {
		if (meta.get('seeded') === true) {
			return;
		}
		for (const k of META_KEYS) {
			if (form[k] !== undefined) {
				meta.set(k, form[k]);
			}
		}

		const fieldOrder = doc.getArray<string>('fieldOrder');
		const fields = doc.getMap<Y.Map<unknown>>('fields');
		const seen = new Set<string>();
		const rawFields = Array.isArray(form.fieldsSchema) ? form.fieldsSchema : [];
		rawFields.forEach((raw, idx) => {
			if (!raw || typeof raw !== 'object') return;
			const id = normalizeFieldId(raw, idx);
			if (seen.has(id)) return;
			seen.add(id);
			const fMap = new Y.Map<unknown>();
			fMap.set('id', id);
			for (const [fk, fv] of Object.entries(raw)) {
				fMap.set(fk, structuredClone(fv));
			}
			fields.set(id, fMap);
			fieldOrder.push([id]);
		});

		const configs = doc.getMap('configs');
		for (const ck of CONFIG_KEYS) {
			if (form[ck] !== undefined) {
				configs.set(ck, structuredClone(form[ck]));
			}
		}

		meta.set('seeded', true);
	}, ORIGIN_SEED);
}

export function setFormMeta(doc: Y.Doc, key: string, value: unknown): void {
	doc.transact(() => {
		doc.getMap('meta').set(key, value);
	}, ORIGIN_LOCAL);
}

export function upsertFormField(doc: Y.Doc, field: FormFieldDef): void {
	doc.transact(() => {
		const fields = doc.getMap<Y.Map<unknown>>('fields');
		const fieldOrder = doc.getArray<string>('fieldOrder');
		let fMap = fields.get(field.id);
		if (!fMap) {
			fMap = new Y.Map<unknown>();
			fields.set(field.id, fMap);
			if (!fieldOrder.toArray().includes(field.id)) {
				fieldOrder.push([field.id]);
			}
		}
		for (const [k, v] of Object.entries(field)) {
			fMap.set(k, structuredClone(v));
		}
	}, ORIGIN_LOCAL);
}

export function removeFormField(doc: Y.Doc, fieldId: string): void {
	doc.transact(() => {
		const fields = doc.getMap<Y.Map<unknown>>('fields');
		const fieldOrder = doc.getArray<string>('fieldOrder');
		fields.delete(fieldId);
		const arr = fieldOrder.toArray();
		for (let i = arr.length - 1; i >= 0; i--) {
			if (arr[i] === fieldId) {
				fieldOrder.delete(i, 1);
			}
		}
	}, ORIGIN_LOCAL);
}

export function yjsToFormPayload(doc: Y.Doc): FormDocPayload {
	const meta = doc.getMap('meta');
	const fieldOrder = doc.getArray<string>('fieldOrder');
	const fields = doc.getMap<Y.Map<unknown>>('fields');
	const configs = doc.getMap('configs');

	const seen = new Set<string>();
	const fieldsSchema: FormFieldDef[] = [];
	for (const id of fieldOrder.toArray()) {
		if (seen.has(id)) continue;
		seen.add(id);
		const fMap = fields.get(id);
		if (!fMap) continue;
		const obj: Record<string, unknown> = { id };
		fMap.forEach((v, k) => {
			obj[k] = structuredClone(v);
		});
		fieldsSchema.push(obj as FormFieldDef);
	}

	return {
		title: String(meta.get('title') ?? ''),
		slug: String(meta.get('slug') ?? ''),
		description: (meta.get('description') as string | null) ?? null,
		formType: String(meta.get('formType') ?? 'standard'),
		status: String(meta.get('status') ?? 'active'),
		ajaxEnabled: Boolean(meta.get('ajaxEnabled') ?? true),
		captureWorkflowKey: (meta.get('captureWorkflowKey') as string | null) ?? null,
		fieldsSchema,
		typeConfig: structuredClone((configs.get('typeConfig') as Record<string, unknown>) ?? {}),
		a11yConfig: structuredClone((configs.get('a11yConfig') as Record<string, unknown>) ?? {}),
		confirmationConfig: structuredClone((configs.get('confirmationConfig') as Record<string, unknown>) ?? {}),
		spamConfig: structuredClone((configs.get('spamConfig') as Record<string, unknown>) ?? {}),
		uploadConfig: structuredClone((configs.get('uploadConfig') as Record<string, unknown>) ?? {}),
		retentionConfig: structuredClone((configs.get('retentionConfig') as Record<string, unknown>) ?? {}),
		saveResumeConfig: structuredClone((configs.get('saveResumeConfig') as Record<string, unknown>) ?? {}),
		pdfConfig: structuredClone((configs.get('pdfConfig') as Record<string, unknown>) ?? {}),
		objectMappings: structuredClone((configs.get('objectMappings') as Array<Record<string, unknown>>) ?? []),
	};
}

export function createFormUndoManager(doc: Y.Doc): Y.UndoManager {
	return new Y.UndoManager([doc.getMap('meta'), doc.getArray('fieldOrder'), doc.getMap('fields'), doc.getMap('configs')], {
		trackedOrigins: new Set([ORIGIN_LOCAL]),
	});
}
