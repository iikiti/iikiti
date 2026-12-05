<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Webhooks\Entity\WebhookDelivery;
use iikiti\Extension\Webhooks\Entity\WebhookSubscription;
use iikiti\Extension\Webhooks\EventSubscriber\WebhookDomainEventSubscriber;
use iikiti\Extension\Webhooks\Message\DeliverWebhook;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;
use iikiti\Extension\Webhooks\Service\WebhookHttpDeliverer;
use iikiti\Extension\Webhooks\Service\WebhookSecretStore;
use iikiti\Extension\Webhooks\Service\WebhookSigner;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Processes asynchronous outbound webhook deliveries with atomic lease claims,
 * Standard Webhooks HMAC-SHA256 signing, exponential backoff + jitter, and
 * atomic circuit breaking.
 */
#[AsMessageHandler]
final readonly class DeliverWebhookHandler
{
	public const BASE_BACKOFF_SECONDS = 30;
	public const MAX_BACKOFF_SECONDS = 3600;
	public const CIRCUIT_OPEN_THRESHOLD = 10;
	public const CIRCUIT_OPEN_MINUTES = 15;
	public const AUTO_DISABLE_THRESHOLD = 25;

	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private WebhookSubscriptionRepository $subscriptions,
		private WebhookSecretStore $secretStore,
		private WebhookSigner $signer,
		private WebhookHttpDeliverer $httpDeliverer,
		private MessageBusInterface $messageBus,
		private ?PluginActivationChecker $activationChecker = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	public function __invoke(DeliverWebhook $message): void
	{
		$deliveriesTable = $this->tableNames->resolve('webhook_deliveries');
		$subsTable = $this->tableNames->resolve('webhook_subscriptions');

		// Atomically claim the delivery and return fresh row values (avoiding stale ORM Identity Map).
		$claimed = $this->connection->fetchAssociative(
			sprintf(
				'UPDATE %s AS d
				 SET status = :delivering,
				     claimed_until = date_trunc(\'second\', NOW()) + make_interval(
				         secs => COALESCE((SELECT s.timeout_seconds FROM %s AS s WHERE s.id = d.subscription_id), :defaultTimeout) + 30
				     )
				 WHERE d.id = :id
				   AND (
				       d.status IN (:pending, :retrying)
				       OR (d.status = :delivering AND d.claimed_until <= NOW())
				   )
				 RETURNING d.id, d.site_id, d.subscription_id, d.delivery_uuid, d.event_type, d.payload_json, d.attempt_count, d.max_attempts',
				$deliveriesTable,
				$subsTable,
			),
			[
				'delivering' => WebhookDelivery::STATUS_DELIVERING,
				'pending' => WebhookDelivery::STATUS_PENDING,
				'retrying' => WebhookDelivery::STATUS_RETRYING,
				'defaultTimeout' => WebhookSubscription::DEFAULT_TIMEOUT_SECONDS,
				'id' => $message->deliveryId,
			],
		);
		if (false === $claimed) {
			return;
		}

		$siteId = (int) $claimed['site_id'];
		$subscriptionId = (int) $claimed['subscription_id'];
		$deliveryUuid = (string) $claimed['delivery_uuid'];
		$eventType = (string) $claimed['event_type'];
		$rawBody = (string) $claimed['payload_json'];
		$currentAttemptCount = (int) $claimed['attempt_count'];
		$maxAttempts = (int) $claimed['max_attempts'];

		// Fetch fresh subscription state after claim (refreshing if already managed in Identity Map).
		$subscription = $this->subscriptions->find($subscriptionId);
		if ($subscription instanceof WebhookSubscription) {
			$this->entityManager->refresh($subscription);
		}
		if (!$subscription instanceof WebhookSubscription || !$subscription->isEnabled()) {
			$this->markCancelled($message->deliveryId, 'Subscription is disabled or deleted.');

			return;
		}

		$timeoutSeconds = $subscription->getTimeoutSeconds();
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$circuitOpenUntil = $subscription->getCircuitOpenUntil();
		if (null !== $circuitOpenUntil && $circuitOpenUntil > $now) {
			$delaySeconds = max(1, $circuitOpenUntil->getTimestamp() - $now->getTimestamp());
			$this->scheduleRetry($message->deliveryId, $currentAttemptCount, $circuitOpenUntil, null, 'Circuit breaker open; deferred.', null, $delaySeconds);

			return;
		}

		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site) {
			$this->markCancelled($message->deliveryId, 'Owning site no longer exists.');

			return;
		}
		if (null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(WebhookDomainEventSubscriber::PLUGIN_SLUG, $site)) {
			$this->markCancelled($message->deliveryId, 'Webhooks plugin is inactive for this site.');

			return;
		}

		$secrets = $this->secretStore->getActiveSecretsForSigning($site, $subscription, $now);
		if ([] === $secrets) {
			$this->markDeadLetter($message->deliveryId, $subscriptionId, $currentAttemptCount + 1, null, 'Signing secret unavailable.', 0, $now);

			return;
		}

		$attemptNumber = $currentAttemptCount + 1;
		$timestamp = $now->getTimestamp();

		try {
			$signedHeaders = $this->signer->buildHeaders(
				deliveryUuid: $deliveryUuid,
				timestamp: $timestamp,
				rawBody: $rawBody,
				eventType: $eventType,
				secrets: $secrets,
			);
		} finally {
			foreach (array_keys($secrets) as $i) {
				sodium_memzero($secrets[$i]);
			}
		}

		// Merge validated custom headers without allowing overrides of protocol headers.
		$headers = array_merge($subscription->getCustomHeaders(), $signedHeaders);
		$result = $this->httpDeliverer->send($subscription->getTargetUrl(), $headers, $rawBody, $timeoutSeconds);

		$this->recordAttempt(
			deliveryId: $message->deliveryId,
			attemptNumber: $attemptNumber,
			requestUrl: $subscription->getTargetUrl(),
			httpStatus: $result->httpStatus,
			durationMs: $result->durationMs,
			responseHeadersExcerpt: $result->responseHeadersExcerpt,
			responseBodyExcerpt: $result->responseBodyExcerpt,
			errorMessage: $result->errorMessage,
		);

		if ($result->isSuccess()) {
			$this->markSucceeded($message->deliveryId, $subscriptionId, $attemptNumber, $result->httpStatus ?? 200, $result->durationMs, $now);

			return;
		}

		if ($result->isRetryable() && $attemptNumber < $maxAttempts) {
			$delaySeconds = $this->computeBackoffSeconds($attemptNumber, $result->retryAfterSeconds);
			$nextAttemptAt = $now->modify(sprintf('+%d seconds', $delaySeconds));
			$this->scheduleRetry(
				deliveryId: $message->deliveryId,
				attemptCount: $attemptNumber,
				nextAttemptAt: $nextAttemptAt,
				httpStatus: $result->httpStatus,
				errorMessage: $result->errorMessage,
				durationMs: $result->durationMs,
				delaySeconds: $delaySeconds,
			);

			return;
		}

		$this->markDeadLetter(
			deliveryId: $message->deliveryId,
			subscriptionId: $subscriptionId,
			attemptCount: $attemptNumber,
			httpStatus: $result->httpStatus,
			errorMessage: $result->errorMessage,
			durationMs: $result->durationMs,
			now: $now,
		);
	}

	public function computeBackoffSeconds(int $attemptNumber, ?int $retryAfterSeconds = null): int
	{
		$exp = self::BASE_BACKOFF_SECONDS * (2 ** max(0, $attemptNumber - 1));
		$capped = min(self::MAX_BACKOFF_SECONDS, $exp);
		$jitterRange = (int) round($capped * 0.15);
		$jitter = random_int(-$jitterRange, $jitterRange);
		$delay = max(1, min(self::MAX_BACKOFF_SECONDS, $capped + $jitter));

		if (null !== $retryAfterSeconds && $retryAfterSeconds > 0) {
			$delay = min(self::MAX_BACKOFF_SECONDS, max($delay, $retryAfterSeconds));
		}

		return $delay;
	}

	/**
	 * @param array<string,string>|null $responseHeadersExcerpt
	 */
	private function recordAttempt(
		int $deliveryId,
		int $attemptNumber,
		string $requestUrl,
		?int $httpStatus,
		int $durationMs,
		?array $responseHeadersExcerpt,
		?string $responseBodyExcerpt,
		?string $errorMessage,
	): void {
		$attemptsTable = $this->tableNames->resolve('webhook_delivery_attempts');
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (
					delivery_id, attempt_number, request_url, http_status, duration_ms,
					response_headers_excerpt, response_body_excerpt, error_message, attempted_at
				) VALUES (
					:deliveryId, :attemptNumber, :requestUrl, :httpStatus, :durationMs,
					:headers, :body, :error, date_trunc(\'second\', NOW())
				)',
				$attemptsTable,
			),
			[
				'deliveryId' => $deliveryId,
				'attemptNumber' => $attemptNumber,
				'requestUrl' => mb_substr($requestUrl, 0, 2048),
				'httpStatus' => $httpStatus,
				'durationMs' => max(0, $durationMs),
				'headers' => null !== $responseHeadersExcerpt ? json_encode($responseHeadersExcerpt, JSON_THROW_ON_ERROR) : null,
				'body' => $responseBodyExcerpt,
				'error' => null !== $errorMessage ? mb_substr($errorMessage, 0, 500) : null,
			],
		);
	}

	private function markSucceeded(
		int $deliveryId,
		int $subscriptionId,
		int $attemptCount,
		int $httpStatus,
		int $durationMs,
		\DateTimeImmutable $now,
	): void {
		$deliveriesTable = $this->tableNames->resolve('webhook_deliveries');
		$subsTable = $this->tableNames->resolve('webhook_subscriptions');

		$this->connection->executeStatement(
			sprintf(
				'UPDATE %s
				 SET status = :status,
				     claimed_until = NULL,
				     attempt_count = :attempts,
				     next_attempt_at = NULL,
				     last_http_status = :httpStatus,
				     last_error = NULL,
				     last_duration_ms = :durationMs,
				     completed_at = :completedAt
				 WHERE id = :id',
				$deliveriesTable,
			),
			[
				'status' => WebhookDelivery::STATUS_SUCCEEDED,
				'attempts' => $attemptCount,
				'httpStatus' => $httpStatus,
				'durationMs' => $durationMs,
				'completedAt' => $now->format('Y-m-d H:i:sP'),
				'id' => $deliveryId,
			],
		);

		if ($subscriptionId > 0) {
			$this->connection->executeStatement(
				sprintf(
					'UPDATE %s
					 SET consecutive_failures = 0,
					     circuit_open_until = NULL,
					     last_delivery_at = :now,
					     last_status_code = :httpStatus,
					     updated_at = :now
					 WHERE id = :id',
					$subsTable,
				),
				[
					'now' => $now->format('Y-m-d H:i:sP'),
					'httpStatus' => $httpStatus,
					'id' => $subscriptionId,
				],
			);
		}
	}

	private function scheduleRetry(
		int $deliveryId,
		int $attemptCount,
		\DateTimeImmutable $nextAttemptAt,
		?int $httpStatus,
		?string $errorMessage,
		?int $durationMs,
		int $delaySeconds,
	): void {
		$deliveriesTable = $this->tableNames->resolve('webhook_deliveries');
		$this->connection->executeStatement(
			sprintf(
				'UPDATE %s
				 SET status = :status,
				     claimed_until = NULL,
				     attempt_count = :attempts,
				     next_attempt_at = :nextAttemptAt,
				     last_http_status = :httpStatus,
				     last_error = :error,
				     last_duration_ms = :durationMs
				 WHERE id = :id',
				$deliveriesTable,
			),
			[
				'status' => WebhookDelivery::STATUS_RETRYING,
				'attempts' => $attemptCount,
				'nextAttemptAt' => $nextAttemptAt->format('Y-m-d H:i:sP'),
				'httpStatus' => $httpStatus,
				'error' => null !== $errorMessage ? mb_substr($errorMessage, 0, 500) : null,
				'durationMs' => $durationMs,
				'id' => $deliveryId,
			],
		);

		$this->messageBus->dispatch(
			new DeliverWebhook($deliveryId),
			[new DelayStamp($delaySeconds * 1000)],
		);
	}

	private function markDeadLetter(
		int $deliveryId,
		int $subscriptionId,
		int $attemptCount,
		?int $httpStatus,
		?string $errorMessage,
		int $durationMs,
		\DateTimeImmutable $now,
	): void {
		$deliveriesTable = $this->tableNames->resolve('webhook_deliveries');
		$subsTable = $this->tableNames->resolve('webhook_subscriptions');

		$this->connection->executeStatement(
			sprintf(
				'UPDATE %s
				 SET status = :status,
				     claimed_until = NULL,
				     attempt_count = :attempts,
				     next_attempt_at = NULL,
				     last_http_status = :httpStatus,
				     last_error = :error,
				     last_duration_ms = :durationMs,
				     completed_at = :completedAt
				 WHERE id = :id',
				$deliveriesTable,
			),
			[
				'status' => WebhookDelivery::STATUS_DEAD_LETTER,
				'attempts' => $attemptCount,
				'httpStatus' => $httpStatus,
				'error' => null !== $errorMessage ? mb_substr($errorMessage, 0, 500) : null,
				'durationMs' => $durationMs,
				'completedAt' => $now->format('Y-m-d H:i:sP'),
				'id' => $deliveryId,
			],
		);

		if ($subscriptionId <= 0) {
			return;
		}

		$failures = $this->connection->fetchOne(
			sprintf(
				'UPDATE %s
				 SET consecutive_failures = consecutive_failures + 1,
				     last_delivery_at = :now,
				     last_status_code = :httpStatus,
				     updated_at = :now
				 WHERE id = :id
				 RETURNING consecutive_failures',
				$subsTable,
			),
			[
				'now' => $now->format('Y-m-d H:i:sP'),
				'httpStatus' => $httpStatus,
				'id' => $subscriptionId,
			],
		);

		$failureCount = is_numeric($failures) ? (int) $failures : 0;
		if ($failureCount >= self::AUTO_DISABLE_THRESHOLD) {
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET enabled = FALSE, circuit_open_until = NULL, updated_at = :now WHERE id = :id', $subsTable),
				['now' => $now->format('Y-m-d H:i:sP'), 'id' => $subscriptionId],
			);
			$this->logger?->warning('Webhook subscription auto-disabled after consecutive failures.', [
				'subscriptionId' => $subscriptionId,
				'consecutiveFailures' => $failureCount,
			]);
		} elseif ($failureCount >= self::CIRCUIT_OPEN_THRESHOLD) {
			$openUntil = $now->modify(sprintf('+%d minutes', self::CIRCUIT_OPEN_MINUTES));
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET circuit_open_until = :openUntil, updated_at = :now WHERE id = :id', $subsTable),
				[
					'openUntil' => $openUntil->format('Y-m-d H:i:sP'),
					'now' => $now->format('Y-m-d H:i:sP'),
					'id' => $subscriptionId,
				],
			);
			$this->logger?->warning('Webhook subscription circuit breaker opened.', [
				'subscriptionId' => $subscriptionId,
				'consecutiveFailures' => $failureCount,
				'openUntil' => $openUntil->format(\DateTimeInterface::ATOM),
			]);
		}
	}

	private function markCancelled(int $deliveryId, string $reason): void
	{
		$deliveriesTable = $this->tableNames->resolve('webhook_deliveries');
		$this->connection->executeStatement(
			sprintf(
				'UPDATE %s
				 SET status = :status,
				     claimed_until = NULL,
				     next_attempt_at = NULL,
				     last_error = :reason,
				     completed_at = date_trunc(\'second\', NOW())
				 WHERE id = :id',
				$deliveriesTable,
			),
			[
				'status' => WebhookDelivery::STATUS_CANCELLED,
				'reason' => mb_substr($reason, 0, 500),
				'id' => $deliveryId,
			],
		);
	}
}
