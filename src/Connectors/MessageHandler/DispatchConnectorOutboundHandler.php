<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Connectors\AccountingSyncConnectorInterface;
use iikiti\CMS\Connectors\ChatAlertConnectorInterface;
use iikiti\CMS\Connectors\ChatAlertPayload;
use iikiti\CMS\Connectors\ConnectorAuditActionProvider;
use iikiti\CMS\Connectors\ConnectorDeliveryResult;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Connectors\ConnectorRegistry;
use iikiti\CMS\Connectors\CrmSyncConnectorInterface;
use iikiti\CMS\Connectors\Message\DispatchConnectorOutboundMessage;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\ConnectorSyncEvent;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\CMS\Repository\ConnectorSyncEventRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class DispatchConnectorOutboundHandler
{
	public function __construct(
		private ConnectorRegistry $connectors,
		private ConnectorBindingRepository $bindings,
		private ConnectedAccountRepository $accounts,
		private SiteRepository $sites,
		private PluginActivationChecker $activationChecker,
		private ConnectorSyncEventRepository $syncEvents,
		private EntityManagerInterface $entityManager,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function __invoke(DispatchConnectorOutboundMessage $message): void
	{
		if (!$this->connectors->has($message->connectorKey)) {
			return;
		}
		$binding = $this->bindings->find($message->bindingId);
		if (
			!$binding instanceof ConnectorBinding ||
			!$binding->isEnabled() ||
			$binding->getSiteId() !== $message->siteId ||
			ConnectorBinding::DIRECTION_INBOUND === $binding->getDirection()
		) {
			return;
		}
		$site = $this->sites->find($message->siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite($binding->getPluginSlug(), $site)) {
			return;
		}
		$account = $this->accounts->find($binding->getConnectedAccountId());
		if (!$account instanceof ConnectedAccount) {
			return;
		}

		$this->syncEvents->insertIfAbsent(
			$message->siteId,
			$binding->getPluginSlug(),
			$message->connectorKey,
			ConnectorSyncEvent::DIRECTION_OUTBOUND,
			$message->eventKey,
			$message->idempotencyKey,
		);
		$eventLog = $this->syncEvents->findByIdempotency(
			$message->siteId,
			$message->connectorKey,
			ConnectorSyncEvent::DIRECTION_OUTBOUND,
			$message->idempotencyKey,
		);
		if ($eventLog instanceof ConnectorSyncEvent && ConnectorSyncEvent::STATUS_SUCCEEDED === $eventLog->getStatus()) {
			return;
		}

		$connector = $this->connectors->get($message->connectorKey);
		$result = match (true) {
			$connector instanceof ChatAlertConnectorInterface => $connector->sendAlert($binding, $account, ChatAlertPayload::fromArray($message->payload)),
			$connector instanceof CrmSyncConnectorInterface => $connector->pushRecord($binding, $account, $message->eventKey, $message->payload),
			$connector instanceof AccountingSyncConnectorInterface => $connector->pushOrderEvent($binding, $account, $message->eventKey, $message->payload),
			default => new ConnectorDeliveryResult(success: false, error: 'Connector does not support outbound delivery.'),
		};

		$sanitizedError = null !== $result->error ? ConnectorErrorSanitizer::sanitize($result->error) : null;
		$status = $result->success ? ConnectorSyncEvent::STATUS_SUCCEEDED : ConnectorSyncEvent::STATUS_FAILED;
		$eventLog?->markResult($status, $result->httpStatus, $sanitizedError);
		$binding->recordSyncResult($status, $sanitizedError);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Connector "%s" outbound %s %s', $message->connectorKey, $message->eventKey, $status),
			action: $result->success ? ConnectorAuditActionProvider::SYNC_COMPLETED : ConnectorAuditActionProvider::SYNC_FAILED,
			objectType: 'connector_binding',
			objectId: (int) $binding->getId(),
			siteId: $message->siteId,
			actorType: 'system',
			details: [
				'connector' => $message->connectorKey,
				'direction' => 'outbound',
				'event' => $message->eventKey,
				'httpStatus' => $result->httpStatus,
			],
		);

		if (!$result->success && $result->retryable) {
			throw new \RuntimeException($sanitizedError ?? sprintf('Retryable outbound failure for connector "%s".', $message->connectorKey));
		}
	}
}
