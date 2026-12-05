<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\Webhooks\Entity\WebhookSubscription;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;

/**
 * Business service for creating, updating, deleting, rotating secrets, and
 * testing site-scoped webhook subscriptions.
 */
final readonly class WebhookSubscriptionManager
{
	public const MAX_SUBSCRIPTIONS_PER_SITE = 50;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private WebhookSubscriptionRepository $subscriptions,
		private WebhookUrlValidator $urlValidator,
		private WebhookEventCatalog $catalog,
		private WebhookSecretStore $secretStore,
		private WebhookDispatcher $dispatcher,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @param array<string,mixed> $input
	 *
	 * @return array{subscription: WebhookSubscription, signingSecret: string}
	 */
	public function create(Site $site, array $input, ?int $actorId = null): array
	{
		$siteId = (int) $site->getId();
		if (count($this->subscriptions->findBySite($siteId)) >= self::MAX_SUBSCRIPTIONS_PER_SITE) {
			throw new \InvalidArgumentException(sprintf('Maximum of %d webhook subscriptions per site reached.', self::MAX_SUBSCRIPTIONS_PER_SITE));
		}

		$name = $this->requireName($input['name'] ?? null);
		$targetUrl = $this->urlValidator->validateUrl(is_string($input['targetUrl'] ?? null) ? $input['targetUrl'] : '');
		$eventTypes = $this->catalog->validatePatterns(is_array($input['eventTypes'] ?? null) ? $input['eventTypes'] : []);
		$customHeaders = $this->urlValidator->validateCustomHeaders(is_array($input['customHeaders'] ?? null) ? $input['customHeaders'] : []);

		$subscription = new WebhookSubscription($siteId, $name, $targetUrl, $eventTypes, $customHeaders, $actorId);
		if (isset($input['description']) && is_string($input['description'])) {
			$desc = trim($input['description']);
			$subscription->setDescription('' !== $desc ? mb_substr($desc, 0, 500) : null);
		}
		if (isset($input['enabled']) && is_bool($input['enabled'])) {
			$subscription->setEnabled($input['enabled']);
		}
		if (isset($input['maxRetries']) && is_numeric($input['maxRetries'])) {
			$subscription->setMaxRetries((int) $input['maxRetries']);
		}
		if (isset($input['timeoutSeconds']) && is_numeric($input['timeoutSeconds'])) {
			$subscription->setTimeoutSeconds((int) $input['timeoutSeconds']);
		}

		$connection = $this->entityManager->getConnection();
		$connection->beginTransaction();
		try {
			$this->entityManager->persist($subscription);
			$this->entityManager->flush();
			$signingSecret = $this->secretStore->initialize($site, $subscription);
			$connection->commit();
		} catch (\Throwable $exception) {
			if ($connection->isTransactionActive()) {
				$connection->rollBack();
			}
			throw $exception;
		}

		$this->auditRecorder?->record(
			summary: sprintf('Created webhook subscription "%s"', $subscription->getName()),
			action: 'webhook_sub_created',
			objectType: 'webhook_subscription',
			objectId: $subscription->getId(),
			details: ['siteId' => $siteId, 'eventTypes' => $subscription->getEventTypes()],
		);

		return [
			'subscription' => $subscription,
			'signingSecret' => $signingSecret,
		];
	}

	/**
	 * @param array<string,mixed> $input
	 */
	public function update(Site $site, int $subscriptionId, array $input): WebhookSubscription
	{
		$siteId = (int) $site->getId();
		$subscription = $this->subscriptions->findOneBySiteAndId($siteId, $subscriptionId);
		if (!$subscription instanceof WebhookSubscription) {
			throw new \InvalidArgumentException(sprintf('Webhook subscription #%d not found.', $subscriptionId));
		}

		if (array_key_exists('name', $input)) {
			$subscription->setName($this->requireName($input['name']));
		}
		if (array_key_exists('description', $input)) {
			$desc = is_string($input['description']) ? trim($input['description']) : '';
			$subscription->setDescription('' !== $desc ? mb_substr($desc, 0, 500) : null);
		}
		if (array_key_exists('targetUrl', $input)) {
			$subscription->setTargetUrl($this->urlValidator->validateUrl(is_string($input['targetUrl']) ? $input['targetUrl'] : ''));
		}
		if (array_key_exists('eventTypes', $input)) {
			$subscription->setEventTypes($this->catalog->validatePatterns(is_array($input['eventTypes']) ? $input['eventTypes'] : []));
		}
		if (array_key_exists('customHeaders', $input)) {
			$subscription->setCustomHeaders($this->urlValidator->validateCustomHeaders(is_array($input['customHeaders']) ? $input['customHeaders'] : []));
		}
		if (array_key_exists('maxRetries', $input) && is_numeric($input['maxRetries'])) {
			$subscription->setMaxRetries((int) $input['maxRetries']);
		}
		if (array_key_exists('timeoutSeconds', $input) && is_numeric($input['timeoutSeconds'])) {
			$subscription->setTimeoutSeconds((int) $input['timeoutSeconds']);
		}
		if (array_key_exists('enabled', $input) && is_bool($input['enabled'])) {
			$wasDisabledOrOpen = !$subscription->isEnabled() || $subscription->isCircuitOpen();
			$subscription->setEnabled($input['enabled']);
			if ($input['enabled'] && $wasDisabledOrOpen) {
				$subscription->resetCircuitBreaker();
			}
		}

		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated webhook subscription "%s"', $subscription->getName()),
			action: 'webhook_sub_updated',
			objectType: 'webhook_subscription',
			objectId: $subscription->getId(),
			details: ['siteId' => $siteId, 'enabled' => $subscription->isEnabled()],
		);

		return $subscription;
	}

	public function delete(Site $site, int $subscriptionId): void
	{
		$siteId = (int) $site->getId();
		$subscription = $this->subscriptions->findOneBySiteAndId($siteId, $subscriptionId);
		if (!$subscription instanceof WebhookSubscription) {
			throw new \InvalidArgumentException(sprintf('Webhook subscription #%d not found.', $subscriptionId));
		}

		$name = $subscription->getName();
		$this->entityManager->remove($subscription);
		$this->entityManager->flush();
		$this->secretStore->purge($site, $subscriptionId);

		$this->auditRecorder?->record(
			summary: sprintf('Deleted webhook subscription "%s"', $name),
			action: 'webhook_sub_deleted',
			objectType: 'webhook_subscription',
			objectId: $subscriptionId,
			details: ['siteId' => $siteId],
		);
	}

	public function revealSecret(Site $site, int $subscriptionId): string
	{
		$siteId = (int) $site->getId();
		$subscription = $this->subscriptions->findOneBySiteAndId($siteId, $subscriptionId);
		if (!$subscription instanceof WebhookSubscription) {
			throw new \InvalidArgumentException(sprintf('Webhook subscription #%d not found.', $subscriptionId));
		}

		$secret = $this->secretStore->reveal($site, $subscriptionId);
		if (null === $secret) {
			throw new \RuntimeException('Signing secret not found for this subscription.');
		}

		$this->auditRecorder?->record(
			summary: sprintf('Revealed signing secret for webhook subscription "%s"', $subscription->getName()),
			action: 'webhook_secret_revealed',
			objectType: 'webhook_subscription',
			objectId: $subscriptionId,
			details: ['siteId' => $siteId],
		);

		return $secret;
	}

	/**
	 * @return array{signingSecret: string, secretPrefix: string, previousSecretExpiresAt: \DateTimeImmutable}
	 */
	public function rotateSecret(Site $site, int $subscriptionId, int $graceWindowHours = WebhookSecretStore::DEFAULT_GRACE_HOURS): array
	{
		$siteId = (int) $site->getId();
		$subscription = $this->subscriptions->findOneBySiteAndId($siteId, $subscriptionId);
		if (!$subscription instanceof WebhookSubscription) {
			throw new \InvalidArgumentException(sprintf('Webhook subscription #%d not found.', $subscriptionId));
		}

		$result = $this->secretStore->rotate($site, $subscription, $graceWindowHours);

		$this->auditRecorder?->record(
			summary: sprintf('Rotated signing secret for webhook subscription "%s"', $subscription->getName()),
			action: 'webhook_secret_rotated',
			objectType: 'webhook_subscription',
			objectId: $subscriptionId,
			details: ['siteId' => $siteId, 'graceWindowHours' => $graceWindowHours],
		);

		return [
			'signingSecret' => $result['secret'],
			'secretPrefix' => $subscription->getSecretPrefix(),
			'previousSecretExpiresAt' => $result['previousSecretExpiresAt'],
		];
	}

	public function sendTest(Site $site, int $subscriptionId): int
	{
		$siteId = (int) $site->getId();
		$subscription = $this->subscriptions->findOneBySiteAndId($siteId, $subscriptionId);
		if (!$subscription instanceof WebhookSubscription) {
			throw new \InvalidArgumentException(sprintf('Webhook subscription #%d not found.', $subscriptionId));
		}

		$deliveryId = $this->dispatcher->enqueueDelivery(
			siteId: $siteId,
			subscriptionId: $subscriptionId,
			eventType: 'webhook.test',
			data: [
				'message' => 'Test webhook delivery from iikiti CMS.',
				'subscription_id' => $subscriptionId,
				'subscription_name' => $subscription->getName(),
			],
			maxAttempts: 1,
			idempotencyKey: null,
			isTest: true,
		);
		if (null === $deliveryId) {
			throw new \RuntimeException('Failed to enqueue test webhook delivery.');
		}

		$this->auditRecorder?->record(
			summary: sprintf('Sent test webhook to subscription "%s"', $subscription->getName()),
			action: 'webhook_test_sent',
			objectType: 'webhook_subscription',
			objectId: $subscriptionId,
			details: ['siteId' => $siteId, 'deliveryId' => $deliveryId],
		);

		return $deliveryId;
	}

	private function requireName(mixed $raw): string
	{
		if (!is_string($raw) || '' === trim($raw)) {
			throw new \InvalidArgumentException('Subscription name is required.');
		}
		$trimmed = trim($raw);
		if (mb_strlen($trimmed) > 120) {
			throw new \InvalidArgumentException('Subscription name must be at most 120 characters.');
		}

		return $trimmed;
	}
}
