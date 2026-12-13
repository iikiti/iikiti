<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\ConnectedAccount;

interface ChatAlertConnectorInterface extends ConnectorInterface
{
	public function sendAlert(
		ConnectorBinding $binding,
		ConnectedAccount $account,
		ChatAlertPayload $payload,
	): ConnectorDeliveryResult;
}
