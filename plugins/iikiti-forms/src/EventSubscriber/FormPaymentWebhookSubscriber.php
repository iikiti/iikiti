<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\EventSubscriber;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\EcommercePayments\Event\PaymentWebhookReceivedEvent;
use iikiti\Extension\EcommercePayments\Service\PaymentService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Reconciles asynchronous payment webhook updates (Stripe, PayPal, Adyen, etc.)
 * back into `ecommerce_payment_transactions`, `form_submissions.meta_json['payment']`,
 * Audit log, and Visual Pipelines triggers for `source_type = 'form_submission'`.
 */
final readonly class FormPaymentWebhookSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ?PaymentService $paymentService = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		if (!class_exists(PaymentWebhookReceivedEvent::class)) {
			return [];
		}

		return [
			PaymentWebhookReceivedEvent::class => 'onWebhookReceived',
		];
	}

	public function onWebhookReceived(PaymentWebhookReceivedEvent $event): void
	{
		$newState = match ($event->eventType) {
			'payment_intent.succeeded', 'PAYMENT.CAPTURE.COMPLETED' => 'captured',
			'payment_intent.payment_failed', 'PAYMENT.CAPTURE.DENIED' => 'failed',
			'charge.refunded', 'PAYMENT.CAPTURE.REFUNDED' => 'refunded',
			default => null,
		};
		if (null === $newState) {
			return;
		}

		// PaymentWebhookController::extractSafeSummary() normalizes gateway refs into `gatewayReference`.
		$reference = $event->summary['gatewayReference'] ??
			$event->summary['payment_intent'] ??
			$event->summary['id'] ??
			$event->summary['reference'] ??
			null;
		if (!is_string($reference) || '' === trim($reference)) {
			return;
		}

		$txTable = $this->tableNames->resolve('ecommerce_payment_transactions');
		$txRow = $this->connection->fetchAssociative(
			sprintf(
				"SELECT id, state, source_reference FROM %s WHERE site_id = :siteId AND gateway_code = :gateway AND gateway_reference = :ref AND source_type = 'form_submission' LIMIT 1",
				$txTable,
			),
			[
				'siteId' => $event->siteId,
				'gateway' => $event->gatewayCode,
				'ref' => trim($reference),
			],
		);
		if (false === $txRow || !is_string($txRow['source_reference'] ?? null)) {
			return;
		}

		$txId = (int) $txRow['id'];
		$currentState = (string) ($txRow['state'] ?? '');
		if (null !== $this->paymentService && $currentState !== $newState) {
			$transition = match ($newState) {
				'captured' => 'pending' === $currentState ? 'authorize' : ('authorized' === $currentState ? 'capture' : null),
				'failed' => 'pending' === $currentState ? 'fail' : null,
				'refunded' => in_array($currentState, ['captured', 'partially_refunded'], true) ? 'refund_full' : null,
			};
			if (null !== $transition) {
				try {
					$this->paymentService->transition($txId, $transition, 'system');
					if ('captured' === $newState && 'pending' === $currentState) {
						$this->paymentService->transition($txId, 'capture', 'system');
					}
				} catch (\Throwable) {
					// State may already have been transitioned concurrently.
				}
			}
		}

		if (1 !== preg_match('/^form:(\d+):submission:(sub_[a-z0-9-]+)$/i', $txRow['source_reference'], $matches)) {
			return;
		}
		$formId = (int) $matches[1];
		$submissionUuid = $matches[2];

		$subTable = $this->tableNames->resolve('form_submissions');
		$this->connection->executeStatement(
			sprintf(
				"UPDATE %s SET meta_json = jsonb_set(COALESCE(meta_json, '{}'::jsonb), '{payment}', COALESCE(meta_json->'payment', '{}'::jsonb) || jsonb_build_object('state', :state::text, 'gatewayReference', :ref::text), true) WHERE site_id = :siteId AND submission_uuid = :uuid",
				$subTable,
			),
			[
				'state' => $newState,
				'ref' => trim($reference),
				'siteId' => $event->siteId,
				'uuid' => $submissionUuid,
			],
		);

		$auditAction = match ($newState) {
			'refunded' => 'form_payment_refunded',
			'failed' => 'form_payment_failed',
			default => 'form_payment_confirmed',
		};
		$this->auditRecorder?->record(
			summary: sprintf('Webhook updated payment #%d (%s) to "%s"', $txId, $submissionUuid, $newState),
			action: $auditAction,
			objectType: 'ecommerce_payment_transactions',
			objectId: $txId,
			details: ['formId' => $formId, 'submissionUuid' => $submissionUuid, 'eventType' => $event->eventType, 'state' => $newState],
			siteId: $event->siteId,
			actorType: 'system',
		);

		$trigger = 'captured' === $newState ? 'forms.payment_completed' : ('failed' === $newState ? 'forms.payment_failed' : null);
		if (null !== $trigger) {
			$this->pipelineDispatcher?->dispatch(
				$event->siteId,
				$trigger,
				[
					'form_id' => $formId,
					'submission_uuid' => $submissionUuid,
					'transaction_id' => $txId,
					'state' => $newState,
				],
			);
		}
	}
}
