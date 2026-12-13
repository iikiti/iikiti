<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use Symfony\Component\HttpFoundation\Request;

interface CrmSyncConnectorInterface extends ConnectorInterface
{
	/**
	 * @param array<string,mixed> $record
	 */
	public function pushRecord(
		ConnectorBinding $binding,
		ConnectedAccount $account,
		string $eventKey,
		array $record,
	): ConnectorDeliveryResult;

	public function verifyInboundWebhook(
		Request $request,
		ConnectorBinding $binding,
		#[\SensitiveParameter]
		string $signingSecret,
	): InboundWebhookVerificationResult;

	/**
	 * @param array<string,mixed> $payload
	 */
	public function processInboundWebhook(
		ConnectorBinding $binding,
		ConnectedAccount $account,
		array $payload,
	): ConnectorSyncSummary;

	public function pollInboundChanges(
		ConnectorBinding $binding,
		ConnectedAccount $account,
		?\DateTimeImmutable $since,
	): ConnectorSyncSummary;
}
