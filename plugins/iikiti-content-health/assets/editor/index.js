import { mount, unmount } from 'svelte';
import PrePublishChecklistModal from './PrePublishChecklistModal.svelte';
import { runWcagChecks } from './wcag/checks.js';

function getContentHealthConfig() {
	return (typeof window !== 'undefined' ? window.iikiti?.config?.contentHealth : null) ?? { wcagMode: 'advisory' };
}

function jumpToBlock(blockId) {
	if (!blockId || typeof window === 'undefined') return;
	window.iikiti?.editor?.document?.select?.(blockId);
	const el = document.querySelector(`[data-block-id="${CSS.escape(blockId)}"]`);
	if (el && typeof el.scrollIntoView === 'function') {
		el.scrollIntoView({ behavior: 'smooth', block: 'center' });
	}
}

function openChecklistModal(findings, { strict = false, mode = 'prepublish' } = {}) {
	return new Promise((resolve) => {
		const host = document.createElement('div');
		document.body.appendChild(host);
		let app = null;
		const cleanup = (outcome) => {
			if (app) {
				try { unmount(app); } catch {}
				app = null;
			}
			host.remove();
			resolve(outcome);
		};
		app = mount(PrePublishChecklistModal, {
			target: host,
			props: {
				findings,
				strict,
				mode,
				onSelectBlock: (blockId) => {
					cleanup('cancel');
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

	// 1. Pre-publish WCAG 2.2 AA hook
	w.iikiti.whenReady?.('editor.prePublish', () => {
		w.iikiti.editor.prePublish.register({
			id: 'iikiti-content-health-wcag',
			order: 20,
			run: async (ctx) => {
				const cfg = getContentHealthConfig();
				if (cfg.wcagMode === 'off') return { status: 'pass' };
				const canvas = document.querySelector('.iikiti-editor__canvas') ?? document.body;
				const tree = ctx?.tree ?? w.iikiti.editor?.document?.getTree?.() ?? {};
				const findings = runWcagChecks(tree, canvas);
				if (findings.length === 0) return { status: 'pass' };

				const strict = cfg.wcagMode === 'strict';
				const outcome = await openChecklistModal(findings, { strict, mode: 'prepublish' });
				if (outcome === 'proceed' && !(strict && findings.some((f) => f.severity === 'error'))) {
					return { status: 'warn', acknowledgeWarnings: true };
				}
				return { status: 'block', summary: 'Publishing cancelled due to WCAG 2.2 AA findings.' };
			},
		});
	});

	// 2. On-demand toolbar button
	w.iikiti.whenReady?.('editor.toolbar', () => {
		w.iikiti.editor.toolbar.register({
			id: 'iikiti-content-health-check',
			label: 'Content Health',
			icon: 'shield-check',
			order: 65,
			allowReadOnly: true,
			run: async () => {
				const cfg = getContentHealthConfig();
				const canvas = document.querySelector('.iikiti-editor__canvas') ?? document.body;
				const tree = w.iikiti.editor?.document?.getTree?.() ?? {};
				const findings = runWcagChecks(tree, canvas);
				await openChecklistModal(findings, { strict: cfg.wcagMode === 'strict', mode: 'inspect' });
			},
		});
	});

	// 3. Per-page review cadence override settings tab
	w.iikiti.whenReady?.('editor.sidebar', () => {
		const sidebar = w.iikiti.editor?.sidebar;
		if (!sidebar?.registerSettingsSection) return;
		sidebar.registerSettingsSection({
			id: 'iikiti-content-health-review',
			label: 'Content Health',
			icon: 'shield-check',
			order: 45,
			targetTypes: ['page'],
			build: () => [
				{
					kind: 'group',
					id: 'review-cadence',
					label: 'Review cadence override',
					nodes: [
						{
							kind: 'field',
							path: 'settings',
							field: {
								key: 'iikiti_content_health_cadence_override_days',
								label: 'Review cadence (days)',
								type: 'select',
								options: [
									{ value: '', label: 'Inherit site / policy default' },
									{ value: '0', label: 'Exempt (never schedule review)' },
									{ value: '30', label: 'Every 30 days' },
									{ value: '90', label: 'Every 90 days' },
									{ value: '180', label: 'Every 180 days' },
									{ value: '365', label: 'Every 365 days' },
								],
							},
						},
					],
				},
			],
		});
	});
}

registerEditorIntegration();
