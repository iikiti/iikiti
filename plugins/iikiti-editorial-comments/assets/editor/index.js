import { mount, unmount } from 'svelte';
import { get } from 'svelte/store';
import EditorialCommentsPanel from './EditorialCommentsPanel.svelte';
import UnresolvedThreadsModal from './UnresolvedThreadsModal.svelte';
import {
	counts,
	activeBlockAnchor,
	scopeFilter,
	statusFilter,
	composerRequested,
	refreshThreads,
	fetchOpenThreads,
	jumpToBlock,
} from './EditorialCommentsStore.js';

const PANEL_ID = 'editorial-comments';

function getConfig() {
	return (typeof window !== 'undefined' ? window.iikiti?.config?.editorialComments : null) ?? {
		enabled: true,
		policy: 'warn',
		openThreadCount: 0,
	};
}

function openUnresolvedModal(openThreads, blocking) {
	return new Promise((resolve) => {
		const previousFocus = typeof document !== 'undefined' ? document.activeElement : null;
		const host = document.createElement('div');
		document.body.appendChild(host);
		let app = null;
		const cleanup = (outcome) => {
			if (app) {
				try { unmount(app); } catch {}
				app = null;
			}
			host.remove();
			if (previousFocus && typeof previousFocus.focus === 'function') {
				try { previousFocus.focus(); } catch {}
			}
			resolve(outcome);
		};
		app = mount(UnresolvedThreadsModal, {
			target: host,
			props: {
				threads: openThreads,
				blocking,
				onJump: (blockId) => {
					cleanup('cancel');
					activeBlockAnchor.set({ id: blockId, label: `Block ${blockId}` });
					scopeFilter.set('block');
					window.iikiti?.editor?.sidebar?.setSidebarMode?.(PANEL_ID);
					jumpToBlock(blockId);
				},
				onProceed: () => cleanup('proceed'),
				onCancel: () => cleanup('cancel'),
			},
		});
	});
}

function registerEditorIntegration() {
	const w = typeof window !== 'undefined' ? window : null;
	if (!w?.iikiti) return;

	// 1. Register dockable sidebar panel & handle deep-link params
	w.iikiti.whenReady?.('editor.sidebar', () => {
		w.iikiti.editor.sidebar.registerSidebarPanel?.({
			id: PANEL_ID,
			label: 'Review Comments',
			icon: 'message-square',
			order: 40,
			component: EditorialCommentsPanel,
		});

		const params = new URLSearchParams(w.location.search);
		if (params.get('panel') === PANEL_ID || params.has('thread') || params.has('block')) {
			w.iikiti.editor.sidebar.setSidebarMode?.(PANEL_ID);
		}
	});

	// 2. Register block badges (shows open review thread counts in top-left of blocks)
	w.iikiti.whenReady?.('editor.sidebar', () => {
		w.iikiti.editor.blockBadges?.register?.({
			id: 'iikiti-editorial-comments',
			priority: 10,
			provide: (node) => {
				const byBlock = get(counts)?.byBlock ?? {};
				const openCount = Number(byBlock[node.id] ?? 0);
				if (openCount <= 0) return [];
				return [
					{
						id: `ec-${node.id}`,
						label: `Comments: ${openCount}`,
						title: `${openCount} open review thread${openCount === 1 ? '' : 's'}`,
						tone: 'warning',
						onClick: () => {
							activeBlockAnchor.set({ id: node.id, label: `${node.type}` });
							scopeFilter.set('block');
							statusFilter.set('open');
							w.iikiti.editor.sidebar.setSidebarMode?.(PANEL_ID);
						},
					},
				];
			},
		});
	});

	// 3. Register toolbar toggle button (allowed even in exclusive-lock read-only mode)
	w.iikiti.whenReady?.('editor.toolbar', () => {
		w.iikiti.editor.toolbar.register({
			id: 'iikiti-editorial-comments-toggle',
			label: 'Comments',
			icon: 'message-square',
			order: 60,
			allowReadOnly: true,
			run: () => {
				const sidebar = w.iikiti.editor?.sidebar;
				if (!sidebar?.setSidebarMode) return;
				const currentMode = sidebar.sidebarMode ? get(sidebar.sidebarMode) : 'blocks';
				sidebar.setSidebarMode(currentMode === PANEL_ID ? 'blocks' : PANEL_ID);
			},
		});
	});

	// 4. Register block context-menu action (auto-opens composer)
	w.iikiti.whenReady?.('editor.blockActions', () => {
		w.iikiti.editor.blockActions.registerBlockAction({
			id: 'iikiti-editorial-comments-add',
			label: 'Add review comment',
			icon: 'message-square',
			order: 85,
			applies: (ctx) => Boolean(ctx?.node?.id),
			run: (ctx) => {
				activeBlockAnchor.set({
					id: ctx.node.id,
					label: String(ctx.node.type ?? 'Block'),
				});
				scopeFilter.set('block');
				statusFilter.set('open');
				composerRequested.set(true);
				w.iikiti.editor.sidebar?.setSidebarMode?.(PANEL_ID);
			},
		});
	});

	// 5. Subscribe to lightweight Yjs collab signal channel
	w.iikiti.whenReady?.('editor.collab', () => {
		w.iikiti.editor.collab.onSignal?.('editorial_comments', () => {
			void refreshThreads();
		});
	});

	// 6. Pre-publish warn/block UX hook (fetches open threads directly, independent of UI filter)
	w.iikiti.whenReady?.('editor.prePublish', () => {
		w.iikiti.editor.prePublish.register({
			id: 'iikiti-editorial-comments',
			order: 30,
			run: async () => {
				const cfg = getConfig();
				if (cfg.policy === 'off') return { status: 'pass' };
				const openThreads = await fetchOpenThreads();
				if (openThreads.length === 0) return { status: 'pass' };

				const blocking = cfg.policy === 'block';
				const outcome = await openUnresolvedModal(openThreads, blocking);
				if (!blocking && outcome === 'proceed') {
					return { status: 'warn', acknowledgeWarnings: true };
				}
				return {
					status: 'block',
					summary: `${openThreads.length} unresolved editorial review thread(s).`,
				};
			},
		});
	});

	// Initial badge preload
	void refreshThreads();
}

registerEditorIntegration();
