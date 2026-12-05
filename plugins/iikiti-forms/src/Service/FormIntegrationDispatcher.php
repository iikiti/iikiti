<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Message\DispatchFormIntegration;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Resolves enabled local + assigned global integration rules (Zapier, Constant Contact, etc.)
 * with per-form overrides and enqueues async DispatchFormIntegration messages.
 */
final readonly class FormIntegrationDispatcher
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private MessageBusInterface $messageBus,
		private EventDispatcherInterface $eventDispatcher,
		private FormConditionEvaluator $conditionEvaluator,
	) {
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	public function dispatchForForm(
		FormDefinition $form,
		array $payload,
		?int $submissionId,
		string $triggerEvent = 'submitted',
	): int {
		$rulesTable = $this->tableNames->resolve('form_integration_rules');
		$assignTable = $this->tableNames->resolve('form_integration_assignments');
		$deliveriesTable = $this->tableNames->resolve('form_integration_deliveries');

		$local = $this->connection->fetchAllAssociative(
			sprintf("SELECT *, '{}'::jsonb AS assign_overrides FROM %s WHERE site_id = :siteId AND scope = 'local' AND owner_form_id = :formId AND enabled = TRUE", $rulesTable),
			['siteId' => $form->getSiteId(), 'formId' => (int) $form->getId()],
		);
		$global = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT r.*, a.overrides AS assign_overrides
				 FROM %s r
				 INNER JOIN %s a ON a.rule_id = r.id
				 WHERE r.site_id = :siteId AND r.scope = 'global' AND r.enabled = TRUE
				   AND a.form_id = :formId AND a.enabled = TRUE",
				$rulesTable,
				$assignTable,
			),
			['siteId' => $form->getSiteId(), 'formId' => (int) $form->getId()],
		);

		$enqueued = 0;
		foreach ([...$local, ...$global] as $rule) {
			$overrides = $this->decodeJson($rule['assign_overrides'] ?? '{}');
			$triggers = $this->decodeJson($rule['trigger_events'] ?? '["submitted"]');
			if (!in_array($triggerEvent, $triggers, true)) {
				continue;
			}
			$ruleConditions = $this->decodeJson($rule['conditions'] ?? '{}');
			if ([] !== $ruleConditions && !$this->conditionEvaluator->matches($ruleConditions, $payload)) {
				continue;
			}

			$effectivePayload = $payload;
			foreach ((array) ($overrides['blocked_fields'] ?? []) as $k) {
				if (is_string($k)) {
					unset($effectivePayload[$k]);
				}
			}
			foreach ((array) ($overrides['additional_fields'] ?? []) as $k => $v) {
				if (is_string($k)) {
					$effectivePayload[$k] = $v;
				}
			}

			$config = array_merge($this->decodeJson($rule['config'] ?? '{}'), is_array($overrides['config'] ?? null) ? $overrides['config'] : []);
			$fieldMapping = array_merge($this->decodeJson($rule['field_mapping'] ?? '{}'), is_array($overrides['field_mapping'] ?? null) ? $overrides['field_mapping'] : []);

			$before = new FormSubmissionEvent($form->getSiteId(), (int) $form->getId(), $form->getSlug(), $effectivePayload, ['provider' => $rule['provider_key'], 'ruleId' => (int) $rule['id']], $submissionId);
			$this->eventDispatcher->dispatch($before, FormSubmissionEvent::INTEGRATION_BEFORE);
			if ($before->isCancelled()) {
				continue;
			}

			$connectedAccountId = is_numeric($rule['connected_account_id'] ?? null) ? (int) $rule['connected_account_id'] : null;
			$snapshot = [
				'formId' => (int) $form->getId(),
				'formSlug' => $form->getSlug(),
				'providerKey' => (string) $rule['provider_key'],
				'triggerEvent' => $triggerEvent,
				'payload' => $before->payload,
				'config' => $config,
				'fieldMapping' => $fieldMapping,
				'connectedAccountId' => $connectedAccountId,
			];
			$inserted = $this->connection->fetchOne(
				sprintf(
					'INSERT INTO %s (site_id, submission_id, rule_id, provider_key, status, attempts, payload_snapshot, created_at)
					 VALUES (:siteId, :subId, :ruleId, :provider, \'queued\', 0, :snapshot, NOW()) RETURNING id',
					$deliveriesTable,
				),
				[
					'siteId' => $form->getSiteId(),
					'subId' => $submissionId,
					'ruleId' => (int) $rule['id'],
					'provider' => (string) $rule['provider_key'],
					'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
				],
			);

			$this->messageBus->dispatch(new DispatchFormIntegration(
				deliveryId: is_numeric($inserted) ? (int) $inserted : 0,
				siteId: $form->getSiteId(),
				formId: (int) $form->getId(),
				formSlug: $form->getSlug(),
				submissionId: $submissionId,
				providerKey: (string) $rule['provider_key'],
				triggerEvent: $triggerEvent,
				payload: $before->payload,
				config: $config,
				fieldMapping: $fieldMapping,
				connectedAccountId: $connectedAccountId,
			));
			++$enqueued;
		}

		return $enqueued;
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
