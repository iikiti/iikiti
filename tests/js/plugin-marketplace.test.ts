import { describe, expect, test } from 'bun:test';

describe('Plugin Marketplace UI helpers & error contracts', () => {
	test('extracts rollback payload and error message from ApiClient err.body', () => {
		const err: any = new Error('422: Unprocessable Content');
		err.body = {
			success: false,
			error: 'Container rebuild failed during install of plugin "acme-broken".',
			message: 'Container rebuild failed during install of plugin "acme-broken".',
			result: {
				rolledBack: true,
				recoveryRebuildSucceeded: true,
				revertedMigrations: ['Acme\\Broken\\Migrations\\V1'],
			},
		};

		const body = err?.body ?? err?.data ?? err?.response ?? null;
		const result = body?.result ?? null;
		const message = body?.message ?? body?.detail ?? err?.message;

		expect(result?.rolledBack).toBe(true);
		expect(result?.revertedMigrations).toEqual(['Acme\\Broken\\Migrations\\V1']);
		expect(message).toContain('Container rebuild failed');
	});

	test('extracts sites from Hydra JSON-LD hydra:member responses', () => {
		const sitesRes: any = {
			'hydra:member': [
				{ id: 1, name: 'Main Site' },
				{ id: 2, name: 'Blog' },
			],
		};

		const list = Array.isArray(sitesRes?.['hydra:member'])
			? sitesRes['hydra:member']
			: (Array.isArray(sitesRes?.member) ? sitesRes.member : (Array.isArray(sitesRes) ? sitesRes : []));

		expect(list).toHaveLength(2);
		expect(list[0].name).toBe('Main Site');
	});

	test('filters effectiveConflicts by activateAfterInstall and selectedSiteIds', () => {
		const all = [
			{ site: '1', plugin: 'other', action: 'seo.meta' },
			{ site: '2', plugin: 'other', action: 'seo.meta' },
		];

		const compute = (mode: string, activateAfterInstall: boolean, selectedSiteIds: string[]) => {
			if (mode === 'install' && !activateAfterInstall) return [];
			if (selectedSiteIds.length > 0) {
				return all.filter((c) => selectedSiteIds.includes(String(c.site)));
			}
			return all;
		};

		expect(compute('install', false, [])).toEqual([]);
		expect(compute('install', true, ['3'])).toEqual([]);
		expect(compute('install', true, ['2'])).toHaveLength(1);
		expect(compute('install', true, [])).toHaveLength(2);
	});
});
