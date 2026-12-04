<script lang="ts">
	import RichTextEditor from '../../shared/RichTextEditor.svelte';
	import { selected, editorConfig } from '../state.js';
	import { getAwareness, getYDoc, getYXmlFragment, collabStatus, collabSynced, isEditorReadOnly } from '../collab.js';

	interface Props {
		field: Record<string, unknown>;
		value: unknown;
		onChange: (value: unknown) => void;
	}

	let { field, value, onChange }: Props = $props();
	const controlId = $derived(typeof field.controlId === 'string' && field.controlId ? field.controlId : (typeof field.key === 'string' ? field.key : undefined));
	const fragKey = $derived($selected ? `${$selected}:${typeof field.key === 'string' && field.key ? field.key : 'content'}` : '');
	const ydoc = $derived($collabStatus === 'connected' ? getYDoc() : null);
	const yFragment = $derived($collabStatus === 'connected' && fragKey ? getYXmlFragment(fragKey) : null);
	const awareness = $derived($collabStatus === 'connected' ? getAwareness() : null);
	const collabUser = $derived.by(() => {
		const raw = ($editorConfig as Record<string, any>)?.user;
		if (!raw || typeof raw !== 'object') return null;
		return {
			name: String(raw.username ?? raw.name ?? 'Editor'),
			color: typeof raw.color === 'string' ? raw.color : '#2563eb',
		};
	});
</script>

{#key `${$selected ?? ''}:${$collabStatus === 'connected' ? 'collab' : 'local'}:${$isEditorReadOnly ? 'ro' : 'rw'}`}
	<RichTextEditor
		id={controlId}
		ariaLabelledBy={controlId ? `${controlId}-label` : undefined}
		value={typeof value === 'string' ? value : ''}
		placeholder={String(field.placeholder ?? 'Write content…')}
		readonly={$isEditorReadOnly}
		{ydoc}
		{fragKey}
		yXmlFragment={yFragment}
		collabSynced={$collabSynced}
		{awareness}
		user={collabUser}
		onchange={(html) => onChange(html)}
	/>
{/key}
