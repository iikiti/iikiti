<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Message;

final readonly class SendLicenseEmailMessage
{
	/**
	 * Carries only non-secret identifiers and template metadata; plaintext license keys
	 * are never serialized into the Messenger queue and are decrypted just-in-time
	 * by SendLicenseEmailHandler when $includeKey is true.
	 *
	 * @param array<string, scalar|null> $context
	 */
	public function __construct(
		public int $siteId,
		public int $licenseId,
		public string $senderKey,
		public string $recipientEmail,
		public array $context = [],
		public bool $includeKey = false,
	) {
	}
}
