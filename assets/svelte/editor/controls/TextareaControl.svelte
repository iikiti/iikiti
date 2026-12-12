<script lang="ts">
	import TextareaInput from '$components/TextareaInput.svelte';
	import TokenizedTextInput from './TokenizedTextInput.svelte';
	import { editorConfig } from '../state.js';
	import { containsDynamicVariableToken } from '../../shared/DynamicVariableNode.js';

	interface Props {
		field: Record<string, unknown>;
		value: unknown;
		onChange: (value: unknown) => void;
	}

	let { field, value, onChange }: Props = $props();
	const controlId = $derived(String(field.controlId ?? field.key));
	const characterGuide = $derived(typeof field.characterGuide === 'number' && field.characterGuide > 0 ? field.characterGuide : 0);
	const characterCount = $derived(Array.from(String(value ?? '')).length);
	const hasVariablesAvailable = $derived.by(() => {
		const cfg = ($editorConfig as Record<string, any>)?.dynamicVariables;
		return Array.isArray(cfg) && cfg.length > 0;
	});
	const useTokenized = $derived(
		field.disableDynamicVariables !== true &&
		(hasVariablesAvailable || containsDynamicVariableToken(String(value ?? ''))),
	);
</script>

{#if useTokenized}
	<TokenizedTextInput
		id={controlId}
		ariaDescribedBy={characterGuide > 0 ? `${controlId}-character-guide` : undefined}
		value={String(value ?? '')}
		placeholder={String(field.placeholder ?? '')}
		multiline={true}
		rows={field.rows ? Number(field.rows) : 4}
		oninput={(v) => onChange(v)}
	/>
{:else}
	<TextareaInput
		id={controlId}
		ariaDescribedBy={characterGuide > 0 ? `${controlId}-character-guide` : undefined}
		value={String(value ?? '')}
		placeholder={String(field.placeholder ?? '')}
		rows={field.rows ? Number(field.rows) : 4}
		oninput={(v) => onChange(v)}
	/>
{/if}
{#if characterGuide > 0}
	<p id={`${controlId}-character-guide`} class="iikiti-settings__hint">
		{characterCount} characters; around {characterGuide} is a useful guide.
	</p>
{/if}
