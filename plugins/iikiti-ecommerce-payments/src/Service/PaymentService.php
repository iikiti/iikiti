<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceCore\Event\PaymentStateChangedEvent;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class PaymentService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		#[Target('ecommerce_payment')]
		private readonly WorkflowInterface $paymentWorkflow,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	public function transition(int $transactionId, string $transitionName, string $actorType = 'system'): PaymentTransaction
	{
		$previousState = 'pending';
		/** @var PaymentTransaction $tx */
		$tx = $this->entityManager->wrapInTransaction(function () use ($transactionId, $transitionName, &$previousState): PaymentTransaction {
			/** @var PaymentTransaction|null $locked */
			$locked = $this->entityManager->find(PaymentTransaction::class, $transactionId, LockMode::PESSIMISTIC_WRITE);
			if (null === $locked) {
				throw new \InvalidArgumentException(sprintf('Payment transaction %d not found.', $transactionId));
			}
			$previousState = $locked->getState();
			if (!$this->paymentWorkflow->can($locked, $transitionName)) {
				throw new \DomainException(sprintf('Cannot apply transition "%s" from state "%s".', $transitionName, $locked->getState()));
			}
			$this->paymentWorkflow->apply($locked, $transitionName);
			$this->entityManager->flush();

			return $locked;
		});

		$auditAction = match ($transitionName) {
			'authorize' => 'ecom_payment_authorized',
			'capture' => 'ecom_payment_captured',
			'void' => 'ecom_payment_voided',
			default => 'ecom_payment_refunded',
		};

		$this->auditRecorder->record(
			summary: sprintf('Payment transaction #%d transitioned via "%s" to "%s"', $transactionId, $transitionName, $tx->getState()),
			action: $auditAction,
			objectType: 'ecommerce_payment_transactions',
			objectId: $tx->getId(),
			siteId: $tx->getSiteId(),
			actorType: $actorType,
		);

		$amount = $tx->getAmount();
		$this->eventDispatcher->dispatch(new PaymentStateChangedEvent(
			siteId: $tx->getSiteId(),
			orderId: $tx->getOrderId(),
			transactionId: (int) $tx->getId(),
			fromState: $previousState,
			toState: $tx->getState(),
			amountMinor: $amount->amountMinor,
			currencyCode: $amount->currencyCode,
			sourceType: $tx->getSourceType(),
			sourceReference: $tx->getSourceReference(),
		));

		return $tx;
	}
}
