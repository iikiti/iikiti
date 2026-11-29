import { test, expect } from 'bun:test';
import crypto from 'node:crypto';
import { deriveSigningKey, verifyTicket, createCollabServer } from '../../tools/collab-server/server.mjs';

function makeTicket(secret, overrides = {}) {
	const key = deriveSigningKey(secret);
	const payload = {
		jti: crypto.randomBytes(8).toString('hex'),
		room: 'room/1:template:5:2',
		siteId: 1,
		userId: '7',
		displayName: 'Editor',
		color: '#2563eb',
		epoch: 2,
		iat: Math.floor(Date.now() / 1000),
		exp: Math.floor(Date.now() / 1000) + 60,
		...overrides,
	};
	const enc = Buffer.from(JSON.stringify(payload), 'utf8')
		.toString('base64')
		.replace(/\+/g, '-')
		.replace(/\//g, '_')
		.replace(/=+$/g, '');
	const sig = crypto
		.createHmac('sha256', key)
		.update(enc)
		.digest('base64')
		.replace(/\+/g, '-')
		.replace(/\//g, '_')
		.replace(/=+$/g, '');
	return `${enc}.${sig}`;
}

test('verifyTicket accepts valid HKDF-signed ticket and rejects replay of same jti', () => {
	const secret = 'test-secret-ikm-0123456789abcdef';
	const key = deriveSigningKey(secret);
	const usedJtis = new Map();
	const ticket = makeTicket(secret);

	const claims = verifyTicket(ticket, key, usedJtis);
	expect(claims).not.toBeNull();
	expect(claims.room).toBe('room/1:template:5:2');

	// Second use of the exact same ticket (replay) must be rejected.
	expect(verifyTicket(ticket, key, usedJtis)).toBeNull();
});

test('verifyTicket rejects expired or tampered tickets', () => {
	const secret = 'test-secret-ikm-0123456789abcdef';
	const key = deriveSigningKey(secret);
	const usedJtis = new Map();

	const expired = makeTicket(secret, { exp: Math.floor(Date.now() / 1000) - 5 });
	expect(verifyTicket(expired, key, usedJtis)).toBeNull();

	const valid = makeTicket(secret);
	expect(verifyTicket(`${valid}tamper`, key, usedJtis)).toBeNull();
});

test('createCollabServer serves /healthz and closes cleanly', () => {
	const instance = createCollabServer({ secret: 'test-secret-ikm-0123456789abcdef' });
	let status = 0;
	let body = '';
	const mockRes = {
		writeHead(code) {
			status = code;
		},
		end(chunk) {
			body = String(chunk ?? '');
		},
	};
	instance.server.emit('request', { url: '/healthz' }, mockRes);
	const json = JSON.parse(body);
	expect(status).toBe(200);
	expect(json.ok).toBe(true);
	instance.close();
});

test('createCollabServer rejects disallowed Origin during WebSocket upgrade', () => {
	const instance = createCollabServer({
		secret: 'test-secret-ikm-0123456789abcdef',
		allowedOrigins: ['https://cms.example.test'],
	});
	let written = '';
	let destroyed = false;
	const mockSocket = {
		write(chunk) {
			written += String(chunk);
		},
		destroy() {
			destroyed = true;
		},
	};
	const ticket = makeTicket('test-secret-ikm-0123456789abcdef');
	instance.server.emit(
		'upgrade',
		{
			url: `/room/1:template:5:2?ticket=${encodeURIComponent(ticket)}`,
			headers: { host: 'localhost:8788', origin: 'https://evil.example.test' },
		},
		mockSocket,
		Buffer.alloc(0),
	);
	expect(written).toContain('403 Forbidden');
	expect(destroyed).toBe(true);
	instance.close();
});
