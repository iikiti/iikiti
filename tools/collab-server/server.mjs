import http from 'node:http';
import crypto from 'node:crypto';
import { WebSocketServer } from 'ws';
import * as Y from 'yjs';
import * as syncProtocol from 'y-protocols/sync';
import * as awarenessProtocol from 'y-protocols/awareness';
import * as encoding from 'lib0/encoding';
import * as decoding from 'lib0/decoding';

const HKDF_INFO = 'iikiti.collab.ticket.v1';
const MSG_SYNC = 0;
const MSG_AWARENESS = 1;
const MAX_MESSAGE_BYTES = 256 * 1024;
const MAX_DOC_BYTES = 2 * 1024 * 1024;
const MAX_MSGS_PER_SECOND = 60;
const MAX_CONNECTIONS_PER_ROOM = 32;
const MAX_ROOMS = 256;
const ROOM_IDLE_TTL_MS = 5 * 60 * 1000;
const TICKET_SUBPROTOCOL_PREFIX = 'iikiti-ticket.';

/**
 * Derives the 32-byte ticket signing key using the exact same HKDF-SHA256
 * parameters as PHP `CollabTicketSigner`.
 *
 * @param {string} secret
 * @returns {Buffer}
 */
export function deriveSigningKey(secret) {
	if (!secret) {
		throw new Error('COLLAB_TICKET_SECRET or APP_SECRET must be configured.');
	}
	const key = crypto.hkdfSync('sha256', Buffer.from(secret, 'utf8'), Buffer.alloc(0), Buffer.from(HKDF_INFO, 'utf8'), 32);
	return Buffer.from(key);
}

/**
 * @param {string} str
 * @returns {Buffer}
 */
function base64UrlDecode(str) {
	const padded = str.replace(/-/g, '+').replace(/_/g, '/');
	const padLen = (4 - (padded.length % 4)) % 4;
	return Buffer.from(padded + '='.repeat(padLen), 'base64');
}

/**
 * @param {Buffer} buf
 * @returns {string}
 */
function base64UrlEncode(buf) {
	return buf.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}

/**
 * Verifies a collaboration ticket signed by PHP `CollabTicketSigner`.
 *
 * @param {string} ticket
 * @param {Buffer} signingKey
 * @param {Map<string, number>} usedJtis
 * @param {number} [nowSeconds]
 * @returns {Record<string, unknown> | null}
 */
export function verifyTicket(ticket, signingKey, usedJtis, nowSeconds = Math.floor(Date.now() / 1000)) {
	if (typeof ticket !== 'string' || !ticket.includes('.')) {
		return null;
	}
	const parts = ticket.split('.');
	if (parts.length !== 2 || !parts[0] || !parts[1]) {
		return null;
	}

	const expectedSig = base64UrlEncode(crypto.createHmac('sha256', signingKey).update(parts[0]).digest());
	const actualBuf = Buffer.from(parts[1], 'utf8');
	const expectedBuf = Buffer.from(expectedSig, 'utf8');
	if (actualBuf.length !== expectedBuf.length || !crypto.timingSafeEqual(actualBuf, expectedBuf)) {
		return null;
	}

	let claims;
	try {
		claims = JSON.parse(base64UrlDecode(parts[0]).toString('utf8'));
	} catch {
		return null;
	}

	if (!claims || typeof claims !== 'object' || typeof claims.jti !== 'string' || typeof claims.room !== 'string') {
		return null;
	}
	if (typeof claims.exp !== 'number' || claims.exp < nowSeconds) {
		return null;
	}

	// Evict expired jti entries opportunistically and enforce single-use replay protection.
	for (const [jti, exp] of usedJtis.entries()) {
		if (exp < nowSeconds) {
			usedJtis.delete(jti);
		}
	}
	if (usedJtis.has(claims.jti)) {
		return null;
	}
	usedJtis.set(claims.jti, claims.exp);

	return claims;
}

/**
 * Extracts ticket from `Sec-WebSocket-Protocol` (`iikiti-ticket.<token>`).
 *
 * @param {http.IncomingMessage} req
 * @returns {{ ticket: string, subprotocol: string } | null}
 */
export function extractTicketFromUpgrade(req) {
	const header = req.headers['sec-websocket-protocol'];
	if (typeof header !== 'string' || !header.trim()) {
		return null;
	}
	const protocols = header.split(',').map((s) => s.trim()).filter(Boolean);
	for (const proto of protocols) {
		if (proto.startsWith(TICKET_SUBPROTOCOL_PREFIX)) {
			const ticket = proto.slice(TICKET_SUBPROTOCOL_PREFIX.length);
			if (ticket) {
				return { ticket, subprotocol: proto };
			}
		}
	}
	return null;
}

