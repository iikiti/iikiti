<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

final readonly class EmailAttachment
{
	public const int MAX_BYTES = 10 * 1024 * 1024;

	public function __construct(
		public string $filename,
		public string $contentType,
		public string $body,
	) {
		if ('' === trim($filename) || 1 === preg_match('/[\r\n\0]/', $filename)) {
			throw new \InvalidArgumentException('Attachment filename must be non-empty and must not contain control characters.');
		}
		if ('' === trim($contentType) || 1 === preg_match('/[\r\n\0]/', $contentType)) {
			throw new \InvalidArgumentException('Attachment contentType must be non-empty and must not contain control characters.');
		}
		if (strlen($body) > self::MAX_BYTES) {
			throw new \InvalidArgumentException(sprintf('Attachment "%s" exceeds the maximum size of %d bytes.', $filename, self::MAX_BYTES));
		}
	}
}
