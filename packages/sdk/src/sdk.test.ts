import { describe, expect, test } from 'bun:test';
import { createIikitiClient, IikitiApiError } from './index.ts';
import { getEditAttributes } from './bridge/index.ts';
import { blockElementAttrs, blockStyleToCss, blockStyleToObject, sanitizeHexColor, sanitizeMediaUrl, sanitizeUrl } from './styles/index.ts';
import { verifyIikitiWebhook } from './webhooks/index.ts';

describe('@iikiti/sdk styles', () => {
	test('sanitizeUrl allows safe schemes and rejects dangerous ones', () => {
		expect(sanitizeUrl('/about')).toBe('/about');
		expect(sanitizeUrl('#top')).toBe('#top');
		expect(sanitizeUrl('https://example.com/a')).toBe('https://example.com/a');
		expect(sanitizeUrl('mailto:hi@example.com')).toBe('mailto:hi@example.com');
		expect(sanitizeUrl('tel:+15551234567')).toBe('tel:+15551234567');
		expect(sanitizeUrl('//evil.com')).toBe('');
		expect(sanitizeUrl('/\\evil.com')).toBe('');
		expect(sanitizeUrl('javascript:alert(1)')).toBe('');
		expect(sanitizeUrl('data:text/html,<script>')).toBe('');
		expect(sanitizeMediaUrl('mailto:hi@example.com')).toBe('');
		expect(sanitizeMediaUrl('https://cdn.example.com/a.webp')).toBe('https://cdn.example.com/a.webp');
		expect(sanitizeHexColor('#ff00aa')).toBe('#ff00aa');
		expect(sanitizeHexColor('red; background:url(x)')).toBe('');
	});

	test('blockStyleToCss and blockStyleToObject map safe style properties and drop unsafe values', () => {
		const css = blockStyleToCss({
			base: {
				color: '#111',
				aspectRatio: '16:9',
				padding: '1rem; background:url(x)',
				width: 'url(https://evil.com)',
				unknownProp: 'red',
			},
		});
		expect(css).toBe('color: #111; aspect-ratio: 16 / 9');
		expect(blockStyleToObject({ base: { layout: 'flex', align: 'center', evil: '1' } })).toEqual({
			display: 'flex',
			textAlign: 'center',
		});
	});

	test('blockElementAttrs trims id and cssClass', () => {
		expect(blockElementAttrs({ id: ' hero ', cssClass: ' p-4 ' })).toEqual({ id: 'hero', class: 'p-4' });
		expect(blockElementAttrs(null)).toEqual({});
	});
});

describe('@iikiti/sdk bridge', () => {
	test('getEditAttributes returns empty object when disabled', () => {
		expect(getEditAttributes({ id: 'blk-1', type: 'text' }, { enabled: false })).toEqual({});
		expect(getEditAttributes({ id: 'blk-1', type: 'text' })).toEqual({});
		expect(getEditAttributes({ id: 'blk-1', type: 'text' }, { enabled: true, region: 'main', fieldKey: 'content' })).toEqual({
			'data-iikiti-block-id': 'blk-1',
			'data-iikiti-block-type': 'text',
			'data-iikiti-region': 'main',
			'data-iikiti-field': 'content',
		});
	});
});

describe('@iikiti/sdk webhooks', () => {
	test('verifyIikitiWebhook validates HMAC-SHA256 signatures and rotation', async () => {
		const secretBytes = new Uint8Array(32).fill(7);
		const secretB64 = btoa(String.fromCharCode(...secretBytes));
		const secret = `whsec_${secretB64}`;
		const body = '{"event":"content.published"}';
		const msgId = 'msg_123';
		const ts = '1700000000';

		const key = await crypto.subtle.importKey('raw', secretBytes.buffer, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
		const sig = new Uint8Array(await crypto.subtle.sign('HMAC', key, new TextEncoder().encode(`${msgId}.${ts}.${body}`)));
		const sigB64 = btoa(String.fromCharCode(...sig));

		const headers = {
			'webhook-id': msgId,
			'webhook-timestamp': ts,
			'webhook-signature': `v1,invalid v1,${sigB64}`,
		};

		expect(await verifyIikitiWebhook(body, headers, secret, 300, 1700000010)).toBe(true);
		expect(await verifyIikitiWebhook(body, headers, secret, 300, 1700001000)).toBe(false);
		expect(await verifyIikitiWebhook('{"tampered":true}', headers, secret, 300, 1700000010)).toBe(false);
		expect(await verifyIikitiWebhook(body, headers, 'whsec_!!!not-base64!!!', 300, 1700000010)).toBe(false);
		expect(await verifyIikitiWebhook(body, { ...headers, 'webhook-timestamp': '1700000000.5' }, secret, 300, 1700000010)).toBe(false);
	});
});

describe('@iikiti/sdk client', () => {
	test('iterateContent walks cursor pagination', async () => {
		const calls: string[] = [];
		const mockFetch = async (input: RequestInfo | URL) => {
			const url = new URL(String(input));
			calls.push(url.searchParams.get('cursor') ?? 'first');
			if (!url.searchParams.get('cursor')) {
				return new Response(JSON.stringify([{ id: '1', type: 'page', path: 'a', locale: 'en', title: 'A', properties: {}, blocks: [], included: {}, publishedAt: null, updatedAt: null }]), {
					status: 200,
					headers: { 'Content-Type': 'application/json', 'X-Iikiti-Next-Cursor': 'cur-2' },
				});
			}
			return new Response(JSON.stringify([{ id: '2', type: 'page', path: 'b', locale: 'en', title: 'B', properties: {}, blocks: [], included: {}, publishedAt: null, updatedAt: null }]), {
				status: 200,
				headers: { 'Content-Type': 'application/json' },
			});
		};

		const client = createIikitiClient({ baseUrl: 'https://cms.example.com', fetch: mockFetch as typeof fetch });
		const ids: string[] = [];
		for await (const item of client.iterateContent({ locale: 'en' })) {
			ids.push(item.id);
		}
		expect(ids).toEqual(['1', '2']);
		expect(calls).toEqual(['first', 'cur-2']);
	});

	test('throws IikitiApiError on non-2xx responses', async () => {
		const client = createIikitiClient({
			baseUrl: 'https://cms.example.com',
			maxRetries: 0,
			fetch: (async () => new Response(JSON.stringify({ message: 'Not Found' }), { status: 404 })) as typeof fetch,
		});
		await expect(client.getContent(999)).rejects.toBeInstanceOf(IikitiApiError);
	});
});
