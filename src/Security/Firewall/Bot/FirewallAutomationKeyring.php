<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall\Bot;

use iikiti\CMS\Crypto\ApplicationKeyring;

final readonly class FirewallAutomationKeyring extends ApplicationKeyring
{
	public function hasActiveKey(): bool
	{
		try {
			$this->getActiveKeyId();

			return true;
		} catch (\LogicException) {
			return false;
		}
	}
}
