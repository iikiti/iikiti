import { describe, expect, test } from 'bun:test';
import {
	canConfirmPluginAction,
	computeEffectiveConflicts,
} from '../../assets/svelte/admin/routes/plugins/pluginPreviewHelpers';

describe('Plugin Marketplace UI helpers & error contracts', () => {
	test('extracts rollback payload and error message from ApiClient err.body', () => {
		const err: any = {
			message: 'HTTP 422',
			body: {
				success: false,
				message: 'Container rebuild failed after installing plugin "acme-bad". All changes were automatically rolled back.',
				result: {
					rolledBack: true,
					recoveryRebuildSucceeded: true,
					revertedMigrations: ['Acme\\Bad\\Migrations\\Version20261216000001'],
					unrevertedMigrations: [],
				},
			},
		};

		const body = err?.body ?? err?.data ?? err?.response ?? null;
		const result = body?.result ?? null;
		const rollbackInfo = result?.rolledBack ? result : null;
		const errorMessage = body?.message ?? body?.detail ?? err?.message;

		expect(rollbackInfo).not.toBeNull();
		expect(rollbackInfo.recoveryRebuildSucceeded).toBe(true);
		expect(rollbackInfo.revertedMigrations).toHaveLength(1);
		expect(errorMessage).toContain('automatically rolled back');
	});

	test('filters effectiveConflicts by activateAfterInstall and selectedSiteIds', () => {
		const preview = {
			conflicts: [
				{ site: '1', plugin: 'other-seo', action: 'seo.meta' },
				{ site: '2', plugin: 'other-seo', action: 'seo.meta' },
			],
		};

		expect(computeEffectiveConflicts(preview, 'install', false, [])).toEqual([]);
		expect(computeEffectiveConflicts(preview, 'install', true, [])).toHaveLength(2);
		expect(computeEffectiveConflicts(preview, 'install', true, ['2'])).toEqual([
			{ site: '2', plugin: 'other-seo', action: 'seo.meta' },
		]);
		expect(computeEffectiveConflicts(preview, 'enable', false, ['1'])).toEqual([
			{ site: '1', plugin: 'other-seo', action: 'seo.meta' },
		]);
	});

	test('primaryCategoryConflict unconditionally disables confirmation even with forceConflicts=true', () => {
		const blockedPreview = {
			conflicts: [],
			primaryCategoryConflict: {
				plugin: 'iikiti-ecommerce-stripe',
				pluginName: 'Stripe',
				category: 'ecommerce.payment.stripe',
			},
		};

		expect(canConfirmPluginAction(blockedPreview, [], true, false, false)).toBe(false);
		expect(canConfirmPluginAction(blockedPreview, [], false, false, false)).toBe(false);

		const okPreview = { conflicts: [], primaryCategoryConflict: null };
		expect(canConfirmPluginAction(okPreview, [], false, false, false)).toBe(true);
		expect(canConfirmPluginAction(okPreview, [{ site: '1', plugin: 'a', action: 'x' }], false, false, false)).toBe(false);
		expect(canConfirmPluginAction(okPreview, [{ site: '1', plugin: 'a', action: 'x' }], true, false, false)).toBe(true);
	});
});
