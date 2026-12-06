<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\MessageHandler;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Integration\FormIntegrationDispatchContext;
use iikiti\CMS\Forms\Integration\FormIntegrationProviderInterface;
use iikiti\Extension\Comments\Message\DispatchCommentIntegration;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class DispatchCommentIntegrationHandler
{
	/** @var array<string, FormIntegrationProviderInterface> */
	private array $providersByKey;

	/**
	 * @param iterable<FormIntegrationProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.forms.integration_provider')]
		iterable $providers,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
		$map = [];
		foreach ($providers as $provider) {
			$map[$provider->getKey()] = $provider;
		}
		$this->providersByKey = $map;
	}

	public function __invoke(DispatchCommentIntegration $message): void
	{
		$provider = $this->providersByKey[$message->providerKey] ?? null;
		if (null === $provider) {
			$this->markDelivery($message->deliveryId, 'failed', sprintf('Provider "%s" is not installed.', $message->providerKey));

			return;
		}

		try {
			$context = new FormIntegrationDispatchContext(
				siteId: $message->siteId,
				formId: 0,
				formSlug: 'iikiti-comments',
				submissionId: $message->commentId,
				triggerEvent: $message->eventType,
				payload: $message->payload,
				config: $message->config,
				fieldMapping: $message->fieldMapping,
			);
			$result = $provider->dispatch($context);
			$this->markDelivery(
				$message->deliveryId,
				$result->success ? 'sent' : 'failed',
				$result->success ? null : mb_substr($result->error ?? 'Integration dispatch failed.', 0, 500),
			);
		} catch (\Throwable $e) {
			$this->markDelivery($message->deliveryId, 'failed', mb_substr($e->getMessage(), 0, 500));
		}
	}

	private function markDelivery(int $deliveryId, string $status, ?string $error): void
	{
		$table = $this->tableNames->resolve('comment_integration_deliveries');
		$this->connection->executeStatement(
			sprintf('UPDATE %s SET status = :status, attempts = attempts + 1, last_error = :error, completed_at = NOW() WHERE id = :id', $table),
			[
				'status' => $status,
				'error' => $error,
				'id' => $deliveryId,
			],
		);
	}
}
