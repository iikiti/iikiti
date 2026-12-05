<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\CMS\Webhook\OutboundWebhookEvent;
use iikiti\Extension\Forms\Entity\FormDefinition;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Dispatches form webhook events into `iikiti-webhooks` via neutral OutboundWebhookEvent,
 * applying per-form binding overrides (blocked_fields, additional_fields) and passing
 * `excludeSubscriptionIds` on the broadcast event so bound subscriptions never fire twice.
 */
final readonly class FormWebhookDispatcher
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EventDispatcherInterface $eventDispatcher,
		private FormConditionEvaluator $conditionEvaluator,
	) {
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public function dispatch(FormDefinition $form, string $eventType, array $data, ?int $submissionId = null, ?string $idempotencyKey = null): void
	{
		$bindingsTable = $this->tableNames->resolve('form_webhook_bindings');
		$bindings = $this->connection->fetchAllAssociative(
			sprintf("SELECT id, webhook_subscription_id, enabled, trigger_events, overrides, conditions FROM %s WHERE site_id = :siteId AND scope = 'form' AND form_id = :formId", $bindingsTable),
			['siteId' => $form->getSiteId(), 'formId' => (int) $form->getId()],
		);

		$boundSubscriptionIds = [];
		foreach ($bindings as $binding) {
			$subId = (int) $binding['webhook_subscription_id'];
			$boundSubscriptionIds[] = $subId;
			if (!filter_var($binding['enabled'], FILTER_VALIDATE_BOOLEAN)) {
				continue;
			}
			$triggers = $this->decodeJson($binding['trigger_events'] ?? '[]');
			if ([] !== $triggers && !in_array($eventType, $triggers, true)) {
				continue;
			}
			$conditions = $this->decodeJson($binding['conditions'] ?? '{}');
			$evalPayload = is_array($data['payload'] ?? null) ? $data['payload'] : $data;
			if ([] !== $conditions && !$this->conditionEvaluator->matches($conditions, $evalPayload)) {
				continue;
			}

			$overrides = $this->decodeJson($binding['overrides'] ?? '{}');
			$transformed = $this->applyOverrides($data, $overrides);

			$before = new FormSubmissionEvent($form->getSiteId(), (int) $form->getId(), $form->getSlug(), $transformed, ['eventType' => $eventType, 'subscriptionId' => $subId], $submissionId);
			$this->eventDispatcher->dispatch($before, FormSubmissionEvent::WEBHOOK_BEFORE);
			if ($before->isCancelled()) {
				continue;
			}

			$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
				siteId: $form->getSiteId(),
				eventType: $eventType,
				data: $before->payload,
				idempotencyKey: null !== $idempotencyKey ? $idempotencyKey.':sub:'.$subId : null,
				filterAttributes: ['form_slug' => $form->getSlug()],
				targetSubscriptionId: $subId,
			));

			$this->eventDispatcher->dispatch(
				new FormSubmissionEvent($form->getSiteId(), (int) $form->getId(), $form->getSlug(), $before->payload, ['eventType' => $eventType, 'subscriptionId' => $subId], $submissionId),
				FormSubmissionEvent::WEBHOOK_AFTER,
			);
		}

		// Broadcast to unbound site-level webhook subscriptions, excluding any explicitly bound IDs.
		$broadcastBefore = new FormSubmissionEvent($form->getSiteId(), (int) $form->getId(), $form->getSlug(), $data, ['eventType' => $eventType], $submissionId);
		$this->eventDispatcher->dispatch($broadcastBefore, FormSubmissionEvent::WEBHOOK_BEFORE);
		if (!$broadcastBefore->isCancelled()) {
			$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
				siteId: $form->getSiteId(),
				eventType: $eventType,
				data: $broadcastBefore->payload,
				idempotencyKey: $idempotencyKey,
				filterAttributes: ['form_slug' => $form->getSlug()],
				targetSubscriptionId: null,
				excludeSubscriptionIds: array_values(array_unique($boundSubscriptionIds)),
			));
		}
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $overrides
	 *
	 * @return array<string,mixed>
	 */
	private function applyOverrides(array $data, array $overrides): array
	{
		$payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
		foreach ((array) ($overrides['blocked_fields'] ?? []) as $blocked) {
			if (is_string($blocked)) {
				unset($payload[$blocked]);
			}
		}
		foreach ((array) ($overrides['additional_fields'] ?? []) as $k => $v) {
			if (is_string($k) && '' !== trim($k)) {
				$payload[$k] = $v;
			}
		}
		$data['payload'] = $payload;

		return $data;
	}

	/** @return array<mixed> */
	private function decodeJson(mixed $raw): array
	{
		if (is_array($raw)) {
			return $raw;
		}
		if (!is_string($raw) || '' === $raw) {
			return [];
		}
		try {
			$decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}
}
