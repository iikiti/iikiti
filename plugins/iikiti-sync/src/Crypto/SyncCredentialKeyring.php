<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Crypto;

use iikiti\CMS\Crypto\ApplicationKeyring;

/**
 * Dedicated keyring for encrypting `iikiti-sync` remote peer credentials
 * (isolated from `TransferCredentialKeyring` under the one-key-per-purpose rule).
 */
final readonly class SyncCredentialKeyring extends ApplicationKeyring
{
}
