<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

/**
 * Optional extension for ConnectedAccountProviderInterface implementations that
 * validate manual credentials (such as Incoming Webhook URLs) at save time.
 */
interface ManualCredentialValidatingProviderInterface
{
	/**
	 * Validates a manual credential / API key / Incoming Webhook URL before storage.
	 *
	 * @throws \InvalidArgumentException when the credential is invalid or blocked
	 */
	public function validateManualCredential(string $credential): void;
}
