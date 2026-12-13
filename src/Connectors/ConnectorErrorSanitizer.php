<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

/**
 * Strips URLs, query parameters, Bearer tokens, and excessive detail from
 * exception or upstream error messages before persisting to zero-PII sync ledgers
 * or returning them via Admin APIs.
 */
final class ConnectorErrorSanitizer
{
	public static function sanitize(string $message, string $fallback = 'Connector operation failed.'): string
	{
		$clean = preg_replace('/https?:\/\/[^\s"\'<>]+/i', '[redacted-url]', $message) ?? $message;
		$clean = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [redacted]', $clean) ?? $clean;
		$clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);

		if ('' === $clean) {
			return $fallback;
		}

		return mb_substr($clean, 0, 220);
	}
}
