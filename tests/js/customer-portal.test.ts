import { describe, expect, test } from 'bun:test';
import {
	extractCardUpdateReturnParams,
	extractFilenameFromDisposition,
	resetPortalTokenCache,
} from '../../plugins/iikiti-customer-portal/assets/portal/index';

describe('iikiti-customer-portal client helpers', () => {
	test('extractFilenameFromDisposition parses quoted and unquoted filenames safely', () => {
		expect(extractFilenameFromDisposition('attachment; filename="invoice-ORD-1.pdf"', 'fallback.pdf')).toBe('invoice-ORD-1.pdf');
		expect(extractFilenameFromDisposition('attachment; filename=report.html', 'fallback.html')).toBe('report.html');
		expect(extractFilenameFromDisposition('attachment; filename="../../etc/passwd"', 'fallback.bin')).toBe('_.._etc_passwd');
		expect(extractFilenameFromDisposition('attachment; filename="..."', 'fallback.bin')).toBe('fallback.bin');
		expect(extractFilenameFromDisposition(null, 'fallback.bin')).toBe('fallback.bin');
	});

	test('resetPortalTokenCache executes cleanly without browser storage', () => {
		expect(() => resetPortalTokenCache()).not.toThrow();
	});

	test('extractCardUpdateReturnParams supports Stripe, Adyen, and PayPal query params safely', () => {
		expect(extractCardUpdateReturnParams('?card_update_sub=42&session_id=cs_test_1')).toEqual({
			subscriptionId: '42',
			sessionId: 'cs_test_1',
		});
		expect(extractCardUpdateReturnParams('?card_update_sub=7&sessionId=CS_ADYEN_1')).toEqual({
			subscriptionId: '7',
			sessionId: 'CS_ADYEN_1',
		});
		expect(extractCardUpdateReturnParams('?card_update_sub=9&approval_token_id=PP_SETUP_1')).toEqual({
			subscriptionId: '9',
			sessionId: 'PP_SETUP_1',
		});
		expect(extractCardUpdateReturnParams('?card_update_sub=12&sessionId=CS_ADYEN_2&sessionResult=RES_ABC')).toEqual({
			subscriptionId: '12',
			sessionId: 'CS_ADYEN_2',
			sessionResult: 'RES_ABC',
		});
		expect(extractCardUpdateReturnParams('?card_update_sub=abc&session_id=cs_1')).toBeNull();
		expect(extractCardUpdateReturnParams('?session_id=cs_1')).toBeNull();
		expect(extractCardUpdateReturnParams('')).toBeNull();
	});
});
