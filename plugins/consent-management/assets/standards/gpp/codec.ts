const B64_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

export class BitWriter {
	private bits = '';

	writeInt(value: number, bitLength: number): void {
		if (bitLength <= 0) return;
		const clamped = Math.max(0, Math.floor(value));
		let bin = clamped.toString(2);
		if (bin.length > bitLength) {
			bin = bin.slice(-bitLength);
		}
		this.bits += bin.padStart(bitLength, '0');
	}

	writeBool(value: boolean): void {
		this.bits += value ? '1' : '0';
	}

	writeBits(bitString: string): void {
		this.bits += bitString;
	}

	getBitString(): string {
		return this.bits;
	}

	toBase64Url(): string {
		if (!this.bits) return '';
		let padded = this.bits;
		const rem = padded.length % 6;
		if (rem !== 0) {
			padded += '0'.repeat(6 - rem);
		}
		let out = '';
		for (let i = 0; i < padded.length; i += 6) {
			out += B64_ALPHABET[parseInt(padded.slice(i, i + 6), 2)];
		}
		return out;
	}
}

export function encodeFibonacciInt(value: number): string {
	if (value <= 0) return '11';
	const fib = [1, 2];
	while (fib[fib.length - 1] <= value) {
		fib.push(fib[fib.length - 1] + fib[fib.length - 2]);
	}
	fib.pop();
	const bits = new Array<string>(fib.length).fill('0');
	let remaining = value;
	for (let i = fib.length - 1; i >= 0; i--) {
		if (fib[i] <= remaining) {
			bits[i] = '1';
			remaining -= fib[i];
		}
	}
	return bits.join('') + '1';
}

export function encodeFibonacciRange(ids: number[]): string {
	const sorted = Array.from(new Set(ids.filter((n) => n > 0))).sort((a, b) => a - b);
	const ranges: Array<[number, number]> = [];
	let i = 0;
	while (i < sorted.length) {
		const start = sorted[i];
		let end = start;
		while (i + 1 < sorted.length && sorted[i + 1] === end + 1) {
			i++;
			end = sorted[i];
		}
		ranges.push([start, end]);
		i++;
	}
	const w = new BitWriter();
	w.writeInt(ranges.length, 12);
	let prev = 0;
	for (const [start, end] of ranges) {
		if (start === end) {
			w.writeBool(false);
			w.writeBits(encodeFibonacciInt(start - prev));
			prev = start;
		} else {
			w.writeBool(true);
			w.writeBits(encodeFibonacciInt(start - prev));
			w.writeBits(encodeFibonacciInt(end - start));
			prev = end;
		}
	}
	return w.getBitString();
}

export function encodeGppHeader(sectionIds: number[]): string {
	const w = new BitWriter();
	w.writeInt(3, 6); // Type=3
	w.writeInt(1, 6); // Version=1
	w.writeBits(encodeFibonacciRange(sectionIds));
	return w.toBase64Url();
}

export function encodeUsNational(opts: {
	saleOptOut?: number;
	sharingOptOut?: number;
	targetedAdvertisingOptOut?: number;
	gpc?: boolean;
}): string {
	const core = new BitWriter();
	core.writeInt(1, 6);
	core.writeInt(1, 2);
	core.writeInt(1, 2);
	core.writeInt(1, 2);
	core.writeInt(1, 2);
	core.writeInt(0, 2);
	core.writeInt(0, 2);
	core.writeInt(opts.saleOptOut ?? 2, 2);
	core.writeInt(opts.sharingOptOut ?? 2, 2);
	core.writeInt(opts.targetedAdvertisingOptOut ?? 2, 2);
	for (let i = 0; i < 12; i++) core.writeInt(0, 2);
	core.writeInt(0, 2);
	core.writeInt(0, 2);
	core.writeInt(0, 2);
	core.writeInt(2, 2);
	core.writeInt(0, 2);
	core.writeInt(0, 2);

	const gpc = new BitWriter();
	gpc.writeInt(1, 2);
	gpc.writeBool(Boolean(opts.gpc));

	return `${core.toBase64Url()}.${gpc.toBase64Url()}`;
}

export function encodeUsState(
	sectionId: number,
	opts: { saleOptOut?: number; sharingOptOut?: number; targetedAdvertisingOptOut?: number; gpc?: boolean }
): string {
	const core = new BitWriter();
	core.writeInt(1, 6);
	if (sectionId === 8) {
		core.writeInt(1, 2);
		core.writeInt(1, 2);
		core.writeInt(0, 2);
		core.writeInt(opts.saleOptOut ?? 2, 2);
		core.writeInt(opts.sharingOptOut ?? 2, 2);
		for (let i = 0; i < 9; i++) core.writeInt(0, 2);
		core.writeInt(0, 2);
		core.writeInt(0, 2);
		core.writeInt(0, 2);
		core.writeInt(2, 2);
		core.writeInt(0, 2);
		core.writeInt(0, 2);
	} else if (sectionId === 10) {
		core.writeInt(1, 2);
		core.writeInt(1, 2);
		core.writeInt(1, 2);
		core.writeInt(opts.saleOptOut ?? 2, 2);
		core.writeInt(opts.targetedAdvertisingOptOut ?? 2, 2);
		for (let i = 0; i < 7; i++) core.writeInt(0, 2);
		core.writeInt(0, 2);
		core.writeInt(2, 2);
		core.writeInt(0, 2);
		core.writeInt(0, 2);
	} else if (sectionId === 11) {
		core.writeInt(1, 2);
		core.writeInt(1, 2);
		core.writeInt(1, 2);
		core.writeInt(0, 2);
		core.writeInt(opts.saleOptOut ?? 2, 2);
		core.writeInt(opts.targetedAdvertisingOptOut ?? 2, 2);
		for (let i = 0; i < 8; i++) core.writeInt(0, 2);
		core.writeInt(0, 2);
		core.writeInt(2, 2);
		core.writeInt(0, 2);
		core.writeInt(0, 2);
	} else if (sectionId === 12) {
		core.writeInt(1, 2);
		core.writeInt(1, 2);
		core.writeInt(1, 2);
		core.writeInt(opts.saleOptOut ?? 2, 2);
		core.writeInt(opts.targetedAdvertisingOptOut ?? 2, 2);
		for (let i = 0; i < 8; i++) core.writeInt(0, 2);
		for (let i = 0; i < 3; i++) core.writeInt(0, 2);
		core.writeInt(2, 2);
		core.writeInt(0, 2);
		core.writeInt(0, 2);
	} else {
		core.writeInt(1, 2);
		core.writeInt(1, 2);
		core.writeInt(1, 2);
		core.writeInt(opts.saleOptOut ?? 2, 2);
		core.writeInt(opts.targetedAdvertisingOptOut ?? 2, 2);
		for (let i = 0; i < 8; i++) core.writeInt(0, 2);
		core.writeInt(0, 2);
		core.writeInt(2, 2);
		core.writeInt(0, 2);
		core.writeInt(0, 2);
	}

	if (sectionId === 8 || sectionId === 10 || sectionId === 12) {
		const gpc = new BitWriter();
		gpc.writeInt(1, 2);
		gpc.writeBool(Boolean(opts.gpc));
		return `${core.toBase64Url()}.${gpc.toBase64Url()}`;
	}
	return core.toBase64Url();
}

export function encodeUspString(applicable: boolean, optedOut: boolean): string {
	if (!applicable) return '1---';
	return optedOut ? '1YYN' : '1YNN';
}
