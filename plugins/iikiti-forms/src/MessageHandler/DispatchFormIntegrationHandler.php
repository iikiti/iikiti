<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\MessageHandler;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\CMS\Forms\Integration\FormIntegrationDispatchContext;
use iikiti\CMS\Forms\Integration\FormIntegrationProviderInterface;
use iikiti\Extension\Forms\Message\DispatchFormIntegration;
use iikiti\Extension\Forms\Service\DeliveryCooldownPolicy;
use iikiti\Extension\Forms\Service\DeliveryFailureAlertDispatcher;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsMessageHandler]
final readonly class DispatchFormIntegrationHandler
{
	/** @var array<string,FormIntegrationProviderInterface> */
	private array $providers;

	/**
	 * @param iterable<FormIntegrationProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.forms.integration_provider')]
		iterable $providers,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EventDispatcherInterface $eventDispatcher,
		private DeliveryCooldownPolicy $cooldownPolicy,
		private DeliveryFailureAlertDispatcher $failureAlerts,
		private MessageBusInterface $messageBus,
	) {
		$map = [];
		foreach ($providers as $p) {
			$map[$p->getKey()] = $p;
		}
		$this->providers = $map;
	}

	public function __invoke(DispatchFormIntegration $message): void
	{
		$provider = $this->providers[$message->providerKey] ?? null;
		if (null === $provider) {
			return;
		}

		$table = $this->tableNames->resolve('form_integration_deliveries');
		$result = $provider->dispatch(new FormIntegrationDispatchContext(
			siteId: $message->siteId,
			formId: $message->formId,
			formSlug: $message->formSlug,
			submissionId: $message->submissionId,
			triggerEvent: $message->triggerEvent,
			payload: $message->payload,
			config: $message->config,
			fieldMapping: $message->fieldMapping,
			connectedAccountId: $message->connectedAccountId,
		));

		$this->eventDispatcher->dispatch(
			new FormSubmissionEvent($message->siteId, $message->formId, $message->formSlug, $message->payload, ['provider' => $message->providerKey, 'success' => $result->success], $message->submissionId),
			FormSubmissionEvent::INTEGRATION_AFTER,
		);

		if ($result->success) {
			if ($message->deliveryId > 0) {
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET status = :status, status_code = :code, attempts = attempts + 1, last_error = NULL, cooldown_until = NULL, delivered_at = NOW() WHERE id = :id', $table),
					['status' => 'sent', 'code' => $result->statusCode, 'id' => $message->deliveryId],
				);
			}

			return;
		}

		$errMsg = mb_substr($result->error ?? 'Form integration delivery failed.', 0, 500);
		if ($message->deliveryId <= 0) {
			return;
		}

		$rawAttempts = $this->connection->fetchOne(
			sprintf('SELECT attempts FROM %s WHERE id = :id', $table),
			['id' => $message->deliveryId],
		);
		$currentAttempts = is_numeric($rawAttempts) ? (int) $rawAttempts : 0;
		$nextAttempt = $currentAttempts + 1;
		$delaySeconds = $result->retryable ? $this->cooldownPolicy->nextDelaySeconds($nextAttempt) : null;

		if (null !== $delaySeconds) {
			$cooldownUntil = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', $delaySeconds));
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET status = :status, status_code = :code, attempts = :attempts, last_error = :err, cooldown_until = :cd WHERE id = :id', $table),
				[
					'status' => 'retrying',
					'code' => $result->statusCode,
					'attempts' => $nextAttempt,
					'err' => $errMsg,
					'cd' => $cooldownUntil->format('Y-m-d H:i:sP'),
					'id' => $message->deliveryId,
				],
			);
			$this->messageBus->dispatch($message, [new DelayStamp($delaySeconds * 1000)]);

			return;
		}

		$this->connection->executeStatement(
			sprintf('UPDATE %s SET status = :status, status_code = :code, attempts = :attempts, last_error = :err, cooldown_until = NULL, permanently_failed_at = NOW() WHERE id = :id', $table),
			[
				'status' => 'permanently_failed',
				'code' => $result->statusCode,
				'attempts' => $nextAttempt,
				'err' => $errMsg,
				'id' => $message->deliveryId,
			],
		);
		$this->failureAlerts->notifyPermanentFailure(
			siteId: $message->siteId,
			channelType: 'integration:'.$message->providerKey,
			deliveryId: $message->deliveryId,
			submissionId: $message->submissionId,
			error: $errMsg,
			details: ['providerKey' => $message->providerKey, 'formSlug' => $message->formSlug],
		);
	}
}
