<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

final readonly class EmailSendResult
{
	public const string STATUS_SENT = 'sent';
	public const string STATUS_QUEUED = 'queued';
	public const string STATUS_SUPPRESSED = 'suppressed';
	public const string STATUS_FAILED = 'failed';

	private function __construct(
		public string $status,
		public ?string $messageId = null,
		public ?string $providerMessageId = null,
		public ?string $error = null,
	) {
	}

	public static function sent(?string $messageId = null, ?string $providerMessageId = null): self
	{
		return new self(self::STATUS_SENT, $messageId, $providerMessageId);
	}

	public static function queued(?string $messageId = null): self
	{
		return new self(self::STATUS_QUEUED, $messageId);
	}

	public static function suppressed(?string $messageId = null, ?string $reason = null): self
	{
		return new self(self::STATUS_SUPPRESSED, $messageId, null, $reason);
	}

	public static function failed(string $error, ?string $messageId = null): self
	{
		return new self(self::STATUS_FAILED, $messageId, null, $error);
	}

	public function isOk(): bool
	{
		return self::STATUS_SENT === $this->status || self::STATUS_QUEUED === $this->status;
	}
}
