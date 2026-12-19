import { describe, expect, test } from 'bun:test';
import {
	buildExportHeaders,
	countRules,
	createDefaultRule,
	createEmptyGroup,
	isConditionGroup,
	type ExportFieldMeta,
} from '../../assets/svelte/shared/lib/exportClient';

describe('exportClient helpers', () => {
	const sampleFields: ExportFieldMeta[] = [
		{
			key: 'title',
			label: 'Title',
			type: 'string',
			filterable: true,
			defaultSelected: true,
			enumValues: [],
			operators: [{ value: 'contains', label: 'contains', unary: false, multi: false }],
		},
		{
			key: 'is_published',
			label: 'Published',
			type: 'bool',
			filterable: true,
			defaultSelected: true,
			enumValues: [],
			operators: [{ value: 'eq', label: 'equals', unary: false, multi: false }],
		},
	];

	test('countRules counts nested condition rules accurately', () => {
		const root = createEmptyGroup('and');
		root.items.push(createDefaultRule(sampleFields));
		const nested = createEmptyGroup('or');
		nested.items.push({ field: 'is_published', operator: 'eq', value: true });
		nested.items.push({ field: 'title', operator: 'contains', value: 'expo' });
		root.items.push(nested);

		expect(isConditionGroup(nested)).toBe(true);
		expect(countRules(root)).toBe(3);
	});

	test('buildExportHeaders forwards X-AUTH-TOKEN and X-SITE-HOST', () => {
		const headers = buildExportHeaders({
			getToken: () => 'tok_123',
			getSiteHost: () => 'site.example.test',
		});
		expect(headers).toEqual({
			'X-AUTH-TOKEN': 'tok_123',
			'X-SITE-HOST': 'site.example.test',
		});
	});

	test('createDefaultRule initializes bool and enum values safely', () => {
		const boolRule = createDefaultRule([sampleFields[1]]);
		expect(boolRule).toEqual({ field: 'is_published', operator: 'eq', value: true });

		const enumRule = createDefaultRule([
			{
				key: 'status',
				label: 'Status',
				type: 'enum',
				filterable: true,
				defaultSelected: true,
				enumValues: ['draft', 'published'],
				operators: [{ value: 'eq', label: 'equals', unary: false, multi: false }],
			},
		]);
		expect(enumRule).toEqual({ field: 'status', operator: 'eq', value: 'draft' });
	});
});
