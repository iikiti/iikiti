<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Message\SendFormNotification;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Resolves all enabled local + assigned global notification rules for a form,
 * merges per-form overrides (blocked_fields, additional_fields, subject, recipients,
 * template_key, format), renders safe HTML/Plain Text bodies, and enqueues async deliveries.
 */
final readonly class FormNotificationDispatcher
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
	 * @param list<int>           $documentIds
	 */
	public function dispatchForForm(
		FormDefinition $form,
		array $payload,
		?int $submissionId,
		string $triggerEvent = 'submitted',
		bool $persistDeliveryLog = true,
		array $documentIds = [],
	): int {
		$rulesTable = $this->tableNames->resolve('form_notification_rules');
		$assignTable = $this->tableNames->resolve('form_notification_assignments');
		$deliveriesTable = $this->tableNames->resolve('form_notification_deliveries');

		$localRules = $this->connection->fetchAllAssociative(
			sprintf("SELECT *, '{}'::jsonb AS assign_overrides FROM %s WHERE site_id = :siteId AND scope = 'local' AND owner_form_id = :formId AND enabled = TRUE", $rulesTable),
			['siteId' => $form->getSiteId(), 'formId' => (int) $form->getId()],
		);
		$globalRules = $this->connection->fetchAllAssociative(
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
		foreach ([...$localRules, ...$globalRules] as $rule) {
			$overrides = $this->decodeJson($rule['assign_overrides'] ?? '{}');
			$triggers = is_array($overrides['trigger_events'] ?? null) ?
				$overrides['trigger_events'] :
				$this->decodeJson($rule['trigger_events'] ?? '["submitted"]');
			if (!in_array($triggerEvent, $triggers, true)) {
				continue;
			}

			$blocked = array_unique([
				...$this->decodeJson($rule['blocked_fields'] ?? '[]'),
				...(is_array($overrides['blocked_fields'] ?? null) ? $overrides['blocked_fields'] : []),
			]);
			$additional = array_merge(
				$this->decodeJson($rule['additional_fields'] ?? '{}'),
				is_array($overrides['additional_fields'] ?? null) ? $overrides['additional_fields'] : [],
			);
			$ruleConditions = $this->decodeJson($rule['conditions'] ?? '{}');
			if ([] !== $ruleConditions && !$this->conditionEvaluator->matches($ruleConditions, $payload)) {
				continue;
			}
			$effectivePayload = $this->applyFieldOverrides($payload, $blocked, $additional);

			$kind = (string) ($rule['kind'] ?? 'admin_alert');
			$recipients = [];
			if ('auto_reply' === $kind) {
				$fieldKey = is_string($rule['recipient_field'] ?? null) ? $rule['recipient_field'] : 'email';
				$val = $payload[$fieldKey] ?? null;
				if (is_string($val) && false !== filter_var(trim($val), FILTER_VALIDATE_EMAIL)) {
					$recipients[] = trim($val);
				}
			} else {
				$rawRecipients = is_array($overrides['recipients'] ?? null) ?
					$overrides['recipients'] :
					$this->decodeJson($rule['recipients'] ?? '[]');
				foreach ($rawRecipients as $r) {
					if (is_string($r) && false !== filter_var(trim($r), FILTER_VALIDATE_EMAIL)) {
						$recipients[] = trim($r);
					}
				}
				$recipients = array_slice(array_values(array_unique($recipients)), 0, 10);
			}

			if ([] === $recipients) {
				continue;
			}

			$subjectTemplate = is_string($overrides['subject'] ?? null) ? $overrides['subject'] : (string) ($rule['subject'] ?? 'New submission: {{ form_title }}');
			$format = is_string($overrides['format'] ?? null) ? $overrides['format'] : (string) ($rule['format'] ?? 'both');
			$replyToField = is_string($overrides['reply_to_field'] ?? null) ? $overrides['reply_to_field'] : (is_string($rule['reply_to_field'] ?? null) ? $rule['reply_to_field'] : null);
			$replyTo = null !== $replyToField && is_string($payload[$replyToField] ?? null) ? trim($payload[$replyToField]) : null;

			$subject = $this->interpolateText($subjectTemplate, $form->getTitle(), $effectivePayload);
			$rawHtml = is_string($overrides['html_body'] ?? null) ? $overrides['html_body'] : (is_string($rule['html_body'] ?? null) ? $rule['html_body'] : null);
			$rawText = is_string($overrides['text_body'] ?? null) ? $overrides['text_body'] : (is_string($rule['text_body'] ?? null) ? $rule['text_body'] : null);

			$htmlBody = null !== $rawHtml && '' !== trim($rawHtml) ?
				$this->interpolateHtml($rawHtml, $form->getTitle(), $effectivePayload) :
				$this->buildDefaultHtml($form->getTitle(), $effectivePayload);
			$textBody = null !== $rawText && '' !== trim($rawText) ?
				$this->interpolateText($rawText, $form->getTitle(), $effectivePayload) :
				$this->buildDefaultText($form->getTitle(), $effectivePayload);

			$beforeEvent = new FormSubmissionEvent(
				siteId: $form->getSiteId(),
				formId: (int) $form->getId(),
				formSlug: $form->getSlug(),
				payload: $effectivePayload,
				context: ['ruleId' => (int) $rule['id'], 'recipients' => $recipients, 'subject' => $subject],
				submissionId: $submissionId,
			);
			$this->eventDispatcher->dispatch($beforeEvent, FormSubmissionEvent::NOTIFICATION_BEFORE);
			if ($beforeEvent->isCancelled()) {
				continue;
			}

			foreach ($recipients as $recipient) {
				$deliveryId = 0;
				if ($persistDeliveryLog) {
					$snapshot = [
						'formId' => (int) $form->getId(),
						'formSlug' => $form->getSlug(),
						'formTitle' => $form->getTitle(),
						'recipientEmail' => $recipient,
						'subject' => $subject,
						'format' => $format,
						'htmlBody' => $htmlBody,
						'textBody' => $textBody,
						'replyTo' => $replyTo,
						'payload' => $beforeEvent->payload,
						'documentIds' => $documentIds,
					];
					$inserted = $this->connection->fetchOne(
						sprintf(
							'INSERT INTO %s (site_id, submission_id, rule_id, kind, recipient_email, subject, status, attempts, payload_snapshot, created_at)
							 VALUES (:siteId, :subId, :ruleId, :kind, :recipient, :subject, \'queued\', 0, :snapshot, NOW()) RETURNING id',
							$deliveriesTable,
						),
						[
							'siteId' => $form->getSiteId(),
							'subId' => $submissionId,
							'ruleId' => (int) $rule['id'],
							'kind' => $kind,
							'recipient' => $recipient,
							'subject' => mb_substr($subject, 0, 255),
							'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
						],
					);
					$deliveryId = is_numeric($inserted) ? (int) $inserted : 0;
				}

				$this->messageBus->dispatch(new SendFormNotification(
					deliveryId: $deliveryId,
					siteId: $form->getSiteId(),
					formId: (int) $form->getId(),
					formSlug: $form->getSlug(),
					formTitle: $form->getTitle(),
					submissionId: $submissionId,
					recipientEmail: $recipient,
					subject: $subject,
					format: $format,
					htmlBody: $htmlBody,
					textBody: $textBody,
					replyTo: $replyTo,
					payload: $effectivePayload,
					documentIds: $documentIds,
				));
				++$enqueued;
			}
		}

		return $enqueued;
	}

	/**
	 * @param array<string,mixed> $payload
	 * @param array<mixed>        $blocked
	 * @param array<string,mixed> $additional
	 *
	 * @return array<string,mixed>
	 */
	private function applyFieldOverrides(array $payload, array $blocked, array $additional): array
	{
		$out = $payload;
		foreach ($blocked as $key) {
			if (is_string($key)) {
				unset($out[$key]);
			}
		}
		foreach ($additional as $k => $v) {
			if ('' !== trim($k)) {
				$out[$k] = $v;
			}
		}

		return $out;
	}

	/** @param array<string,mixed> $payload */
	private function interpolateText(string $template, string $formTitle, array $payload): string
	{
		$replacements = ['{{ form_title }}' => $formTitle, '{{form_title}}' => $formTitle];
		foreach ($payload as $k => $v) {
			$str = is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_SLASHES);
			$replacements['{{ '.$k.' }}'] = (string) $str;
			$replacements['{{'.$k.'}}'] = (string) $str;
		}

		return strtr($template, $replacements);
	}

	/** @param array<string,mixed> $payload */
	private function interpolateHtml(string $template, string $formTitle, array $payload): string
	{
		$replacements = [
			'{{ form_title }}' => htmlspecialchars($formTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			'{{form_title}}' => htmlspecialchars($formTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			'{{ all_fields }}' => $this->buildDefaultHtml($formTitle, $payload),
		];
		foreach ($payload as $k => $v) {
			$str = is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_SLASHES);
			$escaped = htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$replacements['{{ '.$k.' }}'] = $escaped;
			$replacements['{{'.$k.'}}'] = $escaped;
		}

		return strtr($template, $replacements);
	}

	/** @param array<string,mixed> $payload */
	private function buildDefaultHtml(string $formTitle, array $payload): string
	{
		$rows = [];
		foreach ($payload as $k => $v) {
			$label = htmlspecialchars($k, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$val = htmlspecialchars(is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_SLASHES), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$rows[] = sprintf('<tr><th align="left" style="padding:6px 10px;border-bottom:1px solid #e5e7eb;">%s</th><td style="padding:6px 10px;border-bottom:1px solid #e5e7eb;">%s</td></tr>', $label, $val);
		}

		return sprintf('<h2>%s</h2><table cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;width:100%%;">%s</table>', htmlspecialchars($formTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), implode('', $rows));
	}

	/** @param array<string,mixed> $payload */
	private function buildDefaultText(string $formTitle, array $payload): string
	{
		$lines = [$formTitle, str_repeat('-', strlen($formTitle))];
		foreach ($payload as $k => $v) {
			$val = is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_SLASHES);
			$lines[] = sprintf('%s: %s', $k, $val);
		}

		return implode("\n", $lines);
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
