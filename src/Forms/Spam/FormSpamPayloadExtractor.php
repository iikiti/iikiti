<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Spam;

/**
 * Schema-aware extractor and normalizer for emails, phone numbers, and
 * author/content metadata from normalized form submission payloads.
 */
final class FormSpamPayloadExtractor
{
	private const EMAIL_REGEX = '/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i';
	private const PHONE_KEY_REGEX = '/(?:^|[_-])(phone|tel|telephone|mobile|cell)(?:$|[_-])/i';
	private const SENSITIVE_KEY_REGEX = '/password|passwd|secret|token|ssn|credit_?card|cvv|cvc/i';
	private const MAX_IDENTIFIERS_PER_SUBMISSION = 10;
	private const MAX_CONTENT_BYTES = 65536;

	/**
	 * @param array<string,mixed>       $payload
	 * @param list<array<string,mixed>> $fieldsSchema
	 *
	 * @return list<string>
	 */
	public static function extractEmails(array $payload, array $fieldsSchema = [], bool $strictFieldsOnly = false): array
	{
		$schemaTypes = self::indexSchemaTypes($fieldsSchema);
		$found = [];

		self::walkPayload($payload, static function (string $key, string $value) use ($schemaTypes, $strictFieldsOnly, &$found): void {
			if (count($found) >= self::MAX_IDENTIFIERS_PER_SUBMISSION) {
				return;
			}
			$type = $schemaTypes[$key] ?? '';
			$trimmed = trim($value);
			if ('' === $trimmed) {
				return;
			}

			if ('email' === $type || 1 === preg_match('/(?:^|[_-])(email|e_mail|mail)(?:$|[_-])/i', $key)) {
				$normalized = self::normalizeEmail($trimmed);
				if (null !== $normalized) {
					$found[$normalized] = $normalized;

					return;
				}
			}

			if ($strictFieldsOnly) {
				return;
			}

			if (preg_match_all(self::EMAIL_REGEX, $trimmed, $matches) > 0) {
				foreach ($matches[0] as $candidate) {
					if (count($found) >= self::MAX_IDENTIFIERS_PER_SUBMISSION) {
						break;
					}
					$normalized = self::normalizeEmail($candidate);
					if (null !== $normalized) {
						$found[$normalized] = $normalized;
					}
				}
			}
		});

		return array_values($found);
	}

	/**
	 * @param array<string,mixed>       $payload
	 * @param list<array<string,mixed>> $fieldsSchema
	 *
	 * @return list<string>
	 */
	public static function extractPhones(array $payload, array $fieldsSchema = []): array
	{
		$schemaTypes = self::indexSchemaTypes($fieldsSchema);
		$found = [];

		self::walkPayload($payload, static function (string $key, string $value) use ($schemaTypes, &$found): void {
			if (count($found) >= self::MAX_IDENTIFIERS_PER_SUBMISSION) {
				return;
			}
			$type = $schemaTypes[$key] ?? '';
			if (!in_array($type, ['tel', 'phone'], true) && 1 !== preg_match(self::PHONE_KEY_REGEX, $key)) {
				return;
			}

			$normalized = self::normalizePhone($value);
			if (null !== $normalized) {
				$found[$normalized] = $normalized;
			}
		});

		return array_values($found);
	}

	public static function normalizeEmail(string $raw): ?string
	{
		$normalized = mb_strtolower(trim($raw));
		if ('' === $normalized || false === filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
			return null;
		}

		return $normalized;
	}

	public static function normalizePhone(string $raw): ?string
	{
		$trimmed = trim($raw);
		if ('' === $trimmed) {
			return null;
		}

		$hasLeadingPlus = str_starts_with($trimmed, '+');
		$digits = preg_replace('/\D+/', '', $trimmed) ?? '';
		$len = strlen($digits);
		if ($len < 7 || $len > 15) {
			return null;
		}

		return ($hasLeadingPlus ? '+' : '').$digits;
	}

