<script lang="ts">
	import { editorConfig } from '../state.js';
	import {
		containsDynamicVariableToken,
		createDynamicVariableNode,
		formatTokenString,
		htmlToTokens,
		tokensToHtml,
	} from '../../shared/DynamicVariableNode.js';
	import VariablePickerTrigger from './VariablePickerTrigger.svelte';

	interface Props {
		id?: string;
		ariaDescribedBy?: string;
		value?: string;
		placeholder?: string;
		multiline?: boolean;
		rows?: number;
		disabled?: boolean;
		oninput: (value: string) => void;
	}

	let {
		id,
		ariaDescribedBy,
		value = '',
		placeholder = '',
		multiline = false,
		rows = 4,
		disabled = false,
		oninput,
	}: Props = $props();

	let mountEl = $state<HTMLDivElement | null>(null);
	let editor = $state<any>(null);
	let activeTipTap = $state(false);
	let lastEmitted = '';

	const catalog = $derived.by(() => {
		const cfg = ($editorConfig as Record<string, any>)?.dynamicVariables;
		return Array.isArray(cfg) ? cfg : [];
	});

	const hasTokens = $derived(containsDynamicVariableToken(value));
	const shouldMountTipTap = $derived(activeTipTap || hasTokens);

	$effect(() => {
		if (!shouldMountTipTap || !mountEl) return;
		const targetEl = mountEl;
		const isMultiline = multiline;
		let cancelled = false;
		let instance: any = null;

		void (async () => {
			const [{ Editor, Extension, Node }, { default: StarterKit }, { default: Placeholder }] = await Promise.all([
				import('@tiptap/core'),
				import('@tiptap/starter-kit'),
				import('@tiptap/extension-placeholder'),
			]);
			if (cancelled) return;

			const DynamicVar = createDynamicVariableNode(Node, catalog);
			const SingleLineExt = Extension.create({
				name: 'singleLineGuard',
				addKeyboardShortcuts() {
					return isMultiline ? {} : { Enter: () => true };
				},
			});

			const initialHtml = `<p>${tokensToHtml(value, catalog, true).replace(/\n/g, isMultiline ? '<br>' : ' ')}</p>`;
			instance = new Editor({
				element: targetEl,
				editable: !disabled,
				extensions: [
					StarterKit.configure({
						bold: false,
						italic: false,
						strike: false,
						code: false,
						heading: false,
						bulletList: false,
						orderedList: false,
						blockquote: false,
						codeBlock: false,
						horizontalRule: false,
						link: false,
					}),
					Placeholder.configure({ placeholder }),
					DynamicVar,
					SingleLineExt,
				],
				content: initialHtml,
				editorProps: {
					attributes: {
						class: isMultiline ? 'iikiti-tokenized-input__editor iikiti-tokenized-input__editor--multi' : 'iikiti-tokenized-input__editor',
						...(id ? { id } : {}),
						...(ariaDescribedBy ? { 'aria-describedby': ariaDescribedBy } : {}),
					},
					handlePaste(_view: any, event: ClipboardEvent) {
						const plain = event.clipboardData?.getData('text/plain') ?? '';
						if (!containsDynamicVariableToken(plain)) return false;
						event.preventDefault();
						instance?.commands.insertContent(tokensToHtml(plain, catalog, true));
						return true;
					},
				},
				onUpdate({ editor: ed }: { editor: any }) {
					const rawHtml = ed.getHTML();
					const withTokens = htmlToTokens(rawHtml)
						.replace(/<br\s*\/?>/gi, '\n')
						.replace(/<\/p>\s*<p>/gi, isMultiline ? '\n' : ' ')
						.replace(/^<p>|<\/p>$/gi, '');
					const decoded = withTokens
						.replace(/&lt;/g, '<')
						.replace(/&gt;/g, '>')
						.replace(/&quot;/g, '"')
						.replace(/&amp;/g, '&');
					lastEmitted = decoded;
					oninput(decoded);
				},
			});
			editor = instance;
			if (activeTipTap && !disabled) {
				instance.commands.focus('end');
			}
		})();

		return () => {
			cancelled = true;
			instance?.destroy();
			editor = null;
		};
	});

	$effect(() => {
		if (!editor) return;
		if (value === lastEmitted) return;
		const nextHtml = `<p>${tokensToHtml(value, catalog, true).replace(/\n/g, multiline ? '<br>' : ' ')}</p>`;
		editor.commands.setContent(nextHtml, { emitUpdate: false });
		lastEmitted = value;
	});

	function handleInsertVariable(token: string, format: string, label: string) {
		if (!shouldMountTipTap) {
			activeTipTap = true;
			const appended = value + formatTokenString(token, format);
			lastEmitted = appended;
			oninput(appended);
			return;
		}
		if (editor) {
			editor
				.chain()
				.focus()
				.insertContent({ type: 'dynamicVariable', attrs: { token, format, label } })
				.run();
		} else {
			const appended = value + formatTokenString(token, format);
			lastEmitted = appended;
			oninput(appended);
		}
	}
</script>

<div class="iikiti-tokenized-input" class:iikiti-tokenized-input--multi={multiline}>
	<div class="iikiti-tokenized-input__field">
		{#if shouldMountTipTap}
			<div bind:this={mountEl} class="iikiti-tokenized-input__mount" style={multiline ? `min-height: ${rows * 1.5}rem` : undefined}></div>
		{:else if multiline}
			<textarea
				{id}
				aria-describedby={ariaDescribedBy}
				{value}
				{placeholder}
				{rows}
				{disabled}
				class="iikiti-tokenized-input__native"
				onfocus={() => {
					if (catalog.length > 0) activeTipTap = true;
				}}
				oninput={(e) => oninput((e.currentTarget as HTMLTextAreaElement).value)}
			></textarea>
		{:else}
			<input
				{id}
				aria-describedby={ariaDescribedBy}
				type="text"
				{value}
				{placeholder}
				{disabled}
				class="iikiti-tokenized-input__native"
				onfocus={() => {
					if (catalog.length > 0) activeTipTap = true;
				}}
				oninput={(e) => oninput((e.currentTarget as HTMLInputElement).value)}
			/>
		{/if}
	</div>
	<VariablePickerTrigger onInsert={handleInsertVariable} {disabled} />
</div>
