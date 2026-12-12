<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

use Symfony\Component\Mime\Address;

final readonly class OutboundEmail
{
	/**
	 * @param list<Address>         $recipients
	 * @param array<string, mixed>  $context
	 * @param list<EmailAttachment> $attachments
	 * @param array<string, string> $headers
	 * @param list<string>|null     $links
	 */
	public function __construct(
		public string $senderKey,
		public int $siteId,
		public array $recipients,
		public array $context = [],
		public ?string $locale = null,
		public ?Address $replyTo = null,
		public ?string $idempotencyKey = null,
		public array $attachments = [],
		public DeliveryMode $deliveryMode = DeliveryMode::Auto,
		public ?string $subjectOverride = null,
		public ?string $htmlOverride = null,
		public ?string $textOverride = null,
		public ?Address $fromOverride = null,
		public array $headers = [],
		public ?array $links = null,
		public bool $trackingConsented = false,
		public string $trackingBaseUrl = '',
	) {
		if ('' === trim($senderKey)) {
			throw new \InvalidArgumentException('OutboundEmail senderKey must be non-empty.');
		}
		if ($siteId < 0) {
			throw new \InvalidArgumentException('OutboundEmail siteId must be >= 0.');
		}
		if ([] === $recipients) {
			throw new \InvalidArgumentException('OutboundEmail must have at least one recipient.');
		}
		foreach ($recipients as $recipient) {
			self::assertSafeAddress($recipient);
		}
		if (null !== $replyTo) {
			self::assertSafeAddress($replyTo);
		}
		if (null !== $fromOverride) {
			self::assertSafeAddress($fromOverride);
		}
	}

	private static function assertSafeAddress(Address $address): void
	{
		if (1 === preg_match('/[\r\n\0]/', $address->getAddress()) || 1 === preg_match('/[\r\n\0]/', $address->getName())) {
			throw new \InvalidArgumentException('Email address and display name must not contain CR, LF, or NUL bytes.');
		}
	}
}
