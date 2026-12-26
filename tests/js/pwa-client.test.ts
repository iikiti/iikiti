import { describe, expect, it } from 'bun:test';
import { isIosSafari, isSafeConfigUrl } from '../../plugins/iikiti-pwa/assets/frontend/pwa-client';

describe('iikiti-pwa client helpers', () => {
	it('detects iPhone, iPad, and iPadOS 13+ Safari while rejecting Chrome on iOS', () => {
		expect(isIosSafari('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1', 5)).toBe(true);
		expect(isIosSafari('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15', 5)).toBe(true);
		expect(isIosSafari('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15', 0)).toBe(false);
		expect(isIosSafari('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0.0.0 Mobile/15E148 Safari/604.1', 5)).toBe(false);
	});

	it('rejects external, protocol-relative, and backslash config URLs', () => {
		expect(isSafeConfigUrl('/_pwa/config')).toBe('/_pwa/config');
		expect(isSafeConfigUrl('https://evil.example/_pwa/config')).toBe('/_pwa/config');
		expect(isSafeConfigUrl('//evil.example/_pwa/config')).toBe('/_pwa/config');
		expect(isSafeConfigUrl('/_pwa\\config')).toBe('/_pwa/config');
		expect(isSafeConfigUrl(null)).toBe('/_pwa/config');
	});
});
