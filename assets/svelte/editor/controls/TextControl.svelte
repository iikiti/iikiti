<script lang="ts">
	import TextInput from '$components/TextInput.svelte';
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
	const type = $derived(field.type === 'url' ? 'url' : field.type === 'number' ? 'number' : 'text');
	const characterGuide = $derived(typeof field.characterGuide === 'number' && field.characterGuide > 0 ? field.characterGuide : 0);
	const characterCount = $derived(Array.from(String(value ?? '')).length);
	const hasVariablesAvailable = $derived.by(() => {
		const cfg = ($editorConfig as Record<string, any>)?.dynamicVariables;
		return Array.isArray(cfg) && cfg.length > 0;
	});
	const useTokenized = $derived(
		type !== 'number' &&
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
		oninput={(v) => onChange(v)}
	/>
{:else}
	<TextInput
		id={controlId}
		ariaDescribedBy={characterGuide > 0 ? `${controlId}-character-guide` : undefined}
		value={String(value ?? '')}
		type={type as 'text' | 'url' | 'number'}
		placeholder={String(field.placeholder ?? '')}
		min={typeof field.min === 'number' ? field.min : undefined}
		max={typeof field.max === 'number' ? field.max : undefined}
		step={typeof field.step === 'number' ? field.step : undefined}
		oninput={(v) => onChange(field.type === 'number' ? (v === '' ? '' : Number(v)) : v)}
	/>
{/if}
{#if characterGuide > 0}
	<p id={`${controlId}-character-guide`} class="iikiti-settings__hint">
		{characterCount} characters; around {characterGuide} is a useful guide.
	</p>
{/if}
