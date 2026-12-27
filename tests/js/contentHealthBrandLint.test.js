import { describe, expect, test } from 'bun:test';
import {
	isValidPaymentCard,
	isValidIban,
	runBrandComplianceChecks,
} from '../../plugins/iikiti-content-health/assets/editor/brandLint/engine.js';

describe('Content Health Brand Compliance JS mirror', () => {
	test('validates payment cards with Luhn checksum and masks output', () => {
		expect(isValidPaymentCard('4532015112830366')).toBe(true);
		expect(isValidPaymentCard('4532015112830367')).toBe(false);

		const tree = { main: [{ id: 'blk_1', type: 'text', content: { content: '<p>Card 4532-0151-1283-0366</p>' }, children: [] }] };
		const report = runBrandComplianceChecks(tree, { mode: 'strict', piiEnabled: true });
		expect(report.hasPiiErrors).toBe(true);
		expect(report.findings[0].matchedText).toBe('****-****-****-0366');
		expect(report.findings[0].message).not.toContain('4532');
	});

	test('validates IBAN mod-97 checksum', () => {
		expect(isValidIban('GB82 WEST 1234 5698 7654 32')).toBe(true);
		expect(isValidIban('GB82 WEST 1234 5698 7654 33')).toBe(false);
	});

	test('flags banned glossary terms, prohibited claims, missing disclaimers, and tone issues', () => {
		const tree = {
			main: [{
				id: 'blk_2',
				type: 'text',
				content: { content: '<p>We leverage synergy to deliver AMAZING guaranteed returns in a sentence that keeps going well past the limit.</p>' },
				children: [],
			}],
		};
		const report = runBrandComplianceChecks(tree, {
			mode: 'advisory',
			piiEnabled: true,
			glossaryTerms: [{ id: 1, phrase: 'leverage', preferredReplacement: 'use', ruleType: 'banned', severity: 'warning', category: 'terminology', enabled: true }],
			regulatoryRules: [{ id: 2, name: 'No Guarantee', ruleKind: 'prohibited_claim', severity: 'error', contentType: '*', triggerPhrases: ['guaranteed returns'], enabled: true }],
			styleGuides: [{ enabled: true, locale: '', maxSentenceWords: 12, disallowAllCaps: true }],
		});

		const codes = report.findings.map((f) => f.code);
		expect(codes).toContain('glossary_terminology_1');
		expect(codes).toContain('reg_prohibited_2');
		expect(codes).toContain('tone_all_caps');
		expect(codes).toContain('tone_long_sentence');
	});

	test('catches mixed-case case_sensitive glossary term even when canonical casing appears first', () => {
		const tree = { main: [{ id: 'blk_1', type: 'text', content: { content: '<p>iikiti CMS works with iikiti cms.</p>' }, children: [] }] };
		const report = runBrandComplianceChecks(tree, {
			mode: 'advisory',
			glossaryTerms: [{ id: 5, phrase: 'iikiti CMS', ruleType: 'case_sensitive', severity: 'error', category: 'brand', enabled: true }],
		});
		expect(report.findings).toHaveLength(1);
		expect(report.findings[0].matchedText).toBe('iikiti cms');
		expect(report.findings[0].suggestion).toBe('iikiti CMS');
	});

	test('separates adjacent block tags, detects lowercase IBAN, and respects path-prefix boundaries', () => {
		const tree = { main: [{ id: 'blk_1', type: 'text', content: { content: '<p>SSN</p><p>123-45-6789</p><p>gb82 west 1234 5698 7654 32</p>' }, children: [] }] };
		const report = runBrandComplianceChecks(tree, { mode: 'strict', piiEnabled: true });
		const codes = report.findings.map((f) => f.code);
		expect(codes).toContain('pii_ssn');
		expect(codes).toContain('pii_iban');

		const regCfg = {
			mode: 'strict',
			regulatoryRules: [{ id: 9, name: 'Invest', ruleKind: 'prohibited_claim', severity: 'error', pathPrefix: '/invest', triggerPhrases: ['', 'guaranteed'], enabled: true }],
		};
		expect(runBrandComplianceChecks({ main: [{ id: 'b', type: 'text', content: { text: 'guaranteed' } }] }, regCfg, { path: '/invest/funds' }).findings).toHaveLength(1);
		expect(runBrandComplianceChecks({ main: [{ id: 'b', type: 'text', content: { text: 'guaranteed' } }] }, regCfg, { path: '/investigations' }).findings).toHaveLength(0);
	});
});
