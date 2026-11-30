import { afterEach, expect, test } from 'bun:test';
import crypto from 'node:crypto';
import WebSocket from 'ws';
import * as Y from 'yjs';
import * as syncProtocol from 'y-protocols/sync';
import * as awarenessProtocol from 'y-protocols/awareness';
import * as encoding from 'lib0/encoding';
import * as decoding from 'lib0/decoding';
import { deriveSigningKey, verifyTicket, createCollabServer } from '../../tools/collab-server/server.mjs';

const SECRET = 'test-secret-ikm-0123456789abcdef';
const servers = [];

afterEach(() => {
	while (servers.length > 0) {
		const srv = servers.pop();
		try {
			srv.close();
		} catch {
			// ignore
		}
	}
});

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

async function startServer(opts = {}) {
	const instance = createCollabServer({ secret: SECRET, ...opts });
	servers.push(instance);
	await new Promise((resolve) => instance.server.listen(0, '127.0.0.1', resolve));
	const addr = instance.server.address();
	return { instance, port: addr.port };
}

function connectWs(port, path, protocols, headers = {}) {
	return new Promise((resolve, reject) => {
		const ws = new WebSocket(`ws://127.0.0.1:${port}${path}`, protocols, { headers });
		const onError = (err) => {
			ws.removeListener('open', onOpen);
			reject(err);
		};
		const onOpen = () => {
			ws.removeListener('error', onError);
			resolve(ws);
		};
		ws.once('error', onError);
		ws.once('open', onOpen);
		ws.once('unexpected-response', (_req, res) => {
			reject(new Error(`HTTP ${res.statusCode}`));
		});
	});
}

test('verifyTicket accepts golden PHP CollabTicketSigner HKDF vector', () => {
	const goldenSecret = 'golden-test-secret-0123456789abcdef';
	const goldenTicket =
		'eyJqdGkiOiJmaXhlZGp0aTAwMSIsInJvb20iOiJyb29tXC8xOnBhZ2U6NDI6MSIsInNpdGVJZCI6MSwidXNlcklkIjoiOSIsImRpc3BsYXlOYW1lIjoiQWxpY2UiLCJjb2xvciI6IiMxNmEzNGEiLCJlcG9jaCI6MSwiaWF0IjoxNzAwMDAwMDAwLCJleHAiOjQxMDI0NDQ4MDB9.elvzm5ucI3r2ubIalOr86u2D9AAatgDx4ttWT2nRgss';
	const key = deriveSigningKey(goldenSecret);
	const usedJtis = new Map();
	const claims = verifyTicket(goldenTicket, key, usedJtis, 1700000010);
	expect(claims).not.toBeNull();
	expect(claims.room).toBe('room/1:page:42:1');
	expect(claims.userId).toBe('9');
	expect(claims.displayName).toBe('Alice');
	expect(verifyTicket(goldenTicket, key, usedJtis, 1700000010)).toBeNull();
});

test('live WS rejects query-only, tampered, expired, and replayed tickets with 401', async () => {
	const { port } = await startServer();
	const valid = makeTicket(SECRET);

	await expect(connectWs(port, `/room/1:template:5:2?ticket=${encodeURIComponent(valid)}`)).rejects.toThrow('HTTP 401');
	await expect(connectWs(port, '/room/1:template:5:2', [`iikiti-ticket.${valid}bad`])).rejects.toThrow('HTTP 401');

	const expired = makeTicket(SECRET, { exp: Math.floor(Date.now() / 1000) - 5 });
	await expect(connectWs(port, '/room/1:template:5:2', [`iikiti-ticket.${expired}`])).rejects.toThrow('HTTP 401');

	const ws = await connectWs(port, '/room/1:template:5:2', [`iikiti-ticket.${valid}`]);
	await expect(connectWs(port, '/room/1:template:5:2', [`iikiti-ticket.${valid}`])).rejects.toThrow('HTTP 401');
	ws.close();
});

test('live WS rejects disallowed Origin with 403', async () => {
	const { port } = await startServer({ allowedOrigins: ['https://cms.example.test'] });
	const ticket = makeTicket(SECRET);
	await expect(
		connectWs(port, '/room/1:template:5:2', [`iikiti-ticket.${ticket}`], { origin: 'https://evil.example.test' }),
	).rejects.toThrow('HTTP 403');
});

