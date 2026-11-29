<script lang="ts">
	import RichTextEditor from '../../shared/RichTextEditor.svelte';
	import { selected, editorConfig } from '../state.js';
	import { getAwareness, getYXmlFragment, collabStatus } from '../collab.js';

	interface Props {
		field: Record<string, unknown>;
		value: unknown;
		onChange: (value: unknown) => void;
	}

	let { field, value, onChange }: Props = $props();
	const yFragment = $derived($collabStatus === 'connected' && $selected ? getYXmlFragment($selected) : null);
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

{#key `${$selected ?? ''}:${$collabStatus === 'connected' ? 'collab' : 'local'}`}
	<RichTextEditor
		id={typeof field.key === 'string' ? field.key : undefined}
		ariaLabelledBy={typeof field.key === 'string' ? `${field.key}-label` : undefined}
		value={typeof value === 'string' ? value : ''}
		placeholder={String(field.placeholder ?? 'Write content…')}
		yXmlFragment={yFragment}
		{awareness}
		user={collabUser}
		onchange={(html) => onChange(html)}
	/>
{/key}