	public static function maskEmail(string $email): string
	{
		$parts = explode('@', $email, 2);
		if (2 !== count($parts)) {
			return '***';
		}
		[$local, $domain] = $parts;
		$len = mb_strlen($local);
		$prefix = match (true) {
			$len <= 1 => '',
			2 === $len => mb_substr($local, 0, 1),
			default => mb_substr($local, 0, 2),
		};

		return $prefix.'***@'.$domain;
	}

	public static function maskPhone(string $phone): string
	{
		$digits = preg_replace('/\D+/', '', $phone) ?? '';
		$len = strlen($digits);
		if ($len <= 4) {
			return '***';
		}
		$prefix = str_starts_with($phone, '+') ? '+' : '';

		return $prefix.'***-***-'.substr($digits, -4);
	}

	/**
	 * Extracts canonical author/content fields for remote spam checkers (e.g., Akismet).
	 * Excludes password, hidden, and sensitive fields and caps total content length.
	 *
	 * @param array<string,mixed>       $payload
	 * @param list<array<string,mixed>> $fieldsSchema
	 *
	 * @return array{authorName:?string,authorEmail:?string,authorUrl:?string,content:string}
	 */
	public static function extractContentSummary(array $payload, array $fieldsSchema = []): array
	{
		$schemaTypes = self::indexSchemaTypes($fieldsSchema);
		$authorName = null;
		$authorEmail = null;
		$authorUrl = null;
		$contentParts = [];

		self::walkPayload($payload, static function (string $key, string $value) use ($schemaTypes, &$authorName, &$authorEmail, &$authorUrl, &$contentParts): void {
			$trimmed = trim($value);
			if ('' === $trimmed) {
				return;
			}
			$type = $schemaTypes[$key] ?? '';
			if (in_array($type, ['password', 'hidden'], true) || 1 === preg_match(self::SENSITIVE_KEY_REGEX, $key)) {
				return;
			}

			if (null === $authorEmail && ('email' === $type || 1 === preg_match('/(?:^|[_-])(email|e_mail)(?:$|[_-])/i', $key))) {
				$authorEmail = self::normalizeEmail($trimmed);
			}
			if (null === $authorUrl && ('url' === $type || 1 === preg_match('/(?:^|[_-])(website|url|homepage)(?:$|[_-])/i', $key))) {
				$authorUrl = $trimmed;
			}
			if (null === $authorName && 1 === preg_match('/^(name|full_?name|author|author_?name|first_?name|your_?name)$/i', $key)) {
				$authorName = $trimmed;
			}

			$contentParts[] = $trimmed;
		});

		if (null === $authorEmail) {
			$emails = self::extractEmails($payload, $fieldsSchema, strictFieldsOnly: true);
			$authorEmail = $emails[0] ?? null;
		}

		$content = implode("\n", $contentParts);
		if (strlen($content) > self::MAX_CONTENT_BYTES) {
			$content = mb_strcut($content, 0, self::MAX_CONTENT_BYTES, 'UTF-8');
		}

		return [
			'authorName' => $authorName,
			'authorEmail' => $authorEmail,
			'authorUrl' => $authorUrl,
			'content' => $content,
		];
	}

	/**
	 * @param list<array<string,mixed>> $fieldsSchema
	 *
	 * @return array<string,string>
	 */
	private static function indexSchemaTypes(array $fieldsSchema): array
	{
		$map = [];
		foreach ($fieldsSchema as $field) {
			$name = is_string($field['name'] ?? null) ? trim($field['name']) : '';
			$type = is_string($field['type'] ?? null) ? strtolower(trim($field['type'])) : '';
			if ('' !== $name && '' !== $type) {
				$map[$name] = $type;
			}
		}

		return $map;
	}

	/**
	 * @param array<mixed>                 $data
	 * @param callable(string,string):void $visitor
	 */
	private static function walkPayload(array $data, callable $visitor, string $parentKey = ''): void
	{
		foreach ($data as $key => $val) {
			$resolvedKey = is_string($key) ? $key : $parentKey;
			if (is_string($val)) {
				$visitor($resolvedKey, $val);
			} elseif (is_int($val) || is_float($val)) {
				$visitor($resolvedKey, (string) $val);
			} elseif (is_array($val)) {
				self::walkPayload($val, $visitor, $resolvedKey);
			}
		}
	}
}
