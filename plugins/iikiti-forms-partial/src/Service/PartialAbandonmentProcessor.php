<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsPartial\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormIntegrationDispatcher;
use iikiti\Extension\Forms\Service\FormNotificationDispatcher;
use iikiti\Extension\Forms\Service\FormWebhookDispatcher;
use iikiti\Extension\Forms\Webhook\FormWebhookEventProvider;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Sweeps abandoned partial entries whose `abandoned_dispatch_at <= NOW()`,
 * verifies required fields are populated, and optionally dispatches the form's
 * assigned notifications, webhooks, and integrations.
 */
final readonly class PartialAbandonmentProcessor
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private FormDefinitionRepository $forms,
		private FormNotificationDispatcher $notificationDispatcher,
		private FormWebhookDispatcher $webhookDispatcher,
		private FormIntegrationDispatcher $integrationDispatcher,
		private EventDispatcherInterface $eventDispatcher,
	) {
	}

	public function processDue(int $limit = 50): int
	{
		$table = $this->tableNames->resolve('form_partial_submissions');
		$cfgTable = $this->tableNames->resolve('form_partial_configs');

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				"UPDATE %s
				 SET status = 'abandoned', dispatched_at = NOW(), updated_at = NOW()
				 WHERE id IN (
					SELECT id FROM %s
					WHERE status = 'in_progress' AND abandoned_dispatch_at IS NOT NULL AND abandoned_dispatch_at <= NOW()
					ORDER BY abandoned_dispatch_at ASC
					LIMIT :lim
					FOR UPDATE SKIP LOCKED
				 )
				 RETURNING id, site_id, form_id, form_slug, partial_uuid, payload",
				$table,
				$table,
			),
			['lim' => max(1, min(500, $limit))],
		);

		$processed = 0;
		foreach ($rows as $row) {
			$form = $this->forms->find((int) $row['form_id']);
			if (!$form instanceof FormDefinition) {
				continue;
			}
			$cfg = $this->connection->fetchAssociative(
				sprintf('SELECT required_fields_for_dispatch, dispatch_notifications, dispatch_webhooks, dispatch_integrations FROM %s WHERE form_id = :formId LIMIT 1', $cfgTable),
				['formId' => (int) $form->getId()],
			);
			if (false === $cfg) {
				continue;
			}

			$payload = is_string($row['payload'] ?? null) ? json_decode($row['payload'], true) : ($row['payload'] ?? []);
			$payload = is_array($payload) ? $payload : [];
			$requiredFields = is_string($cfg['required_fields_for_dispatch'] ?? null) ? json_decode($cfg['required_fields_for_dispatch'], true) : [];
			$requiredFields = is_array($requiredFields) ? $requiredFields : [];

			$allRequiredPresent = true;
			foreach ($requiredFields as $reqField) {
				if (is_string($reqField) && (!isset($payload[$reqField]) || '' === trim((string) (is_scalar($payload[$reqField]) ? $payload[$reqField] : '')))) {
					$allRequiredPresent = false;
					break;
				}
			}
			if (!$allRequiredPresent) {
				continue;
			}

			$before = new FormSubmissionEvent($form->getSiteId(), (int) $form->getId(), $form->getSlug(), $payload, ['partialUuid' => $row['partial_uuid']]);
			$this->eventDispatcher->dispatch($before, FormSubmissionEvent::PARTIAL_ABANDONMENT_BEFORE);
			if ($before->isCancelled()) {
				continue;
			}

			if (filter_var($cfg['dispatch_notifications'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
				$this->notificationDispatcher->dispatchForForm($form, $before->payload, null, 'partial_abandoned');
			}
			if (filter_var($cfg['dispatch_webhooks'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
				$this->webhookDispatcher->dispatch($form, FormWebhookEventProvider::PARTIAL_ABANDONED, [
					'partial_uuid' => $row['partial_uuid'],
					'form_id' => $form->getId(),
					'form_slug' => $form->getSlug(),
					'payload' => $before->payload,
				], null);
			}
			if (filter_var($cfg['dispatch_integrations'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
				$this->integrationDispatcher->dispatchForForm($form, $before->payload, null, 'partial_abandoned');
			}

			$this->eventDispatcher->dispatch(
				new FormSubmissionEvent($form->getSiteId(), (int) $form->getId(), $form->getSlug(), $before->payload, ['partialUuid' => $row['partial_uuid']]),
				FormSubmissionEvent::PARTIAL_ABANDONMENT_AFTER,
			);
			++$processed;
		}

		return $processed;
	}
}
