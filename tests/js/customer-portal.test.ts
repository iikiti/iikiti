import { describe, expect, test } from 'bun:test';
import { extractFilenameFromDisposition, resetPortalTokenCache } from '../../plugins/iikiti-customer-portal/assets/portal/index';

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
});
