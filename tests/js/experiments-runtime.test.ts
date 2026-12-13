import { describe, expect, test } from 'bun:test';
import { evaluateClientRule, readUrlUtmParams } from '../../plugins/iikiti-experiments/assets/frontend/experiments-runtime.ts';

describe('iikiti-experiments client personalization runtime', () => {
	test('extracts UTM parameters from query string', () => {
		const utm = readUrlUtmParams('?utm_source=newsletter&utm_campaign=winter&foo=bar');
		expect(utm).toEqual({ utm_source: 'newsletter', utm_campaign: 'winter' });
	});

	test('evaluates locale (including script-tagged BCP 47) and UTM rules', () => {
		const ctx = { locale: 'zh-Hans-CN', utm: { utm_source: 'partner' } };
		expect(evaluateClientRule({
			all: [
				{ field: 'locale.language', op: 'eq', value: 'zh' },
				{ field: 'locale.region', op: 'eq', value: 'cn' },
				{ field: 'utm.utm_source', op: 'in', value: ['partner', 'email'] },
			],
		}, ctx)).toBe(true);
		expect(evaluateClientRule({ field: 'user_group', op: 'eq', value: '7' }, ctx)).toBe(false);
	});

	test('fails closed when rule nesting exceeds max depth', () => {
		let rule: Record<string, unknown> = { field: 'locale.language', op: 'eq', value: 'en' };
		for (let i = 0; i < 12; i++) {
			rule = { all: [rule] };
		}
		expect(evaluateClientRule(rule, { locale: 'en', utm: {} })).toBe(false);
	});
});
