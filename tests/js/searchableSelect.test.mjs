import { describe, expect, test } from 'bun:test';
import {
	filterSearchableOptions,
	groupSearchableOptions,
} from '../../assets/svelte/shared/lib/searchableSelect.ts';

describe('searchableSelect helpers', () => {
	const options = [
		{
			value: 'public_sitemap',
			label: 'PublicDiscoveryController::sitemap',
			badge: 'public_sitemap',
			description: '/sitemap.xml',
			group: 'ContentOptimization',
			keywords: ['PublicDiscoveryController', 'sitemap', 'public_sitemap', '/sitemap.xml'],
		},
		{
			value: 'home',
			label: 'HomeController::index',
			badge: 'home',
			description: '/',
			group: 'Core CMS',
			keywords: ['HomeController', 'index', 'home', '/'],
		},
	];

	test('filters across controller name, method name, route name, and path', () => {
		expect(filterSearchableOptions(options, '')).toHaveLength(2);
		expect(filterSearchableOptions(options, 'PublicDiscoveryController')).toHaveLength(1);
		expect(filterSearchableOptions(options, 'sitemap.xml')).toHaveLength(1);
		expect(filterSearchableOptions(options, 'HomeController index')).toHaveLength(1);
		expect(filterSearchableOptions(options, 'nonexistent')).toHaveLength(0);
	});

	test('groups options preserving group names', () => {
		const grouped = groupSearchableOptions(options);
		expect(grouped).toHaveLength(2);
		expect(grouped[0].group).toBe('ContentOptimization');
		expect(grouped[1].group).toBe('Core CMS');
	});
});
