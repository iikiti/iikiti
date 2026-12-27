import { mount, unmount } from 'svelte';
import SideBySideTranslationDrawer from './SideBySideTranslationDrawer.svelte';

let drawerHost = null;
let drawerApp = null;

function closeDrawer() {
	if (drawerApp) {
		try { unmount(drawerApp); } catch {}
		drawerApp = null;
	}
	if (drawerHost) {
		drawerHost.remove();
		drawerHost = null;
	}
}

function openDrawer(focusBlockId = null) {
	closeDrawer();
	const doc = window.iikiti?.editor?.document;
	const ctx = doc?.getContext?.() ?? {};
	const objectType = ctx.objectType
		? String(ctx.objectType).toLowerCase()
		: (ctx.contextType === 'object' ? 'page' : (ctx.contextType ?? 'page'));
	const objectId = Number(ctx.contextId ?? 0);
	if (!objectId) return;

	drawerHost = document.createElement('div');
	drawerHost.className = 'iikiti-translation-drawer-host';
	document.body.appendChild(drawerHost);

	drawerApp = mount(SideBySideTranslationDrawer, {
		target: drawerHost,
		props: {
			objectType,
			objectId,
			focusBlockId,
			onClose: closeDrawer,
			onSelectBlock: (blockId) => {
				if (blockId) {
					doc?.select?.(blockId);
				}
			},
		},
	});
}

if (typeof window !== 'undefined') {
	window.iikiti?.whenReady?.('editor.toolbar', () => {
		window.iikiti.editor.toolbar.register({
			id: 'iikiti-translation-side-by-side',
			label: 'Translate',
			icon: 'languages',
			order: 42,
			allowReadOnly: false,
			run: () => openDrawer(null),
		});
	});
	window.iikiti?.whenReady?.('editor.blockActions', () => {
		window.iikiti.editor.blockActions.registerBlockAction({
			id: 'iikiti-translation-translate-block',
			label: 'Translate block…',
			icon: 'languages',
			order: 47,
			applies: (ctx) => Boolean(ctx?.node?.id),
			run: (ctx) => openDrawer(ctx.node?.id ?? null),
		});
	});
}
