<script lang="ts">
	import { sanitizeRichText } from '../editor/sanitizeHtml.js';
	import { seedFragmentOnce } from '../editor/yjsTree.js';
	import {
		containsDynamicVariableToken,
		createDynamicVariableNode,
		htmlToTokens,
		tokensToHtml,
	} from './DynamicVariableNode.js';
	import VariablePickerTrigger from '../editor/controls/VariablePickerTrigger.svelte';

	interface Props {
		id?: string;
		ariaLabelledBy?: string;
		value?: string;
		placeholder?: string;
		readonly?: boolean;
		ydoc?: any;
		fragKey?: string;
		yXmlFragment?: any;
		collabSynced?: boolean;
		awareness?: any;
		user?: { name: string; color: string } | null;
		onchange?: (html: string) => void;
	}

	let {
		id,
		ariaLabelledBy,
		value = '',
		placeholder = 'Write content…',
		readonly = false,
		ydoc = null,
		fragKey = '',
		yXmlFragment = null,
		collabSynced = true,
		awareness = null,
		user = null,
		onchange,
	}: Props = $props();

	let mountEl = $state<HTMLDivElement | null>(null);
	let editor = $state<any>(null);
	let activeFormats = $state<Record<string, boolean>>({});
	let linkError = $state('');
	let lastEmittedHtml = '';

	function safeHexColor(raw: unknown): string {
		return typeof raw === 'string' && /^#[0-9a-fA-F]{3,8}$/.test(raw) ? raw : '#2563eb';
	}

	function isAllowedLinkUrl(raw: string): boolean {
		const trimmed = raw.trim();
		if (!trimmed) return false;
		if (trimmed.startsWith('//') || trimmed.startsWith('/\\')) return false;
		return /^(?:(?:https?|mailto):|\/(?:$|[^/\\])|#)/i.test(trimmed);
	}

	function refreshFormats(instance: any) {
		if (!instance) return;
		activeFormats = {
			bold: instance.isActive('bold'),
			italic: instance.isActive('italic'),
			underline: instance.isActive('underline'),
			strike: instance.isActive('strike'),
			h2: instance.isActive('heading', { level: 2 }),
			h3: instance.isActive('heading', { level: 3 }),
			bulletList: instance.isActive('bulletList'),
			orderedList: instance.isActive('orderedList'),
			blockquote: instance.isActive('blockquote'),
			code: instance.isActive('code'),
			link: instance.isActive('link'),
		};
	}

	function setLink() {
		if (!editor) return;
		const prev = editor.getAttributes('link')?.href ?? '';
		const url = window.prompt('Link URL (https://, mailto:, /path):', prev);
		if (url === null) return;
		const trimmed = url.trim();
		linkError = '';
		if (trimmed === '') {
			editor.chain().focus().extendMarkRange('link').unsetLink().run();
			return;
		}
		if (!isAllowedLinkUrl(trimmed)) {
			linkError = 'Unsafe or unsupported link URL. Use https://, http://, mailto:, or a relative /path.';
			return;
		}
		editor.chain().focus().extendMarkRange('link').setLink({ href: trimmed }).run();
	}

	$effect(() => {
		const targetEl = mountEl;
		const frag = yXmlFragment;
		const aw = awareness;
		const isReadonly = readonly;
		const userName = user?.name ?? null;
		const userColor = user?.color ?? null;
		const currentUser = userName ? { name: userName, color: userColor ?? '#2563eb' } : null;
		const elId = id;
		const labelledBy = ariaLabelledBy;
		if (!targetEl) return;

		let cancelled = false;
		let createdEditor: any = null;

		void (async () => {
			const [
				{ Editor, Extension, Node },
				{ default: StarterKit },
				{ default: Placeholder },
			] = await Promise.all([
				import('@tiptap/core'),
				import('@tiptap/starter-kit'),
				import('@tiptap/extension-placeholder'),
			]);
			if (cancelled) return;

			const varCatalog = Array.isArray((globalThis as any)?.window?.iikiti?.config?.dynamicVariables)
				? (globalThis as any).window.iikiti.config.dynamicVariables
				: [];

			const extensions: any[] = [
				StarterKit.configure({
					undoRedo: frag ? false : undefined,
					link: {
						openOnClick: false,
						autolink: true,
						isAllowedUri: (url: string) => isAllowedLinkUrl(url),
						HTMLAttributes: { rel: 'noopener noreferrer' },
					},
				}),
				Placeholder.configure({ placeholder }),
				createDynamicVariableNode(Node, varCatalog),
			];

			if (frag) {
				const [{ default: Collaboration }, { yCursorPlugin }] = await Promise.all([
					import('@tiptap/extension-collaboration'),
					import('@tiptap/y-tiptap'),
				]);
				if (cancelled) return;

				extensions.push(Collaboration.configure({ fragment: frag }));
				if (aw) {
					const safeUser = {
						name: String(currentUser?.name ?? 'Editor'),
						color: safeHexColor(currentUser?.color),
					};
					aw.setLocalStateField?.('user', safeUser);
					const CaretExt = Extension.create({
						name: 'collaborationCaret',
						addProseMirrorPlugins() {
							return [
								yCursorPlugin(aw, {
									cursorBuilder(peer: { name?: string; color?: string }) {
										const cursor = document.createElement('span');
										cursor.className = 'collaboration-cursor__caret';
										cursor.style.borderColor = safeHexColor(peer?.color);
										const label = document.createElement('span');
										label.className = 'collaboration-cursor__label';
										label.style.backgroundColor = safeHexColor(peer?.color);
										label.textContent = String(peer?.name ?? 'Collaborator');
										cursor.appendChild(label);
										return cursor;
									},
								}),
							];
						},
					});
					extensions.push(CaretExt);
				}
			}

			const initialClean = sanitizeRichText(value);
			lastEmittedHtml = initialClean;
			const initialHydrated = tokensToHtml(initialClean, varCatalog, false);

			const attrs: Record<string, string> = {
				role: 'textbox',
				'aria-multiline': 'true',
			};
			if (elId) attrs.id = elId;
			if (labelledBy) attrs['aria-labelledby'] = labelledBy;

			createdEditor = new Editor({
				element: targetEl,
				editable: !isReadonly,
				extensions,
				editorProps: {
					attributes: attrs,
					handlePaste(_view: any, event: ClipboardEvent) {
						const plain = event.clipboardData?.getData('text/plain') ?? '';
						if (!containsDynamicVariableToken(plain)) return false;
						event.preventDefault();
						createdEditor?.commands.insertContent(tokensToHtml(plain, varCatalog, true));
						return true;
					},
				},
				content: frag ? undefined : initialHydrated,
				onUpdate: ({ editor: inst, transaction }) => {
					const clean = sanitizeRichText(htmlToTokens(inst.getHTML()));
					lastEmittedHtml = clean;
					refreshFormats(inst);
					// Skip emitting onchange for remote Yjs sync transactions so peer
					// keystrokes are not echoed back into blocksMap under ORIGIN_LOCAL.
					const ySyncMeta = transaction?.getMeta?.('y-sync$');
					if (frag && ySyncMeta?.isChangeOrigin) {
						return;
					}
					onchange?.(clean);
				},
				onSelectionUpdate: ({ editor: inst }) => refreshFormats(inst),
				onTransaction: ({ editor: inst }) => refreshFormats(inst),
			});

			if (cancelled) {
				createdEditor.destroy();
				return;
			}
			editor = createdEditor;
			refreshFormats(createdEditor);
		})();

		return () => {
			cancelled = true;
			if (createdEditor) {
				createdEditor.destroy();
			}
			if (editor === createdEditor) {
				editor = null;
			}
		};
	});

	$effect(() => {
		if (!editor || !yXmlFragment || !collabSynced) return;
		if (yXmlFragment.length === 0 && editor.isEmpty) {
			const next = sanitizeRichText(value);
			const varCatalog = Array.isArray((globalThis as any)?.window?.iikiti?.config?.dynamicVariables)
				? (globalThis as any).window.iikiti.config.dynamicVariables
				: [];
			const hydrated = tokensToHtml(next, varCatalog, false);
			if (next !== '') {
				if (ydoc && fragKey) {
					seedFragmentOnce(ydoc, fragKey, () => {
						if (yXmlFragment.length === 0 && editor?.isEmpty) {
							lastEmittedHtml = next;
							editor.commands.setContent(hydrated, { emitUpdate: false });
						}
					});
				} else {
					lastEmittedHtml = next;
					editor.commands.setContent(hydrated, { emitUpdate: false });
				}
			}
		}
	});

	$effect(() => {
		if (!editor || yXmlFragment) return;
		const next = sanitizeRichText(value);
		if (next !== lastEmittedHtml && next !== sanitizeRichText(htmlToTokens(editor.getHTML()))) {
			const varCatalog = Array.isArray((globalThis as any)?.window?.iikiti?.config?.dynamicVariables)
				? (globalThis as any).window.iikiti.config.dynamicVariables
				: [];
			lastEmittedHtml = next;
			editor.commands.setContent(tokensToHtml(next, varCatalog, false), { emitUpdate: false });
		}
	});
</script>

<div class="iikiti-richtext" class:iikiti-richtext--readonly={readonly}>
	{#if !readonly}
		<div class="iikiti-richtext__toolbar" role="toolbar" aria-label="Rich text formatting">
			<button type="button" aria-label="Bold" aria-pressed={Boolean(activeFormats.bold)} class:active={activeFormats.bold} onclick={() => editor?.chain().focus().toggleBold().run()}><strong>B</strong></button>
			<button type="button" aria-label="Italic" aria-pressed={Boolean(activeFormats.italic)} class:active={activeFormats.italic} onclick={() => editor?.chain().focus().toggleItalic().run()}><em>I</em></button>
			<button type="button" aria-label="Underline" aria-pressed={Boolean(activeFormats.underline)} class:active={activeFormats.underline} onclick={() => editor?.chain().focus().toggleUnderline().run()}><u>U</u></button>
			<button type="button" aria-label="Strikethrough" aria-pressed={Boolean(activeFormats.strike)} class:active={activeFormats.strike} onclick={() => editor?.chain().focus().toggleStrike().run()}><s>S</s></button>
			<button type="button" aria-label="Heading 2" aria-pressed={Boolean(activeFormats.h2)} class:active={activeFormats.h2} onclick={() => editor?.chain().focus().toggleHeading({ level: 2 }).run()}>H2</button>
			<button type="button" aria-label="Heading 3" aria-pressed={Boolean(activeFormats.h3)} class:active={activeFormats.h3} onclick={() => editor?.chain().focus().toggleHeading({ level: 3 }).run()}>H3</button>
			<button type="button" aria-label="Bullet list" aria-pressed={Boolean(activeFormats.bulletList)} class:active={activeFormats.bulletList} onclick={() => editor?.chain().focus().toggleBulletList().run()}>• List</button>
			<button type="button" aria-label="Ordered list" aria-pressed={Boolean(activeFormats.orderedList)} class:active={activeFormats.orderedList} onclick={() => editor?.chain().focus().toggleOrderedList().run()}>1. List</button>
			<button type="button" aria-label="Blockquote" aria-pressed={Boolean(activeFormats.blockquote)} class:active={activeFormats.blockquote} onclick={() => editor?.chain().focus().toggleBlockquote().run()}>“”</button>
			<button type="button" aria-label="Code" aria-pressed={Boolean(activeFormats.code)} class:active={activeFormats.code} onclick={() => editor?.chain().focus().toggleCode().run()}>&lt;/&gt;</button>
			<button type="button" aria-label="Link" aria-pressed={Boolean(activeFormats.link)} class:active={activeFormats.link} onclick={setLink}>Link</button>
			<button type="button" aria-label="Clear formatting" onclick={() => editor?.chain().focus().unsetAllMarks().clearNodes().run()}>Clear</button>
			<VariablePickerTrigger
				disabled={readonly}
				onInsert={(token, format, label) => {
					editor?.chain().focus().insertContent({ type: 'dynamicVariable', attrs: { token, format, label } }).run();
				}}
			/>
		</div>
	{/if}
	<div class="iikiti-richtext__surface" bind:this={mountEl}></div>
	{#if linkError}
		<p class="iikiti-richtext__error" role="alert" style="margin:0;padding:4px 8px;color:#b42318;font-size:0.8rem;">{linkError}</p>
	{/if}
</div>

<style>
	.iikiti-richtext {
		border: 1px solid var(--ik-panel-border, #d1d5db);
		border-radius: 6px;
		background: var(--ik-panel-bg, #ffffff);
		color: var(--ik-panel-text, #111827);
		overflow: hidden;
	}
	.iikiti-richtext__toolbar {
		display: flex;
		flex-wrap: wrap;
		gap: 4px;
		padding: 6px;
		border-bottom: 1px solid var(--ik-panel-border, #d1d5db);
		background: color-mix(in srgb, var(--ik-panel-text, #111827) 4%, var(--ik-panel-bg, #ffffff));
	}
	.iikiti-richtext__toolbar button {
		padding: 3px 7px;
		border: 1px solid transparent;
		border-radius: 4px;
		background: transparent;
		color: inherit;
		font-size: 0.82rem;
		cursor: pointer;
	}
	.iikiti-richtext__toolbar button.active {
		background: var(--ik-accent, #a6613c);
		color: #ffffff;
	}
	.iikiti-richtext__surface :global(.tiptap) {
		min-height: 120px;
		padding: 10px;
		outline: none;
		font-size: 0.95rem;
		line-height: 1.5;
	}
	.iikiti-richtext__surface :global(.tiptap p.is-editor-empty:first-child::before) {
		content: attr(data-placeholder);
		float: left;
		color: var(--ik-panel-text-muted, #6b7280);
		pointer-events: none;
		height: 0;
	}
	.iikiti-richtext__surface :global(.collaboration-cursor__caret) {
		border-left: 2px solid currentColor;
		margin-left: -1px;
		margin-right: -1px;
		pointer-events: none;
		position: relative;
		word-break: normal;
	}
	.iikiti-richtext__surface :global(.collaboration-cursor__label) {
		border-radius: 3px 3px 3px 0;
		color: #fff;
		font-size: 11px;
		font-weight: 600;
		left: -1px;
		line-height: normal;
		padding: 1px 4px;
		position: absolute;
		top: -1.4em;
		user-select: none;
		white-space: nowrap;
	}
</style>
