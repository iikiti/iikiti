import { describe, expect, test } from 'bun:test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
	encodeGppHeader,
	encodeUsNational,
	encodeUsState,
	encodeUspString,
} from '../../plugins/consent-management/assets/standards/gpp/codec';
import { installGppApi } from '../../plugins/consent-management/assets/standards/gpp/gpp-api';
import { installTcfShim } from '../../plugins/consent-management/assets/standards/gpp/tcf-shim';
import { installUspShim } from '../../plugins/consent-management/assets/standards/gpp/usp-shim';

const vectors = JSON.parse(
	readFileSync(resolve(import.meta.dir, '../Fixtures/iab-gpp-vectors.json'), 'utf8')
);

describe('IAB GPP / TCF / USP TypeScript codec parity', () => {
	test('encodes GPP headers, US National, US States, and USP byte-for-byte with PHP', () => {
		for (const h of vectors.headers) {
			expect(encodeGppHeader(h.sectionIds)).toBe(h.expected);
		}
		for (const nat of vectors.usNational) {
			expect(encodeUsNational(nat)).toBe(nat.expected);
		}
		for (const st of vectors.usStates) {
			expect(encodeUsState(st.sectionId, st)).toBe(st.expected);
		}
		for (const u of vectors.usp) {
			expect(encodeUspString(u.applicable, u.optedOut)).toBe(u.expected);
		}
	});

	test('installs __gpp, __tcfapi, and __uspapi runtime APIs', () => {
		const win: Record<string, unknown> = {};
		const gpp = installGppApi(win, { gppString: 'DBABRg~test', signalStatus: 'ready' });
		let pingData: unknown = null;
		(win.__gpp as Function)('ping', (data: unknown) => {
			pingData = data;
		});
		expect((pingData as { gppVersion: string }).gppVersion).toBe('1.1');
		gpp.update({ gppString: 'DBABRg~updated' });

		installTcfShim(win, { cmpId: 42, gdprApplies: true, tcString: 'TC_TEST' });
		let tcData: unknown = null;
		(win.__tcfapi as Function)('getTCData', 2, (data: unknown) => {
			tcData = data;
		});
		expect((tcData as { tcString: string }).tcString).toBe('TC_TEST');

		installUspShim(win, '1YYN');
		let uspData: unknown = null;
		(win.__uspapi as Function)('getUSPData', 1, (data: unknown) => {
			uspData = data;
		});
		expect((uspData as { uspString: string }).uspString).toBe('1YYN');
	});
});
