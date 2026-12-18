<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\EcommerceInventory\Service\InventoryAdjustmentService;
use iikiti\Extension\EcommerceWishlists\Entity\BackInStockSubscription;
use iikiti\Extension\EcommerceWishlists\Message\DispatchBackInStockAlertsMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Address;

#[AsMessageHandler]
final class DispatchBackInStockAlertsHandler
{
	private const BATCH_SIZE = 100;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly InventoryAdjustmentService $inventoryService,
		private readonly EmailSenderInterface $emailSender,
		private readonly MessageBusInterface $messageBus,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	public function __invoke(DispatchBackInStockAlertsMessage $message): void
	{
		if ($this->inventoryService->getSiteAvailable($message->siteId, $message->variantId) <= 0) {
			return;
		}

		/** @var list<BackInStockSubscription> $subs */
		$subs = $this->entityManager->createQueryBuilder()->
			select('s')->
			from(BackInStockSubscription::class, 's')->
			where('s.siteId = :siteId AND s.variantId = :variantId AND s.status = :status AND s.id > :lastId')->
			setParameter('siteId', $message->siteId)->
			setParameter('variantId', $message->variantId)->
			setParameter('status', BackInStockSubscription::STATUS_ACTIVE)->
			setParameter('lastId', $message->lastId)->
			orderBy('s.id', \SortDirection::Ascending)->
			setMaxResults(self::BATCH_SIZE)->
			getQuery()->
			getResult();

		if ([] === $subs) {
			return;
		}

		$sent = 0;
		$maxId = $message->lastId;
		foreach ($subs as $sub) {
			$subId = (int) $sub->getId();
			$maxId = max($maxId, $subId);
			$sub->markNotified();
			$this->emailSender->send(new OutboundEmail(
				senderKey: 'ecommerce.back_in_stock.alert',
				siteId: $message->siteId,
				recipients: [new Address($sub->getCustomerEmail())],
				context: ['variant_id' => $message->variantId],
				idempotencyKey: sprintf('ecom_bis:%d:%d:%d', $message->siteId, $message->variantId, $subId),
				deliveryMode: DeliveryMode::Auto,
			));
			++$sent;
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Sent %d back-in-stock alerts for variant #%d', $sent, $message->variantId),
			action: 'ecom_bis_alerts_sent',
			objectType: 'ecommerce_back_in_stock_subscriptions',
			objectId: $message->variantId,
			siteId: $message->siteId,
			actorType: 'system',
		);

		if (self::BATCH_SIZE === count($subs)) {
			$this->messageBus->dispatch(new DispatchBackInStockAlertsMessage(
				siteId: $message->siteId,
				variantId: $message->variantId,
				lastId: $maxId,
			));
		}
	}
}