/**
 * Creates the HTTP + WebSocket Yjs collaboration relay server.
 *
 * @param {{ secret?: string, port?: number, host?: string }} [options]
 */
export function createCollabServer(options = {}) {
	const secret = options.secret ?? process.env.COLLAB_TICKET_SECRET ?? process.env.APP_SECRET ?? '';
	const signingKey = deriveSigningKey(secret);
	const allowedOriginsRaw = options.allowedOrigins ?? process.env.COLLAB_ALLOWED_ORIGINS ?? '';
	const allowedOriginsList = Array.isArray(allowedOriginsRaw)
		? allowedOriginsRaw.map((s) => String(s).trim()).filter(Boolean)
		: typeof allowedOriginsRaw === 'string' && allowedOriginsRaw.trim()
			? allowedOriginsRaw.split(',').map((s) => s.trim()).filter(Boolean)
			: [];
	const allowedOrigins = allowedOriginsList.length > 0 ? new Set(allowedOriginsList) : null;
	const usedJtis = new Map();
	/** @type {Map<string, { doc: Y.Doc, awareness: awarenessProtocol.Awareness, conns: Set<any>, lastActive: number }>} */
	const rooms = new Map();

	const server = http.createServer((req, res) => {
		if (req.url === '/healthz') {
			res.writeHead(200, { 'Content-Type': 'application/json' });
			res.end(JSON.stringify({ ok: true, rooms: rooms.size }));
			return;
		}
		res.writeHead(426, { 'Content-Type': 'text/plain' });
		res.end('WebSocket upgrade required');
	});

	const wss = new WebSocketServer({
		noServer: true,
		maxPayload: MAX_MESSAGE_BYTES,
		handleProtocols(protocols) {
			for (const proto of protocols) {
				if (proto.startsWith(TICKET_SUBPROTOCOL_PREFIX)) {
					return proto;
				}
			}
			return false;
		},
	});

	function getOrCreateRoom(roomName) {
		let room = rooms.get(roomName);
		if (room) {
			room.lastActive = Date.now();
			return room;
		}
		if (rooms.size >= MAX_ROOMS) {
			return null;
		}
		const doc = new Y.Doc();
		const awareness = new awarenessProtocol.Awareness(doc);
		room = { doc, awareness, conns: new Set(), lastActive: Date.now() };
		rooms.set(roomName, room);

		doc.on('update', (update, origin) => {
			room.lastActive = Date.now();
			const enc = encoding.createEncoder();
			encoding.writeVarUint(enc, MSG_SYNC);
			syncProtocol.writeUpdate(enc, update);
			const payload = encoding.toUint8Array(enc);
			for (const client of room.conns) {
				if (client !== origin && client.readyState === 1) {
					client.send(payload);
				}
			}
		});

		awareness.on('update', ({ added, updated, removed }, origin) => {
			room.lastActive = Date.now();
			const changed = added.concat(updated, removed);
			const enc = encoding.createEncoder();
			encoding.writeVarUint(enc, MSG_AWARENESS);
			encoding.writeVarUint8Array(enc, awarenessProtocol.encodeAwarenessUpdate(awareness, changed));
			const payload = encoding.toUint8Array(enc);
			for (const client of room.conns) {
				if (client !== origin && client.readyState === 1) {
					client.send(payload);
				}
			}
		});

		return room;
	}

	const gcTimer = setInterval(() => {
		const cutoff = Date.now() - ROOM_IDLE_TTL_MS;
		for (const [name, room] of rooms.entries()) {
			if (room.conns.size === 0 && room.lastActive < cutoff) {
				room.awareness.destroy();
				room.doc.destroy();
				rooms.delete(name);
			}
		}
	}, 60_000);
	gcTimer.unref?.();

	server.on('upgrade', (req, socket, head) => {
		if (allowedOrigins) {
			const origin = String(req.headers.origin ?? '');
			if (!allowedOrigins.has(origin)) {
				socket.write('HTTP/1.1 403 Forbidden\r\n\r\n');
				socket.destroy();
				return;
			}
		}

		const extracted = extractTicketFromUpgrade(req);
		if (!extracted) {
			socket.write('HTTP/1.1 401 Unauthorized\r\n\r\n');
			socket.destroy();
			return;
		}

		const claims = verifyTicket(extracted.ticket, signingKey, usedJtis);
		if (!claims) {
			socket.write('HTTP/1.1 401 Unauthorized\r\n\r\n');
			socket.destroy();
			return;
		}

		const roomName = String(claims.room);
		const room = getOrCreateRoom(roomName);
		if (!room || room.conns.size >= MAX_CONNECTIONS_PER_ROOM) {
			socket.write('HTTP/1.1 503 Service Unavailable\r\n\r\n');
			socket.destroy();
			return;
		}

		wss.handleUpgrade(req, socket, head, (ws) => {
			room.conns.add(ws);
			room.lastActive = Date.now();
			const ownedClientIds = new Set();
			let rateWindowStart = Date.now();
			let rateCount = 0;

			// Send initial sync step 1 + current awareness states.
			const syncEnc = encoding.createEncoder();
			encoding.writeVarUint(syncEnc, MSG_SYNC);
			syncProtocol.writeSyncStep1(syncEnc, room.doc);
			ws.send(encoding.toUint8Array(syncEnc));

			const awarenessStates = room.awareness.getStates();
			if (awarenessStates.size > 0) {
				const awEnc = encoding.createEncoder();
				encoding.writeVarUint(awEnc, MSG_AWARENESS);
				encoding.writeVarUint8Array(
					awEnc,
					awarenessProtocol.encodeAwarenessUpdate(room.awareness, Array.from(awarenessStates.keys())),
				);
				ws.send(encoding.toUint8Array(awEnc));
			}

			ws.on('message', (data) => {
				const now = Date.now();
				if (now - rateWindowStart >= 1000) {
					rateWindowStart = now;
					rateCount = 0;
				}
				if (++rateCount > MAX_MSGS_PER_SECOND) {
					ws.close(1008, 'Rate limit exceeded');
					return;
				}
				const buf = Buffer.isBuffer(data) ? data : Buffer.from(/** @type {ArrayBuffer} */ (data));
				if (buf.byteLength > MAX_MESSAGE_BYTES) {
					ws.close(1009, 'Message too large');
					return;
				}
				room.lastActive = now;
				try {
					const dec = decoding.createDecoder(new Uint8Array(buf));
					const msgType = decoding.readVarUint(dec);
					if (msgType === MSG_SYNC) {
						if (Y.encodeStateAsUpdate(room.doc).byteLength + buf.byteLength > MAX_DOC_BYTES) {
							ws.close(1009, 'Room document size limit exceeded');
							return;
						}
						const enc = encoding.createEncoder();
						encoding.writeVarUint(enc, MSG_SYNC);
						syncProtocol.readSyncMessage(dec, enc, room.doc, ws);
						if (encoding.length(enc) > 1) {
							ws.send(encoding.toUint8Array(enc));
						}
					} else if (msgType === MSG_AWARENESS) {
						const update = decoding.readVarUint8Array(dec);
						const awDec = decoding.createDecoder(update);
						const len = decoding.readVarUint(awDec);
						for (let i = 0; i < len; i++) {
							const clientId = decoding.readVarUint(awDec);
							decoding.readVarUint(awDec);
							decoding.readVarString(awDec);
							ownedClientIds.add(clientId);
						}
						awarenessProtocol.applyAwarenessUpdate(room.awareness, update, ws);
					}
				} catch {
					ws.close(1003, 'Malformed collaboration frame');
				}
			});

			ws.on('close', () => {
				room.conns.delete(ws);
				if (ownedClientIds.size > 0) {
					awarenessProtocol.removeAwarenessStates(room.awareness, Array.from(ownedClientIds), null);
					ownedClientIds.clear();
				}
				room.lastActive = Date.now();
			});
		});
	});

	return {
		server,
		wss,
		rooms,
		usedJtis,
		close() {
			clearInterval(gcTimer);
			for (const room of rooms.values()) {
				room.awareness.destroy();
				room.doc.destroy();
			}
			rooms.clear();
			wss.close();
			server.close();
		},
	};
}

const isMain = typeof process !== 'undefined' && process.argv[1] && import.meta.url.endsWith(process.argv[1].replace(/\\/g, '/'));
if (isMain) {
	const port = Number(process.env.COLLAB_PORT ?? 4444);
	const host = process.env.COLLAB_HOST ?? '127.0.0.1';
	const instance = createCollabServer();
	instance.server.listen(port, host, () => {
		console.log(`[iikiti:collab] Yjs WebSocket relay listening on ws://${host}:${port}`);
	});
}