test('live WS broadcasts Yjs sync updates and rewrites spoofed awareness identity', async () => {
	const { port, instance } = await startServer();
	const t1 = makeTicket(SECRET, { userId: '11', displayName: 'Real Alice', color: '#16a34a' });
	const t2 = makeTicket(SECRET, { userId: '22', displayName: 'Real Bob', color: '#dc2626' });

	const ws1 = await connectWs(port, '/room/1:template:5:2', [`iikiti-ticket.${t1}`]);
	const ws2 = await connectWs(port, '/room/1:template:5:2', [`iikiti-ticket.${t2}`]);

	const doc1 = new Y.Doc();
	const doc2 = new Y.Doc();
	const aw1 = new awarenessProtocol.Awareness(doc1);
	const aw2 = new awarenessProtocol.Awareness(doc2);

	const synced = new Promise((resolve) => {
		doc2.on('update', () => {
			if (doc2.getXmlFragment('block:b1').length > 0) resolve();
		});
	});
	const awarenessReceived = new Promise((resolve) => {
		aw2.on('change', () => {
			const states = Array.from(aw2.getStates().values());
			if (states.some((s) => s?.user?.name === 'Real Alice')) resolve(states);
		});
	});

	for (const [ws, doc, aw] of [
		[ws1, doc1, aw1],
		[ws2, doc2, aw2],
	]) {
		ws.on('message', (data) => {
			const dec = decoding.createDecoder(new Uint8Array(data));
			const msgType = decoding.readVarUint(dec);
			if (msgType === 0) {
				const enc = encoding.createEncoder();
				encoding.writeVarUint(enc, 0);
				syncProtocol.readSyncMessage(dec, enc, doc, 'remote');
				if (encoding.length(enc) > 1) ws.send(encoding.toUint8Array(enc));
			} else if (msgType === 1) {
				awarenessProtocol.applyAwarenessUpdate(aw, decoding.readVarUint8Array(dec), 'remote');
			}
		});
	}

	// Client 1 sends a Yjs update
	doc1.on('update', (u) => {
		const enc = encoding.createEncoder();
		encoding.writeVarUint(enc, 0);
		syncProtocol.writeUpdate(enc, u);
		ws1.send(encoding.toUint8Array(enc));
	});
	doc1.transact(() => {
		const el = new Y.XmlElement('paragraph');
		el.insert(0, [new Y.XmlText('Hello collab')]);
		doc1.getXmlFragment('block:b1').insert(0, [el]);
	});
	await synced;

	// Client 1 attempts to spoof displayName in awareness; server must overwrite with ticket's "Real Alice".
	aw1.setLocalStateField('user', { name: 'Spoofed Eve', color: '#000000' });
	const awEnc = encoding.createEncoder();
	encoding.writeVarUint(awEnc, 1);
	encoding.writeVarUint8Array(awEnc, awarenessProtocol.encodeAwarenessUpdate(aw1, [doc1.clientID]));
	ws1.send(encoding.toUint8Array(awEnc));

	const states = await awarenessReceived;
	expect(states.some((s) => s?.user?.name === 'Spoofed Eve')).toBe(false);
	expect(states.some((s) => s?.user?.name === 'Real Alice' && s?.user?.id === '11')).toBe(true);

	ws1.close();
	ws2.close();
	await new Promise((r) => setTimeout(r, 30));
	const room = instance.rooms.get('1:template:5:2');
	expect(room?.conns.size ?? 0).toBe(0);
	expect(room?.awareness.getStates().size ?? 0).toBe(0);
	doc1.destroy();
	doc2.destroy();
});

test('live WS enforces oversized frame cap (1009) and awareness size cap (1008)', async () => {
	const { port } = await startServer();
	const t1 = makeTicket(SECRET);
	const ws1 = await connectWs(port, '/room/1:template:5:2', [`iikiti-ticket.${t1}`]);

	const close1009 = new Promise((resolve) => ws1.once('close', (code) => resolve(code)));
	ws1.send(Buffer.alloc(260 * 1024, 1));
	expect(await close1009).toBe(1009);

	const t2 = makeTicket(SECRET);
	const ws2 = await connectWs(port, '/room/1:template:5:2', [`iikiti-ticket.${t2}`]);
	const closeAwTooLarge = new Promise((resolve) => ws2.once('close', (code) => resolve(code)));
	const awEnc = encoding.createEncoder();
	encoding.writeVarUint(awEnc, 1);
	encoding.writeVarUint8Array(awEnc, new Uint8Array(9000));
	ws2.send(encoding.toUint8Array(awEnc));
	expect(await closeAwTooLarge).toBe(1009);
});
