<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

/**
 * Strips URLs, DSNs, query parameters, auth headers, and provider keys from
 * exception or upstream error messages before persisting to zero-PII sync ledgers
 * or returning them via Admin APIs.
 */
final class ConnectorErrorSanitizer
{
	public static function sanitize(string $message, string $fallback = 'Connector operation failed.'): string
	{
		$clean = preg_replace('/[a-z][a-z0-9+.-]*:\/\/[^\s"\'<>]+/i', '[redacted-url]', $message) ?? $message;
		$clean = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [redacted]', $clean) ?? $clean;
		$clean = preg_replace('/Basic\s+[A-Za-z0-9+\/=]+/i', 'Basic [redacted]', $clean) ?? $clean;
		$clean = preg_replace('/Credential=[^\s,]+/i', 'Credential=[redacted]', $clean) ?? $clean;
		$clean = preg_replace('/\bAKIA[0-9A-Z]{16}\b/', '[redacted-aws-key]', $clean) ?? $clean;
		$clean = preg_replace('/\bSG\.[A-Za-z0-9._-]{10,}\b/', '[redacted-sendgrid-key]', $clean) ?? $clean;
		$clean = preg_replace('/\bre_[A-Za-z0-9_]{10,}\b/', '[redacted-resend-key]', $clean) ?? $clean;
		$clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);

		if ('' === $clean) {
			return $fallback;
		}

		return mb_substr($clean, 0, 220);
	}
}
