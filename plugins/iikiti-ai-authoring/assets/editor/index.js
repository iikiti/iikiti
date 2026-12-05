import { mount, unmount } from 'svelte';
import AiAuthoringModal from './AiAuthoringModal.svelte';

let modalHost = null;
let modalApp = null;

function closeModal() {
	if (modalApp) {
		unmount(modalApp);
		modalApp = null;
	}
	if (modalHost) {
		modalHost.remove();
		modalHost = null;
	}
}

function openModal(initialOptions = {}) {
	closeModal();
	const docApi = window.iikiti?.editor?.document;
	if (!docApi) return;

	modalHost = document.createElement('div');
	modalHost.className = 'iikiti-ai-authoring-host';
	document.body.appendChild(modalHost);

	modalApp = mount(AiAuthoringModal, {
		target: modalHost,
		props: {
			docApi,
			initialMode: initialOptions.mode ?? 'append_region',
			initialRegionId: initialOptions.regionId ?? docApi.getActiveRegion() ?? 'main',
			initialTargetBlockId: initialOptions.targetBlockId ?? null,
			onClose: closeModal,
		},
	});
}

function registerAiAuthoringEditor() {
	const editor = window.iikiti?.editor;
	if (!editor) return;

	editor.toolbar?.register({
		id: 'iikiti-ai-authoring-open',
		label: 'AI Author',
		icon: 'sparkles',
		order: 40,
		run: (ctx) => {
			openModal({
				mode: ctx?.selected ? 'refactor_block' : 'append_region',
				regionId: ctx?.activeRegion ?? 'main',
				targetBlockId: ctx?.selected ?? null,
			});
		},
	});

	editor.blockActions?.registerBlockAction({
		id: 'iikiti-ai-authoring-refactor',
		label: 'Refactor with AI…',
		icon: 'sparkles',
		order: 45,
		applies: (ctx) => Boolean(ctx?.node),
		run: (ctx) => {
			openModal({
				mode: 'refactor_block',
				regionId: ctx.regionId,
				targetBlockId: ctx.node?.id ?? null,
			});
		},
	});

	editor.blockActions?.registerBlockAction({
		id: 'iikiti-ai-authoring-generate',
		label: 'Generate section with AI…',
		icon: 'sparkles',
		order: 46,
		applies: (ctx) => !ctx?.node || ctx.parentId === null,
		run: (ctx) => {
			openModal({
				mode: 'append_region',
				regionId: ctx.regionId ?? 'main',
				targetBlockId: null,
			});
		},
	});
}

if (typeof window !== 'undefined') {
	const whenReady = window.iikiti?.whenReady;
	if (typeof whenReady === 'function') {
		Promise.all([
			whenReady('editor.toolbar'),
			whenReady('editor.blockActions'),
			whenReady('editor.document'),
		]).then(registerAiAuthoringEditor).catch(() => {});
	} else {
		registerAiAuthoringEditor();
	}
}
