<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Connectors\AccountingSyncConnectorInterface;
use iikiti\CMS\Connectors\ConnectorAuditActionProvider;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Connectors\ConnectorRegistry;
use iikiti\CMS\Connectors\ConnectorSyncSummary;
use iikiti\CMS\Connectors\CrmSyncConnectorInterface;
use iikiti\CMS\Connectors\Message\ProcessConnectorInboundWebhookMessage;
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
final readonly class ProcessConnectorInboundWebhookHandler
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

	public function __invoke(ProcessConnectorInboundWebhookMessage $message): void
	{
		if (!$this->connectors->has($message->connectorKey)) {
			return;
		}
		$binding = $this->bindings->find($message->bindingId);
		if (
			!$binding instanceof ConnectorBinding ||
			!$binding->isEnabled() ||
			$binding->getSiteId() !== $message->siteId ||
			ConnectorBinding::DIRECTION_OUTBOUND === $binding->getDirection()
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

		$eventLog = $this->syncEvents->findByIdempotency(
			$message->siteId,
			$message->connectorKey,
			ConnectorSyncEvent::DIRECTION_INBOUND,
			$message->idempotencyKey,
		);
		if ($eventLog instanceof ConnectorSyncEvent && ConnectorSyncEvent::STATUS_SUCCEEDED === $eventLog->getStatus()) {
			return;
		}

		$connector = $this->connectors->get($message->connectorKey);
		$summary = match (true) {
			$connector instanceof CrmSyncConnectorInterface => $connector->processInboundWebhook($binding, $account, $message->payload),
			$connector instanceof AccountingSyncConnectorInterface => $connector->processInboundWebhook($binding, $account, $message->payload),
			default => new ConnectorSyncSummary(errors: 1, lastError: 'Connector does not support inbound webhooks.'),
		};

		$succeeded = 0 === $summary->errors;
		$sanitizedError = null !== $summary->lastError ? ConnectorErrorSanitizer::sanitize($summary->lastError) : null;
		$status = $succeeded ? ConnectorSyncEvent::STATUS_SUCCEEDED : ConnectorSyncEvent::STATUS_FAILED;
		$eventLog?->markResult($status, $succeeded ? 200 : 500, $sanitizedError);
		$binding->recordSyncResult($status, $sanitizedError);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Connector "%s" inbound webhook %s (%d processed, %d updated)', $message->connectorKey, $status, $summary->processed, $summary->updated),
			action: $succeeded ? ConnectorAuditActionProvider::SYNC_COMPLETED : ConnectorAuditActionProvider::SYNC_FAILED,
			objectType: 'connector_binding',
			objectId: (int) $binding->getId(),
			siteId: $message->siteId,
			actorType: 'system',
			details: [
				'connector' => $message->connectorKey,
				'direction' => 'inbound',
				'processed' => $summary->processed,
				'updated' => $summary->updated,
				'skipped' => $summary->skipped,
				'errors' => $summary->errors,
			],
		);

		if (!$succeeded) {
			throw new \RuntimeException($sanitizedError ?? sprintf('Inbound webhook processing failed for connector "%s".', $message->connectorKey));
		}
	}
}
