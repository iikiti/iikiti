<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

/**
 * Pure, deterministic, zero-ReDoS matcher for coupon email and phone restrictions.
 */
final class CouponPatternMatcher
{
	private const E164_REGEX = '/^\+[1-9]\d{6,14}$/';
	private const MIN_WILDCARD_DIGITS = 4;

	public function normalizeEmail(string $email): ?string
	{
		$trimmed = strtolower(trim($email));
		if ('' === $trimmed || 1 !== substr_count($trimmed, '@')) {
			return null;
		}
		if (false === filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
			return null;
		}

		return $trimmed;
	}

	public function extractEmailDomain(string $email): ?string
	{
		$normalized = $this->normalizeEmail($email);
		if (null === $normalized) {
			return null;
		}
		$atPos = strrpos($normalized, '@');
		if (false === $atPos) {
			return null;
		}

		return substr($normalized, $atPos + 1);
	}

	public function matchesEmailExact(string $candidateEmail, string $pattern): bool
	{
		$normCandidate = $this->normalizeEmail($candidateEmail);
		$normPattern = $this->normalizeEmail($pattern);

		return null !== $normCandidate && null !== $normPattern && $normCandidate === $normPattern;
	}

	public function matchesEmailDomain(string $candidateEmail, string $pattern): bool
	{
		$candidateDomain = $this->extractEmailDomain($candidateEmail);
		if (null === $candidateDomain) {
			return false;
		}

		$p = strtolower(trim($pattern));
		if (str_starts_with($p, '*@')) {
			$p = substr($p, 2);
		} elseif (str_starts_with($p, '@')) {
			$p = substr($p, 1);
		}
		if ('' === $p || str_contains($p, '@') || str_contains($p, '*')) {
			return false;
		}

		// Exact domain boundary comparison — never matches "evilacme.com" for "@acme.com".
		return $candidateDomain === $p;
	}

	public function normalizePhoneE164(string $phone): ?string
	{
		$trimmed = trim($phone);
		if ('' === $trimmed) {
			return null;
		}
		$digits = preg_replace('/\D+/', '', $trimmed);
		if (!is_string($digits) || '' === $digits) {
			return null;
		}
		$e164 = '+'.$digits;
		if (1 !== preg_match(self::E164_REGEX, $e164)) {
			return null;
		}

		return $e164;
	}

	public function matchesPhoneExact(string $candidatePhone, string $pattern): bool
	{
		$normCandidate = $this->normalizePhoneE164($candidatePhone);
		$normPattern = $this->normalizePhoneE164($pattern);

		return null !== $normCandidate && null !== $normPattern && $normCandidate === $normPattern;
	}

	public function matchesPhonePrefix(string $candidatePhone, string $pattern): bool
	{
		$normCandidate = $this->normalizePhoneE164($candidatePhone);
		if (null === $normCandidate) {
			return false;
		}
		$p = rtrim(trim($pattern), '*');
		$digits = preg_replace('/\D+/', '', $p);
		if (!is_string($digits) || strlen($digits) < self::MIN_WILDCARD_DIGITS) {
			return false;
		}

		return str_starts_with($normCandidate, '+'.$digits);
	}

	public function matchesPhoneSuffix(string $candidatePhone, string $pattern): bool
	{
		$normCandidate = $this->normalizePhoneE164($candidatePhone);
		if (null === $normCandidate) {
			return false;
		}
		$p = ltrim(trim($pattern), '*');
		$digits = preg_replace('/\D+/', '', $p);
		if (!is_string($digits) || strlen($digits) < self::MIN_WILDCARD_DIGITS) {
			return false;
		}

		return str_ends_with($normCandidate, $digits);
	}
}
