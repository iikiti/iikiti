import { describe, expect, it } from 'bun:test';
import {
	canConfirmPluginAction,
	computeEffectiveConflicts,
	getConfirmDisabledReason,
	isExternalPreview,
	requiresExternalWarningAck,
} from './pluginPreviewHelpers';

describe('pluginPreviewHelpers (external plugins)', () => {
	it('detects external previews from security metadata', () => {
		expect(isExternalPreview({ security: { isExternal: true } })).toBe(true);
		expect(isExternalPreview({ security: { source: 'external_git' } })).toBe(true);
		expect(isExternalPreview({ security: { source: 'external_archive' } })).toBe(true);
		expect(isExternalPreview({ security: { state: 'unverified_external' } })).toBe(true);
		expect(isExternalPreview({ security: { source: 'iikiti_store', state: 'published' } })).toBe(false);
	});

	it('requires warning acknowledgement only for external install and update modes', () => {
		const externalPreview = { security: { isExternal: true, source: 'external_git', state: 'unverified_external' } };
		expect(requiresExternalWarningAck(externalPreview, 'install')).toBe(true);
		expect(requiresExternalWarningAck(externalPreview, 'update')).toBe(true);
		expect(requiresExternalWarningAck(externalPreview, 'enable')).toBe(false);

		expect(canConfirmPluginAction(externalPreview, [], false, false, false, false, 'install')).toBe(false);
		expect(canConfirmPluginAction(externalPreview, [], false, false, false, true, 'install')).toBe(true);
		expect(canConfirmPluginAction(externalPreview, [], false, false, false, false, 'enable')).toBe(true);
	});

	it('computes effective conflicts and blocks confirmation until overridden', () => {
		const preview = {
			security: { isExternal: false, source: 'iikiti_store', state: 'published' },
			conflicts: [
				{ site: '1', plugin: 'other-a', action: 'foo' },
				{ site: '2', plugin: 'other-b', action: 'bar' },
			],
		};

		expect(computeEffectiveConflicts(preview, 'install', false, [])).toEqual([]);
		expect(computeEffectiveConflicts(preview, 'install', true, ['1'])).toEqual([
			{ site: '1', plugin: 'other-a', action: 'foo' },
		]);

		const conflicts = computeEffectiveConflicts(preview, 'enable', true, []);
		expect(canConfirmPluginAction(preview, conflicts, false, false, false)).toBe(false);
		expect(canConfirmPluginAction(preview, conflicts, true, false, false)).toBe(true);
		expect(getConfirmDisabledReason(preview, conflicts, false, false, 'enable')).toContain('override action conflicts');
	});

	it('blocks confirmation on primary category conflicts and reports disabled reason', () => {
		const preview = {
			security: { isExternal: true },
			primaryCategoryConflict: { plugin: 'existing', pluginName: 'Existing', category: 'content.widget' },
		};
		expect(canConfirmPluginAction(preview, [], true, false, false, true, 'install')).toBe(false);
		expect(getConfirmDisabledReason(preview, [], true, true, 'install')).toContain('primary category conflict');
	});
});
