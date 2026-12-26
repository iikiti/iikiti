#!/usr/bin/env node
/**
 * Optional headless Playwright probe for Content Health Consent Drift Scanner.
 * Usage: node consent-drift-probe.mjs --timeout-ms=20000 '[{"path":"/","url":"https://example.com/"}]'
 */
const args = process.argv.slice(2);
const timeoutArg = args.find((a) => a.startsWith('--timeout-ms='));
const timeoutMs = timeoutArg ? Math.max(5000, Math.min(30000, parseInt(timeoutArg.split('=')[1], 10) || 20000)) : 20000;
const jsonArg = args.find((a) => !a.startsWith('--'));

if (!jsonArg) {
	process.stdout.write('[]');
	process.exit(0);
}

let targets = [];
try {
	targets = JSON.parse(jsonArg);
} catch {
	process.stdout.write('[]');
	process.exit(0);
}

function isBlockedHost(hostname) {
	const h = String(hostname || '').toLowerCase().replace(/^\[|\]$/g, '');
	if (!h || h === 'localhost' || h.endsWith('.localhost') || h.endsWith('.local')) return true;
	if (h === '::1' || h.startsWith('fe80:') || h.startsWith('fc') || h.startsWith('fd')) return true;
	const parts = h.split('.').map(Number);
	if (parts.length === 4 && parts.every((n) => Number.isInteger(n) && n >= 0 && n <= 255)) {
		const [a, b] = parts;
		if (a === 127 || a === 10 || a === 0) return true;
		if (a === 169 && b === 254) return true;
		if (a === 172 && b >= 16 && b <= 31) return true;
		if (a === 192 && b === 168) return true;
		if (a === 100 && b >= 64 && b <= 127) return true;
	}
	return false;
}

let chromium;
try {
	({ chromium } = await import('playwright'));
} catch {
	process.stdout.write('[]');
	process.exit(0);
}

const results = [];
let browser;
try {
	browser = await chromium.launch({ headless: true });
	for (const target of targets.slice(0, 10)) {
		const context = await browser.newContext();
		const page = await context.newPage();
		const externalOrigins = new Set();
		let siteOrigin = '';
		try {
			const parsed = new URL(target.url);
			if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
				await context.close();
				continue;
			}
			if (isBlockedHost(parsed.hostname)) {
				await context.close();
				continue;
			}
			siteOrigin = parsed.origin;
		} catch {
			await context.close();
			continue;
		}

		// SSRF guard: block non-HTTP(S) schemes and internal/private IP literals on every sub-resource & redirect.
		await page.route('**/*', async (route) => {
			try {
				const u = new URL(route.request().url());
				if (u.protocol !== 'https:' && u.protocol !== 'http:') {
					await route.abort();
					return;
				}
				if (u.origin && u.origin !== 'null' && u.origin !== siteOrigin) {
					externalOrigins.add(u.origin);
					await route.abort();
					return;
				}
				if (isBlockedHost(u.hostname)) {
					await route.abort();
					return;
				}
				await route.continue();
			} catch {
				await route.abort();
			}
		});

		try {
			await page.goto(target.url, { waitUntil: 'networkidle', timeout: timeoutMs });
			const cookies = (await context.cookies()).map((c) => c.name);
			const storage = await page.evaluate(() => ({
				localStorage: Object.keys(window.localStorage || {}),
				sessionStorage: Object.keys(window.sessionStorage || {}),
			}));
			results.push({
				path: target.path,
				cookies,
				localStorage: storage.localStorage,
				sessionStorage: storage.sessionStorage,
				externalOrigins: [...externalOrigins],
			});
		} catch {
			// Skip timed-out or unreachable pages gracefully.
		} finally {
			await context.close();
		}
	}
} finally {
	if (browser) {
		await browser.close();
	}
}

process.stdout.write(JSON.stringify(results));
