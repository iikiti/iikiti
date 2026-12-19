import { describe, expect, test } from 'bun:test';
import {
	isVapidKeyMismatch,
	shouldWritePromptState,
	uint8ArrayToUrlBase64,
	urlBase64ToUint8Array,
} from '../../plugins/iikiti-web-push/assets/frontend/push-client.ts';

describe('iikiti-web-push client helpers', () => {
	test('round-trips VAPID keys between base64url and Uint8Array', () => {
		const sample = new Uint8Array([4, 1, 2, 3, 250, 251, 252, 253, 254, 255]);
		const encoded = uint8ArrayToUrlBase64(sample);
		expect(encoded).not.toContain('=');
		expect(encoded).not.toContain('+');
		expect(encoded).not.toContain('/');
		expect(Array.from(urlBase64ToUint8Array(encoded))).toEqual(Array.from(sample));
	});

	test('detects VAPID key rotation mismatches safely', () => {
		expect(isVapidKeyMismatch('keyA', 'keyA')).toBe(false);
		expect(isVapidKeyMismatch('keyA', 'keyB')).toBe(true);
		expect(isVapidKeyMismatch(null, 'keyB')).toBe(false);
		expect(isVapidKeyMismatch('keyA', null)).toBe(false);
	});

	test('writes prompt state localStorage only when functional consent is granted', () => {
		expect(shouldWritePromptState(['functional'])).toBe(true);
		expect(shouldWritePromptState(['marketing', 'functional'])).toBe(true);
		expect(shouldWritePromptState(['marketing'])).toBe(false);
		expect(shouldWritePromptState([])).toBe(false);
	});
});
