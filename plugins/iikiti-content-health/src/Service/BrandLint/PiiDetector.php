<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\BrandLint;

use iikiti\CMS\Content\Compliance\ContentTextSegment;
use iikiti\Extension\ContentHealth\Dto\BrandLintFinding;

/**
 * High-precision deterministic PII & secret detector with zero-leakage masking.
 * Never returns raw matched secrets, PANs, SSNs, or IBANs in findings.
 */
final readonly class PiiDetector
{
	private const SSN_PATTERN = '/\b(?!000|666|9\d{2})\d{3}-(?!00)\d{2}-(?!0000)\d{4}\b/';
	private const PAN_CANDIDATE_PATTERN = '/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/';
	private const IBAN_CANDIDATE_PATTERN = '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,3})?\b/i';
	private const PRIVATE_KEY_BLOCK_PATTERN = '/-----BEGIN [A-Z0-9 ]+ PRIVATE KEY-----(?:\r?\n[A-Za-z0-9+\/=\s]{1,10000})?(?:-----END [A-Z0-9 ]+ PRIVATE KEY-----)?/';
	private const AWS_KEY_PATTERN = '/\bAKIA[0-9A-Z]{16}\b/';
	private const STRIPE_LIVE_PATTERN = '/\bsk_live_[A-Za-z0-9]{16,}\b/';
	private const GITHUB_TOKEN_PATTERN = '/\b(?:ghp_[A-Za-z0-9]{30,}|gho_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{20,})\b/';
	private const OPENAI_ANTHROPIC_KEY_PATTERN = '/\b(?:sk-proj-[A-Za-z0-9_-]{20,}|sk-ant-[A-Za-z0-9_-]{20,})\b/';
	private const SLACK_TOKEN_PATTERN = '/\bxox[bp]-[A-Za-z0-9-]{20,}\b/';
	private const EMAIL_PATTERN = '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/';
	private const PHONE_PATTERN = '/(?<!\w)(?:\+?\d{1,3}[\s.-]?)?(?:\(\d{3}\)|\d{3})[\s.-]?\d{3}[\s.-]?\d{4}(?!\w)/';

	/**
	 * @param list<ContentTextSegment> $segments
	 *
	 * @return list<BrandLintFinding>
	 */
	public function analyze(array $segments, bool $flagEmails = false, bool $flagPhones = false): array
	{
		$findings = [];

		foreach ($segments as $segment) {
			$text = $segment->text;
			if ('' === $text) {
				continue;
			}

			// 1. Private keys & API tokens
			if (
				1 === preg_match(self::PRIVATE_KEY_BLOCK_PATTERN, $text) ||
				1 === preg_match(self::AWS_KEY_PATTERN, $text) ||
				1 === preg_match(self::STRIPE_LIVE_PATTERN, $text) ||
				1 === preg_match(self::GITHUB_TOKEN_PATTERN, $text) ||
				1 === preg_match(self::OPENAI_ANTHROPIC_KEY_PATTERN, $text) ||
				1 === preg_match(self::SLACK_TOKEN_PATTERN, $text)
			) {
				$findings[] = new BrandLintFinding(
					code: 'pii_secret_detected',
					category: BrandLintFinding::CATEGORY_PII,
					severity: BrandLintFinding::SEVERITY_ERROR,
					message: 'Potential private key or API secret detected. Remove credentials from content immediately.',
					blockId: $segment->blockId,
					field: $segment->field,
					matchedText: '[REDACTED_SECRET]',
					criterion: 'PII/Secrets',
				);
			}

			// 2. Payment card numbers (Luhn + prefix validated)
			if (preg_match_all(self::PAN_CANDIDATE_PATTERN, $text, $panMatches) > 0) {
				foreach ($panMatches[0] as $candidate) {
					$digits = preg_replace('/\D/', '', $candidate) ?? '';
					if ($this->isValidPaymentCard($digits)) {
						$last4 = substr($digits, -4);
						$findings[] = new BrandLintFinding(
							code: 'pii_payment_card',
							category: BrandLintFinding::CATEGORY_PII,
							severity: BrandLintFinding::SEVERITY_ERROR,
							message: 'Potential payment card number detected (Luhn checksum valid).',
							blockId: $segment->blockId,
							field: $segment->field,
							matchedText: '****-****-****-'.$last4,
							criterion: 'PCI-DSS',
						);
					}
				}
			}

			// 3. US SSN
			if (preg_match_all(self::SSN_PATTERN, $text, $ssnMatches) > 0) {
				foreach ($ssnMatches[0] as $_match) {
					$findings[] = new BrandLintFinding(
						code: 'pii_ssn',
						category: BrandLintFinding::CATEGORY_PII,
						severity: BrandLintFinding::SEVERITY_ERROR,
						message: 'Potential US Social Security Number (SSN) detected.',
						blockId: $segment->blockId,
						field: $segment->field,
						matchedText: '[REDACTED_SSN]',
						criterion: 'PII',
					);
				}
			}

			// 4. IBAN (ISO 13616 mod-97 validated)
			if (preg_match_all(self::IBAN_CANDIDATE_PATTERN, $text, $ibanMatches) > 0) {
				foreach ($ibanMatches[0] as $candidate) {
					$compact = strtoupper(str_replace(' ', '', $candidate));
					if ($this->isValidIban($compact)) {
						$findings[] = new BrandLintFinding(
							code: 'pii_iban',
							category: BrandLintFinding::CATEGORY_PII,
							severity: BrandLintFinding::SEVERITY_ERROR,
							message: 'Potential bank account IBAN detected (mod-97 checksum valid).',
							blockId: $segment->blockId,
							field: $segment->field,
							matchedText: '[REDACTED_IBAN]',
							criterion: 'PII',
						);
					}
				}
			}

			// 5. Optional email detection
			if ($flagEmails && preg_match_all(self::EMAIL_PATTERN, $text, $emailMatches) > 0) {
				$findings[] = new BrandLintFinding(
					code: 'pii_email',
					category: BrandLintFinding::CATEGORY_PII,
					severity: BrandLintFinding::SEVERITY_WARNING,
					message: sprintf('Email address detected (%d occurrence%s). Confirm it is intended for public display.', count($emailMatches[0]), 1 === count($emailMatches[0]) ? '' : 's'),
					blockId: $segment->blockId,
					field: $segment->field,
					matchedText: '[REDACTED_EMAIL]',
					criterion: 'PII',
				);
			}

			// 6. Optional phone detection
			if ($flagPhones && preg_match_all(self::PHONE_PATTERN, $text, $phoneMatches) > 0) {
				$findings[] = new BrandLintFinding(
					code: 'pii_phone',
					category: BrandLintFinding::CATEGORY_PII,
					severity: BrandLintFinding::SEVERITY_WARNING,
					message: sprintf('Phone number detected (%d occurrence%s). Confirm it is intended for public display.', count($phoneMatches[0]), 1 === count($phoneMatches[0]) ? '' : 's'),
					blockId: $segment->blockId,
					field: $segment->field,
					matchedText: '[REDACTED_PHONE]',
					criterion: 'PII',
				);
			}
		}

		return $findings;
	}

	/**
	 * Redacts all detectable PII & secrets from text prior to any outbound LLM call.
	 */
	public function redact(string $text, bool $redactEmails = true, bool $redactPhones = true): string
	{
		if ('' === $text) {
			return '';
		}

		$result = (string) preg_replace(
			[
				self::PRIVATE_KEY_BLOCK_PATTERN,
				self::AWS_KEY_PATTERN,
				self::STRIPE_LIVE_PATTERN,
				self::GITHUB_TOKEN_PATTERN,
				self::OPENAI_ANTHROPIC_KEY_PATTERN,
				self::SLACK_TOKEN_PATTERN,
			],
			'[REDACTED_SECRET]',
			$text,
		);
		$result = (string) preg_replace(self::SSN_PATTERN, '[REDACTED_SSN]', $result);

		$result = (string) preg_replace_callback(
			self::PAN_CANDIDATE_PATTERN,
			fn (array $m): string => $this->isValidPaymentCard(preg_replace('/\D/', '', $m[0]) ?? '') ? '[REDACTED_CARD]' : $m[0],
			$result,
		);

		$result = (string) preg_replace_callback(
			self::IBAN_CANDIDATE_PATTERN,
			fn (array $m): string => $this->isValidIban(strtoupper(str_replace(' ', '', $m[0]))) ? '[REDACTED_IBAN]' : $m[0],
			$result,
		);

		if ($redactEmails) {
			$result = (string) preg_replace(self::EMAIL_PATTERN, '[REDACTED_EMAIL]', $result);
		}
		if ($redactPhones) {
			$result = (string) preg_replace(self::PHONE_PATTERN, '[REDACTED_PHONE]', $result);
		}

		return $result;
	}

	public function isValidPaymentCard(string $digits): bool
	{
		$len = strlen($digits);
		if ($len < 13 || $len > 19 || !ctype_digit($digits)) {
			return false;
		}
		if (1 !== preg_match('/^(?:4|5[1-5]|3[47]|6011|65|222[1-9]|22[3-9]\d|2[3-6]\d{2}|27[01]\d|2720)/', $digits)) {
			return false;
		}

		$sum = 0;
		$double = false;
		for ($i = $len - 1; $i >= 0; --$i) {
			$d = (int) $digits[$i];
			if ($double) {
				$d *= 2;
				if ($d > 9) {
					$d -= 9;
				}
			}
			$sum += $d;
			$double = !$double;
		}

		return 0 === ($sum % 10);
	}

	public function isValidIban(string $iban): bool
	{
		$len = strlen($iban);
		if ($len < 15 || $len > 34 || 1 !== preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]+$/', $iban)) {
			return false;
		}

		$rearranged = substr($iban, 4).substr($iban, 0, 4);
		$remainder = 0;
		$rLen = strlen($rearranged);
		for ($i = 0; $i < $rLen; ++$i) {
			$ch = $rearranged[$i];
			if (ctype_digit($ch)) {
				$remainder = ($remainder * 10 + (int) $ch) % 97;
			} else {
				$val = ord($ch) - 55; // A=10 .. Z=35
				$remainder = ($remainder * 100 + $val) % 97;
			}
		}

		return 1 === $remainder;
	}
}
