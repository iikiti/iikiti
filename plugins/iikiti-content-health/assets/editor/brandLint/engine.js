/**
 * Client-side deterministic mirror of BrandComplianceLinterService.
 * Runs instantaneously in the Block Editor with zero LLM cost and zero raw PII leakage.
 */

const SSN_RE = /\b(?!000|666|9\d{2})\d{3}-(?!00)\d{2}-(?!0000)\d{4}\b/g;
const PAN_RE = /(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/g;
const IBAN_RE = /\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,3})?\b/gi;
const SECRET_RES = [
	/-----BEGIN [A-Z0-9 ]+ PRIVATE KEY-----(?:\r?\n[A-Za-z0-9+/=\s]{1,10000})?(?:-----END [A-Z0-9 ]+ PRIVATE KEY-----)?/,
	/\bAKIA[0-9A-Z]{16}\b/,
	/\bsk_live_[A-Za-z0-9]{16,}\b/,
	/\b(?:ghp_[A-Za-z0-9]{30,}|gho_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{20,})\b/,
	/\b(?:sk-proj-[A-Za-z0-9_-]{20,}|sk-ant-[A-Za-z0-9_-]{20,})\b/,
	/\bxox[bp]-[A-Za-z0-9-]{20,}\b/,
];
const EMAIL_RE = /\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/g;
const PHONE_RE = /(?<!\w)(?:\+?\d{1,3}[\s.-]?)?(?:\(\d{3}\)|\d{3})[\s.-]?\d{3}[\s.-]?\d{4}(?!\w)/g;
const PASSIVE_RE = /\b(?:am|is|are|was|were|be|been|being)\s+(?:\w+ed|built|done|made|seen|taken|given|found|known|written|chosen|shown|kept|held|sent|paid|sold|told|left|brought|caught|taught|thought)\b/gi;
const TEXT_FIELDS = ['text', 'title', 'heading', 'label', 'caption', 'alt', 'placeholder', 'ariaLabel', 'summary'];

