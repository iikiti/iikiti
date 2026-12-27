import { mount, unmount } from 'svelte';
import PrePublishChecklistModal from './PrePublishChecklistModal.svelte';
import BrandCompliancePanel from './BrandCompliancePanel.svelte';
import { runWcagChecks } from './wcag/checks.js';
import { runBrandComplianceChecks } from './brandLint/engine.js';

function getContentHealthConfig() {
	return (typeof window !== 'undefined' ? window.iikiti?.config?.contentHealth : null) ?? { wcagMode: 'advisory', brandCompliance: { mode: 'off' } };
}

function getBrandConfig() {
	return getContentHealthConfig().brandCompliance ?? { mode: 'off' };
}

function jumpToBlock(blockId) {
	if (!blockId || typeof window === 'undefined') return;
	window.iikiti?.editor?.document?.select?.(blockId);
	const el = document.querySelector(`[data-block-id="${CSS.escape(blockId)}"]`);
	if (el && typeof el.scrollIntoView === 'function') {
		const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
		el.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
	}
}

function openChecklistModal(findings, { strict = false, mode = 'prepublish', canOverride = false, allowPiiOverride = false, onOverrideRecorded = () => {} } = {}) {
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
				canOverride,
				allowPiiOverride,
				onOverrideRecorded,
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

	let cachedBrandByBlock = new Map();
	let sessionOverriddenCodes = new Set();
	let badgeTimer = null;

	function recomputeBrandBadges() {
		const brandCfg = getBrandConfig();
		if (brandCfg.mode === 'off') {
			cachedBrandByBlock = new Map();
			return;
		}
		const doc = w.iikiti.editor?.document;
		const tree = doc?.getTree?.() ?? {};
		const ctx = doc?.getContext?.() ?? {};
		const report = runBrandComplianceChecks(tree, brandCfg, {
			locale: ctx.contentLocale ?? '',
			contentType: ctx.contextType ?? 'page',
		});
		const next = new Map();
		for (const f of report.findings) {
			if (!f.blockId) continue;
			const cur = next.get(f.blockId) ?? { errors: 0, warnings: 0 };
			if (f.severity === 'error') cur.errors++;
			else cur.warnings++;
			next.set(f.blockId, cur);
		}
		cachedBrandByBlock = next;
		w.iikiti.editor?.blockBadges?.refresh?.();
	}

	// 1. Pre-publish WCAG 2.2 AA + Brand Voice & Regulatory hook
	w.iikiti.whenReady?.('editor.prePublish', () => {
		w.iikiti.editor.prePublish.register({
			id: 'iikiti-content-health-wcag',
			order: 20,
			run: async (ctx) => {
				const cfg = getContentHealthConfig();
				const brandCfg = getBrandConfig();
				const canvas = document.querySelector('.iikiti-editor__canvas') ?? document.body;
				const tree = ctx?.tree ?? w.iikiti.editor?.document?.getTree?.() ?? {};
				const docCtx = w.iikiti.editor?.document?.getContext?.() ?? {};

				const wcagFindings = cfg.wcagMode === 'off' ? [] : runWcagChecks(tree, canvas);
				const brandReport = brandCfg.mode === 'off'
					? { findings: [] }
					: runBrandComplianceChecks(tree, brandCfg, {
						locale: docCtx.contentLocale ?? '',
						contentType: docCtx.contextType ?? 'page',
					});

				const findings = [...wcagFindings, ...brandReport.findings];
				if (findings.length === 0) return { status: 'pass' };

				const strictWcag = cfg.wcagMode === 'strict' && wcagFindings.some((f) => f.severity === 'error');
				const unresolvedBrandErrors = brandReport.findings.filter((f) => f.severity === 'error' && !sessionOverriddenCodes.has(f.code));
				const strictBrand = brandCfg.mode === 'strict' && unresolvedBrandErrors.length > 0;
				const strict = strictWcag || strictBrand;

				let overriddenDuringModal = false;
				const outcome = await openChecklistModal(findings, {
					strict,
					mode: 'prepublish',
					canOverride: !!brandCfg.canOverride && strictBrand,
					allowPiiOverride: !!brandCfg.allowPiiOverride,
					onOverrideRecorded: (codes) => {
						for (const c of codes) sessionOverriddenCodes.add(c);
						overriddenDuringModal = true;
					},
				});
				if (outcome === 'proceed' && (!strict || (overriddenDuringModal && !strictWcag))) {
					return { status: 'warn', acknowledgeWarnings: true };
				}
				return { status: 'block', summary: 'Publishing cancelled due to Content Health findings.' };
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
				const brandCfg = getBrandConfig();
				const canvas = document.querySelector('.iikiti-editor__canvas') ?? document.body;
				const tree = w.iikiti.editor?.document?.getTree?.() ?? {};
				const docCtx = w.iikiti.editor?.document?.getContext?.() ?? {};
				const wcagFindings = cfg.wcagMode === 'off' ? [] : runWcagChecks(tree, canvas);
				const brandReport = brandCfg.mode === 'off'
					? { findings: [] }
					: runBrandComplianceChecks(tree, brandCfg, {
						locale: docCtx.contentLocale ?? '',
						contentType: docCtx.contextType ?? 'page',
					});
				await openChecklistModal([...wcagFindings, ...brandReport.findings], {
					strict: cfg.wcagMode === 'strict' || brandCfg.mode === 'strict',
					mode: 'inspect',
					canOverride: !!brandCfg.canOverride,
					allowPiiOverride: !!brandCfg.allowPiiOverride,
				});
			},
		});
	});

	// 3. Per-page review cadence override settings tab + dockable Brand & Compliance sidebar panel + block badges
	w.iikiti.whenReady?.('editor.sidebar', () => {
		const sidebar = w.iikiti.editor?.sidebar;
		if (sidebar?.registerSidebarPanel) {
			sidebar.registerSidebarPanel({
				id: 'brand-compliance',
				label: 'Brand & Compliance',
				icon: 'shield-check',
				component: BrandCompliancePanel,
				order: 45,
			});
		}

		if (w.iikiti.editor?.blockBadges?.register) {
			w.iikiti.editor.blockBadges.register({
				id: 'iikiti-content-health-brand',
				priority: 20,
				provide: (node) => {
					const entry = node?.id ? cachedBrandByBlock.get(node.id) : null;
					if (!entry || (entry.errors === 0 && entry.warnings === 0)) return [];
					return [
						{
							id: 'iikiti-brand-lint',
							label: entry.errors > 0 ? `${entry.errors} compliance` : `${entry.warnings} style`,
							tone: entry.errors > 0 ? 'danger' : 'warning',
							title: `${entry.errors} error(s), ${entry.warnings} warning(s)`,
							onClick: () => sidebar?.setSidebarMode?.('brand-compliance'),
						},
					];
				},
			});
		}

		if (sidebar?.registerSettingsSection) {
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
		}
	});

	// 4. Subscribe to live tree changes for debounced canvas badges
	w.iikiti.whenReady?.('editor.document', () => {
		recomputeBrandBadges();
		w.iikiti.editor?.document?.subscribeTree?.(() => {
			clearTimeout(badgeTimer);
			badgeTimer = setTimeout(recomputeBrandBadges, 250);
		});
	});
}

registerEditorIntegration();
