#!/usr/bin/env node
/**
 * Optional Layer 3 Headless Chromium / Playwright Consent Leak Auditor.
 * Gracefully exits with install instructions if `playwright` is not installed.
 *
 * Usage: node plugins/consent-management/tools/headless-leak-audit.mjs https://example.com
 */
const targetUrl = process.argv[2];
if (!targetUrl) {
	console.error('Usage: node headless-leak-audit.mjs <url>');
	process.exit(2);
}

let playwright;
try {
	playwright = await import('playwright');
} catch {
	console.error('Playwright is not installed. Install it with: bun add -d playwright && npx playwright install chromium');
	process.exit(0);
}

const originHost = new URL(targetUrl).hostname;
const browser = await playwright.chromium.launch();
const findings = [];

try {
	// Scenario 1: EU Anonymous (pre-consent)
	const euCtx = await browser.newContext({ extraHTTPHeaders: { 'X-Geo-Country': 'DE' } });
	const euPage = await euCtx.newPage();
	euPage.on('request', (req) => {
		try {
			const h = new URL(req.url()).hostname;
			if (h && h !== originHost && !h.endsWith('.' + originHost)) {
				findings.push({ profile: 'eu_anon', layer: 'headless_network', severity: 'critical', identifier: req.url() });
			}
		} catch {
			// ignore
		}
	});
	await euPage.goto(targetUrl, { waitUntil: 'networkidle' });
	const euCookies = await euCtx.cookies();
	for (const c of euCookies) {
		if (!['PHPSESSID', 'iikiti_consent_sid'].includes(c.name)) {
			findings.push({ profile: 'eu_anon', layer: 'headless_cookie', severity: 'high', identifier: c.name });
		}
	}
	await euCtx.close();

	// Scenario 2: US-CA with Sec-GPC: 1
	const caCtx = await browser.newContext({ extraHTTPHeaders: { 'X-Geo-Country': 'US', 'X-Geo-Region': 'CA', 'Sec-GPC': '1' } });
	const caPage = await caCtx.newPage();
	await caPage.goto(targetUrl, { waitUntil: 'networkidle' });
	const usp = await caPage.evaluate(() => window.iikiti?.consent?.getUspString?.() ?? null);
	if (usp && usp !== '1YYN') {
		findings.push({ profile: 'us_ca_gpc', layer: 'headless_gpc', severity: 'high', identifier: `Expected 1YYN, got ${usp}` });
	}
	await caCtx.close();
} finally {
	await browser.close();
}

console.log(JSON.stringify({ url: targetUrl, findings }, null, 2));
if (findings.some((f) => f.severity === 'critical' || f.severity === 'high')) {
	process.exit(1);
}