function escapeRegex(value) {
	return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function stripHtml(html) {
	if (!html) return '';
	const str = String(html);
	if (!str.includes('<') && !str.includes('&')) return str.replace(/\s+/g, ' ').trim();
	return str
		.replace(/(<\/?(?:p|div|li|h[1-6]|br|td|th|blockquote|tr|section|article|header|footer)(?:\s[^>]*)?>)/gi, ' $1 ')
		.replace(/<[^>]*>/g, '')
		.replace(/&nbsp;/gi, ' ')
		.replace(/&amp;/gi, '&')
		.replace(/&lt;/gi, '<')
		.replace(/&gt;/gi, '>')
		.replace(/&quot;/gi, '"')
		.replace(/&#39;/g, "'")
		.replace(/\s+/g, ' ')
		.trim();
}

export function isValidPaymentCard(digits) {
	if (!/^\d{13,19}$/.test(digits)) return false;
	if (!/^(?:4|5[1-5]|3[47]|6011|65|222[1-9]|22[3-9]\d|2[3-6]\d{2}|27[01]\d|2720)/.test(digits)) return false;
	let sum = 0;
	let dbl = false;
	for (let i = digits.length - 1; i >= 0; i--) {
		let d = digits.charCodeAt(i) - 48;
		if (dbl) {
			d *= 2;
			if (d > 9) d -= 9;
		}
		sum += d;
		dbl = !dbl;
	}
	return sum % 10 === 0;
}

export function isValidIban(raw) {
	const iban = String(raw).toUpperCase().replace(/ /g, '');
	if (iban.length < 15 || iban.length > 34 || !/^[A-Z]{2}\d{2}[A-Z0-9]+$/.test(iban)) return false;
	const rearranged = iban.slice(4) + iban.slice(0, 4);
	let remainder = 0;
	for (let i = 0; i < rearranged.length; i++) {
		const code = rearranged.charCodeAt(i);
		if (code >= 48 && code <= 57) {
			remainder = (remainder * 10 + (code - 48)) % 97;
		} else {
			remainder = (remainder * 100 + (code - 55)) % 97;
		}
	}
	return remainder === 1;
}

export function extractSegmentsFromTree(tree, title = '') {
	const segments = [];
	if (title && String(title).trim()) {
		segments.push({ text: stripHtml(title), blockId: null, field: 'title', regionId: 'meta', raw: String(title) });
	}
	const walk = (nodes, regionId) => {
		if (!Array.isArray(nodes)) return;
		for (const node of nodes) {
			if (!node || typeof node !== 'object') continue;
			const blockId = typeof node.id === 'string' && node.id ? node.id : null;
			const content = node.content && typeof node.content === 'object' ? node.content : {};
			for (const field of TEXT_FIELDS) {
				if (typeof content[field] === 'string' && content[field].trim()) {
					const plain = stripHtml(content[field]);
					if (plain) segments.push({ text: plain, blockId, field, regionId, raw: content[field] });
				}
			}
			if (typeof content.content === 'string' && content.content.trim()) {
				const plain = stripHtml(content.content);
				if (plain) segments.push({ text: plain, blockId, field: 'content', regionId, raw: content.content });
			}
			if (Array.isArray(node.children)) walk(node.children, regionId);
		}
	};
	if (tree && typeof tree === 'object') {
		for (const [regionId, regionNodes] of Object.entries(tree)) {
			walk(regionNodes, regionId);
		}
	}
	return segments;
}

function countSyllables(word) {
	let clean = word.toLowerCase().replace(/[^a-z]/g, '');
	if (!clean) return 0;
	if (clean.length <= 3) return 1;
	clean = clean.replace(/(?:[^laeiouy]es|ed|[^laeiouy]e)$/, '').replace(/^y/, '');
	const m = clean.match(/[aeiouy]{1,2}/g);
	return Math.max(1, m ? m.length : 1);
}

function buildLiteralPattern(phrase, { wholeWord = true, caseSensitive = false } = {}) {
	const trimmed = String(phrase).trim();
	const q = escapeRegex(trimmed);
	const start = wholeWord && /^[\p{L}\p{N}_]/u.test(trimmed) ? '(?<![\\p{L}\\p{N}_])' : '';
	const end = wholeWord && /[\p{L}\p{N}_]$/u.test(trimmed) ? '(?![\\p{L}\\p{N}_])' : '';
	return new RegExp(`${start}${q}${end}`, caseSensitive ? 'gu' : 'giu');
}

function resolveStyleGuide(styleGuides, locale) {
	if (!Array.isArray(styleGuides)) return null;
	let fallback = null;
	for (const g of styleGuides) {
		if (!g || !g.enabled) continue;
		if (locale && g.locale === locale) return g;
		if (!g.locale) fallback = g;
	}
	return fallback;
}

export function runBrandComplianceChecks(tree, config, { locale = '', contentType = 'page', path = null, title = '' } = {}) {
	if (!config || config.mode === 'off') {
		return { findings: [], errorCount: 0, warningCount: 0, countsByCategory: { glossary: 0, pii: 0, regulatory: 0, tone: 0 }, hasPiiErrors: false };
	}

	const segments = extractSegmentsFromTree(tree, title);
	const findings = [];
	const normalizedLocale = typeof locale === 'string' ? locale.trim() : '';

	// 1. PII & secrets
	if (config.piiEnabled !== false) {
		for (const seg of segments) {
			const text = seg.text;
			if (!text) continue;

			if (SECRET_RES.some((re) => re.test(text))) {
				findings.push({
					code: 'pii_secret_detected',
					category: 'pii',
					severity: 'error',
					message: 'Potential private key or API secret detected. Remove credentials from content immediately.',
					blockId: seg.blockId,
					field: seg.field,
					matchedText: '[REDACTED_SECRET]',
					criterion: 'PII/Secrets',
				});
			}

			const panMatches = text.match(PAN_RE) ?? [];
			for (const candidate of panMatches) {
				const digits = candidate.replace(/\D/g, '');
				if (isValidPaymentCard(digits)) {
					findings.push({
						code: 'pii_payment_card',
						category: 'pii',
						severity: 'error',
						message: 'Potential payment card number detected (Luhn checksum valid).',
						blockId: seg.blockId,
						field: seg.field,
						matchedText: `****-****-****-${digits.slice(-4)}`,
						criterion: 'PCI-DSS',
					});
				}
			}

			const ssnMatches = text.match(SSN_RE) ?? [];
			for (let i = 0; i < ssnMatches.length; i++) {
				findings.push({
					code: 'pii_ssn',
					category: 'pii',
					severity: 'error',
					message: 'Potential US Social Security Number (SSN) detected.',
					blockId: seg.blockId,
					field: seg.field,
					matchedText: '[REDACTED_SSN]',
					criterion: 'PII',
				});
			}

			const ibanMatches = text.match(IBAN_RE) ?? [];
			for (const candidate of ibanMatches) {
				if (isValidIban(candidate)) {
					findings.push({
						code: 'pii_iban',
						category: 'pii',
						severity: 'error',
						message: 'Potential bank account IBAN detected (mod-97 checksum valid).',
						blockId: seg.blockId,
						field: seg.field,
						matchedText: '[REDACTED_IBAN]',
						criterion: 'PII',
					});
				}
			}

			if (config.piiFlagEmails) {
				const emails = text.match(EMAIL_RE) ?? [];
				if (emails.length > 0) {
					findings.push({
						code: 'pii_email',
						category: 'pii',
						severity: 'warning',
						message: `Email address detected (${emails.length} occurrence${emails.length === 1 ? '' : 's'}). Confirm it is intended for public display.`,
						blockId: seg.blockId,
						field: seg.field,
						matchedText: '[REDACTED_EMAIL]',
						criterion: 'PII',
					});
				}
			}

			if (config.piiFlagPhones) {
				const phones = text.match(PHONE_RE) ?? [];
				if (phones.length > 0) {
					findings.push({
						code: 'pii_phone',
						category: 'pii',
						severity: 'warning',
						message: `Phone number detected (${phones.length} occurrence${phones.length === 1 ? '' : 's'}). Confirm it is intended for public display.`,
						blockId: seg.blockId,
						field: seg.field,
						matchedText: '[REDACTED_PHONE]',
						criterion: 'PII',
					});
				}
			}
		}
	}

	// 2. Glossary terms
	const terms = Array.isArray(config.glossaryTerms) ? config.glossaryTerms : [];
	const allowedAcronyms = new Set();
	for (const term of terms) {
		if (!term || !term.enabled || !term.phrase) continue;
		if (term.locale && term.locale !== normalizedLocale) continue;
		if (term.ruleType === 'preferred') {
			if (/^[A-Z]{2,}$/.test(term.phrase)) allowedAcronyms.add(term.phrase);
			continue;
		}
		if (term.preferredReplacement && /^[A-Z]{2,}$/.test(term.preferredReplacement)) {
			allowedAcronyms.add(term.preferredReplacement);
		}
		if (term.ruleType === 'case_sensitive') {
			const ciPattern = buildLiteralPattern(term.phrase, { wholeWord: term.wholeWord !== false, caseSensitive: false });
			for (const seg of segments) {
				if (!seg.text) continue;
				const nonExact = Array.from(seg.text.matchAll(ciPattern)).find((m) => m[0] !== term.phrase);
				if (!nonExact) continue;
				findings.push({
					code: `glossary_${term.category ?? 'terminology'}_${term.id ?? 0}`,
					category: 'glossary',
					severity: term.severity === 'error' ? 'error' : 'warning',
					message: `Use exact casing "${term.phrase}".${term.rationale ? ` ${term.rationale}` : ''}`,
					blockId: seg.blockId,
					field: seg.field,
					matchedText: nonExact[0],
					suggestion: term.preferredReplacement || term.phrase,
					ruleId: term.id ?? null,
					criterion: term.category ?? 'Terminology',
				});
			}
			continue;
		}
		const pattern = buildLiteralPattern(term.phrase, {
			wholeWord: term.wholeWord !== false,
			caseSensitive: term.caseSensitive === true,
		});
		for (const seg of segments) {
			if (!seg.text) continue;
			pattern.lastIndex = 0;
			const match = pattern.exec(seg.text);
			if (!match) continue;
			const replacement = term.preferredReplacement || null;
			findings.push({
				code: `glossary_${term.category ?? 'terminology'}_${term.id ?? 0}`,
				category: 'glossary',
				severity: term.severity === 'error' ? 'error' : 'warning',
				message: `${replacement ? `Avoid "${term.phrase}" — use "${replacement}" instead.` : `Avoid non-approved term "${term.phrase}".`}${term.rationale ? ` ${term.rationale}` : ''}`,
				blockId: seg.blockId,
				field: seg.field,
				matchedText: match[0],
				suggestion: replacement,
				ruleId: term.id ?? null,
				criterion: term.category ?? 'Terminology',
			});
		}
	}

	// 3. Regulatory claims & required disclaimers
	const regRules = Array.isArray(config.regulatoryRules) ? config.regulatoryRules : [];
	const docLower = segments.map((s) => s.text).join('\n').toLowerCase();
	const normType = String(contentType || 'page').toLowerCase();
	const normPath = path ? `/${String(path).replace(/^\/+/, '')}` : null;

	for (const rule of regRules) {
		if (!rule || !rule.enabled) continue;
		if (rule.locale && rule.locale !== normalizedLocale) continue;
		if (rule.contentType && rule.contentType !== '*' && String(rule.contentType).toLowerCase() !== normType) continue;
		if (rule.pathPrefix) {
			const trimmedPrefix = String(rule.pathPrefix).replace(/\/+$/, '');
			if (!normPath || (normPath !== rule.pathPrefix && normPath !== trimmedPrefix && !normPath.startsWith(`${trimmedPrefix}/`))) {
				continue;
			}
		}

		const triggers = (Array.isArray(rule.triggerPhrases) ? rule.triggerPhrases : []).map((t) => String(t).trim()).filter(Boolean);
		if (rule.ruleKind === 'prohibited_claim') {
			for (const phrase of triggers) {
				const re = buildLiteralPattern(phrase, { wholeWord: true, caseSensitive: false });
				for (const seg of segments) {
					re.lastIndex = 0;
					const m = re.exec(seg.text);
					if (m) {
						findings.push({
							code: `reg_prohibited_${rule.id ?? 0}`,
							category: 'regulatory',
							severity: rule.severity === 'warning' ? 'warning' : 'error',
							message: `Prohibited claim detected (${rule.name}): "${phrase}".${rule.rationale ? ` ${rule.rationale}` : ''}`,
							blockId: seg.blockId,
							field: seg.field,
							matchedText: m[0],
							ruleId: rule.id ?? null,
							criterion: rule.name,
						});
					}
				}
			}
		} else if (rule.ruleKind === 'required_disclaimer') {
			const triggered = triggers.length === 0 || triggers.some((t) => buildLiteralPattern(t, { wholeWord: true, caseSensitive: false }).test(docLower));
			if (!triggered) continue;
			const matchPhrases = Array.isArray(rule.disclaimerMatchPhrases) && rule.disclaimerMatchPhrases.length > 0
				? rule.disclaimerMatchPhrases
				: (rule.requiredDisclaimerText ? [rule.requiredDisclaimerText] : []);
			const found = matchPhrases.some((p) => {
				const needle = String(p).trim().toLowerCase();
				return needle !== '' && docLower.includes(needle);
			});
			if (!found) {
				findings.push({
					code: `reg_disclaimer_missing_${rule.id ?? 0}`,
					category: 'regulatory',
					severity: rule.severity === 'warning' ? 'warning' : 'error',
					message: `Missing required disclaimer: ${rule.name}.${rule.rationale ? ` ${rule.rationale}` : ''}`,
					blockId: null,
					field: 'document',
					suggestion: rule.requiredDisclaimerText || null,
					ruleId: rule.id ?? null,
					criterion: rule.name,
				});
			}
		}
	}

	// 4. Deterministic tone & readability heuristics
	const guide = resolveStyleGuide(config.styleGuides, normalizedLocale);
	if (guide) {
		let totalWords = 0;
		let totalSentences = 0;
		let totalSyllables = 0;
		let totalExclamations = 0;
		let totalPassive = 0;

		for (const seg of segments) {
			const text = seg.text.trim();
			if (!text) continue;
			const words = text.match(/[\p{L}\p{N}']+/gu) ?? [];
			totalWords += words.length;
			for (const w of words) totalSyllables += countSyllables(w);
			totalExclamations += (text.match(/!/g) ?? []).length;

			const sentences = text.split(/(?<=[.!?])\s+/u).map((s) => s.trim()).filter(Boolean);
			totalSentences += sentences.length;

			if (guide.maxSentenceWords) {
				for (const s of sentences) {
					const sw = (s.match(/[\p{L}\p{N}']+/gu) ?? []).length;
					if (sw > guide.maxSentenceWords) {
						findings.push({
							code: 'tone_long_sentence',
							category: 'tone',
							severity: 'warning',
							message: `Sentence has ${sw} words (target max: ${guide.maxSentenceWords}).`,
							blockId: seg.blockId,
							field: seg.field,
							criterion: 'Sentence Length',
						});
					}
				}
			}

			if (guide.disallowAllCaps) {
				const caps = text.match(/\b[A-Z]{4,}\b/g) ?? [];
				const flagged = caps.find((c) => !allowedAcronyms.has(c));
				if (flagged) {
					findings.push({
						code: 'tone_all_caps',
						category: 'tone',
						severity: 'warning',
						message: `Avoid ALL-CAPS emphasis ("${flagged}").`,
						blockId: seg.blockId,
						field: seg.field,
						matchedText: flagged,
						suggestion: flagged[0] + flagged.slice(1).toLowerCase(),
						criterion: 'Formatting',
					});
				}
			}

			totalPassive += (text.match(PASSIVE_RE) ?? []).length;
		}

		if (guide.readingLevelTarget && totalWords >= 30 && totalSentences > 0) {
			const fk = 0.39 * (totalWords / totalSentences) + 11.8 * (totalSyllables / totalWords) - 15.59;
			if (fk > guide.readingLevelTarget + 2.0) {
				findings.push({
					code: 'tone_reading_level',
					category: 'tone',
					severity: 'warning',
					message: `Estimated reading level is Grade ${fk.toFixed(1)} (target: Grade ${guide.readingLevelTarget}).`,
					blockId: null,
					field: 'document',
					criterion: 'Readability',
				});
			}
		}

		if (guide.maxExclamationPer100Words != null && totalWords >= 20) {
			const density = (totalExclamations / totalWords) * 100;
			if (density > guide.maxExclamationPer100Words) {
				findings.push({
					code: 'tone_exclamation_density',
					category: 'tone',
					severity: 'warning',
					message: `Exclamation density is ${density.toFixed(1)} per 100 words (target max: ${guide.maxExclamationPer100Words}).`,
					blockId: null,
					field: 'document',
					criterion: 'Punctuation',
				});
			}
		}

		if (guide.passiveVoiceMaxPct != null && totalSentences >= 3) {
			const pct = (totalPassive / totalSentences) * 100;
			if (pct > guide.passiveVoiceMaxPct) {
				findings.push({
					code: 'tone_passive_voice',
					category: 'tone',
					severity: 'warning',
					message: `Passive-voice ratio is approximately ${Math.round(pct)}% (target max: ${guide.passiveVoiceMaxPct}%).`,
					blockId: null,
					field: 'document',
					criterion: 'Active Voice',
				});
			}
		}
	}

	const countsByCategory = { glossary: 0, pii: 0, regulatory: 0, tone: 0 };
	let errorCount = 0;
	let warningCount = 0;
	let hasPiiErrors = false;
	for (const f of findings) {
		countsByCategory[f.category] = (countsByCategory[f.category] ?? 0) + 1;
		if (f.severity === 'error') {
			errorCount++;
			if (f.category === 'pii') hasPiiErrors = true;
		} else {
			warningCount++;
		}
	}

	return { findings, errorCount, warningCount, countsByCategory, hasPiiErrors };
}
