import * as Y from 'yjs';
import * as syncProtocol from 'y-protocols/sync';
import * as awarenessProtocol from 'y-protocols/awareness';
import * as encoding from 'lib0/encoding';
import * as decoding from 'lib0/decoding';

const MSG_SYNC = 0;
const MSG_AWARENESS = 1;

export interface CollabCallbacks {
	onStatus?: (status: 'disconnected' | 'polling' | 'connecting' | 'connected') => void;
	onPeers?: (peers: Array<{ userId: number | string; displayName: string; color?: string; blockId?: string | null }>) => void;
	onLockState?: (state: { status: string; holder: any; canTakeover: boolean; lockToken: string | null }) => void;
	onStaleEpoch?: (notice: any) => void;
}

export function createTabId(): string {
	return typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
		? crypto.randomUUID()
		: `tab_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
}

export class RoomCollabClient {
	private socket: WebSocket | null = null;
	private pollTimer: ReturnType<typeof setInterval> | null = null;
	private docUpdateHandler: ((update: Uint8Array, origin: unknown) => void) | null = null;
	private pageHideHandler: (() => void) | null = null;
	private awareness: awarenessProtocol.Awareness;
	private readonly tabId = createTabId();
	private readonly baseUrl: string;
	private readonly doc: Y.Doc;
	private readonly api: { post: (url: string, body: unknown) => Promise<any> };
	private readonly epoch: number;
	private readonly callbacks: CollabCallbacks;

	constructor(
		baseUrl: string,
		doc: Y.Doc,
		api: { post: (url: string, body: unknown) => Promise<any> },
		epoch: number,
		callbacks: CollabCallbacks = {},
	) {
		this.baseUrl = baseUrl;
		this.doc = doc;
		this.api = api;
		this.epoch = epoch;
		this.callbacks = callbacks;
		this.awareness = new awarenessProtocol.Awareness(this.doc);
	}

	getTabId(): string {
		return this.tabId;
	}

	async connect(): Promise<any> {
		this.callbacks.onStatus?.('connecting');
		const data = await this.api.post(this.baseUrl, { epoch: this.epoch, tabId: this.tabId });
		this.applyRoomResponse(data);

		if (data.transport === 'websocket' && data.wsUrl && data.ticket) {
			this.connectWebSocket(data.wsUrl, data.ticket);
		} else {
			this.callbacks.onStatus?.('polling');
		}

		this.pollTimer = setInterval(() => {
			void this.heartbeat();
		}, 15000);

		if (typeof window !== 'undefined' && !this.pageHideHandler) {
			this.pageHideHandler = () => {
				try {
					void fetch(`${this.baseUrl}/leave`, {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify({ tabId: this.tabId }),
						keepalive: true,
					});
				} catch {
					// best-effort on pagehide
				}
			};
			window.addEventListener('pagehide', this.pageHideHandler);
		}

		return data;
	}

	async heartbeat(activeKey?: string | null): Promise<void> {
		try {
			const data = await this.api.post(`${this.baseUrl}/heartbeat`, {
				epoch: this.epoch,
				tabId: this.tabId,
				fieldKey: activeKey ?? null,
				fieldId: activeKey ?? null,
			});
			this.applyRoomResponse(data);
		} catch (e: any) {
			if (e?.status === 409) {
				this.callbacks.onStaleEpoch?.(e?.body?.contentReplaced ?? { epoch: this.epoch + 1 });
			}
		}
	}

	async takeover(): Promise<any> {
		const data = await this.api.post(`${this.baseUrl}/takeover`, { tabId: this.tabId });
		if (data?.ok) {
			this.callbacks.onLockState?.({
				status: data.lockStatus ?? 'acquired',
				holder: data.lockHolder ?? null,
				canTakeover: false,
				lockToken: data.lockToken ?? null,
			});
		}
		return data;
	}

	disconnect(): void {
		if (this.pollTimer) {
			clearInterval(this.pollTimer);
			this.pollTimer = null;
		}
		if (this.docUpdateHandler) {
			this.doc.off('update', this.docUpdateHandler);
			this.docUpdateHandler = null;
		}
		if (this.pageHideHandler && typeof window !== 'undefined') {
			window.removeEventListener('pagehide', this.pageHideHandler);
			this.pageHideHandler = null;
		}
		if (this.socket) {
			this.socket.close();
			this.socket = null;
		}
		this.callbacks.onStatus?.('disconnected');
		void this.api.post(`${this.baseUrl}/leave`, { tabId: this.tabId }).catch(() => {});
	}

	private applyRoomResponse(data: any): void {
		if (!data) return;
		if (Array.isArray(data.presence)) {
			this.callbacks.onPeers?.(data.presence);
		}
		if (data.contentReplaced && data.contentReplaced.epoch > this.epoch) {
			this.callbacks.onStaleEpoch?.(data.contentReplaced);
		}
		if (data.lockStatus) {
			this.callbacks.onLockState?.({
				status: data.lockStatus,
				holder: data.lockHolder ?? null,
				canTakeover: Boolean(data.canTakeover),
				lockToken: data.lockToken ?? null,
			});
		}
	}

	private connectWebSocket(wsUrl: string, ticket: string): void {
		const ws = new WebSocket(wsUrl, [`iikiti-ticket.${ticket}`]);
		ws.binaryType = 'arraybuffer';
		this.socket = ws;

		ws.onopen = () => {
			this.callbacks.onStatus?.('connected');
			const enc = encoding.createEncoder();
			encoding.writeVarUint(enc, MSG_SYNC);
			syncProtocol.writeSyncStep1(enc, this.doc);
			ws.send(encoding.toUint8Array(enc));
		};

		ws.onmessage = (event) => {
			if (!(event.data instanceof ArrayBuffer)) return;
			const dec = decoding.createDecoder(new Uint8Array(event.data));
			const msgType = decoding.readVarUint(dec);
			if (msgType === MSG_SYNC) {
				const enc = encoding.createEncoder();
				encoding.writeVarUint(enc, MSG_SYNC);
				syncProtocol.readSyncMessage(dec, enc, this.doc, 'remote');
				if (encoding.length(enc) > 1 && ws.readyState === WebSocket.OPEN) {
					ws.send(encoding.toUint8Array(enc));
				}
			} else if (msgType === MSG_AWARENESS) {
				awarenessProtocol.applyAwarenessUpdate(this.awareness, decoding.readVarUint8Array(dec), 'remote');
			}
		};

		ws.onclose = () => {
			if (this.socket === ws) {
				this.socket = null;
				this.callbacks.onStatus?.('polling');
			}
		};

		if (this.docUpdateHandler) {
			this.doc.off('update', this.docUpdateHandler);
		}
		this.docUpdateHandler = (update: Uint8Array, origin: unknown) => {
			if (origin === 'remote' || ws.readyState !== WebSocket.OPEN) return;
			const enc = encoding.createEncoder();
			encoding.writeVarUint(enc, MSG_SYNC);
			syncProtocol.writeUpdate(enc, update);
			ws.send(encoding.toUint8Array(enc));
		};
		this.doc.on('update', this.docUpdateHandler);
	}
}
