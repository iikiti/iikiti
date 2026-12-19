<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Webhook\OutboundWebhookEvent;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;
use iikiti\Extension\EcommerceLicensing\Mail\EcommerceLicensingEmailSenderProvider;
use iikiti\Extension\EcommerceLicensing\Message\SendLicenseEmailMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class LicenseIssuanceService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly LicenseKeyService $keyService,
		private readonly AuditRecorder $auditRecorder,
		private readonly MessageBusInterface $messageBus,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * Idempotently issues licenses for every line item on an order matching an enabled LicensePolicy.
	 *
	 * @return list<License> newly issued licenses (already-issued items are skipped)
	 */
	public function issueForOrder(int $siteId, int $orderId, string $actorType = 'system'): array
	{
		$conn = $this->entityManager->getConnection();
		$ordersTable = $this->tableNames->resolve('ecommerce_orders');
		$itemsTable = $this->tableNames->resolve('ecommerce_order_items');
		$variantsTable = $this->tableNames->resolve('ecommerce_product_variants');

		$order = $conn->fetchAssociative(
			sprintf('SELECT id, site_id, user_id, order_number, customer_email FROM %s WHERE id = :orderId AND site_id = :siteId', $ordersTable),
			['orderId' => $orderId, 'siteId' => $siteId],
		);
		if (false === $order) {
			return [];
		}

		$items = $conn->fetchAllAssociative(
			sprintf(
				'SELECT oi.id AS order_item_id, oi.variant_id, oi.quantity, v.product_id
				 FROM %s oi
				 LEFT JOIN %s v ON v.id = oi.variant_id AND v.site_id = :siteId
				 WHERE oi.order_id = :orderId
				 ORDER BY oi.id ASC',
				$itemsTable,
				$variantsTable,
			),
			['orderId' => $orderId, 'siteId' => $siteId],
		);
		if ([] === $items) {
			return [];
		}

		$userId = isset($order['user_id']) ? (int) $order['user_id'] : null;
		$customerEmail = (string) ($order['customer_email'] ?? '');
		$orderNumber = (string) ($order['order_number'] ?? '');

		$issued = [];
		foreach ($items as $item) {
			$orderItemId = (int) $item['order_item_id'];
			$variantId = (int) $item['variant_id'];
			$productId = isset($item['product_id']) ? (int) $item['product_id'] : 0;
			$qty = max(1, (int) $item['quantity']);

			$policy = $this->findMatchingPolicy($siteId, $variantId, $productId);
			if (null === $policy || null === $policy->getId()) {
				continue;
			}

			for ($seq = 0; $seq < $qty; ++$seq) {
				$existing = $this->entityManager->getRepository(License::class)->findOneBy([
					'siteId' => $siteId,
					'orderId' => $orderId,
					'orderItemId' => $orderItemId,
					'sequenceIndex' => $seq,
				]);
				if ($existing instanceof License) {
					continue;
				}

				$license = $this->issueSingle(
					siteId: $siteId,
					policy: $policy,
					customerEmail: $customerEmail,
					userId: $userId,
					orderId: $orderId,
					orderItemId: $orderItemId,
					sequenceIndex: $seq,
					orderNumber: $orderNumber,
					actorType: $actorType,
				);
				if ($license instanceof License) {
					$issued[] = $license;
				}
			}
		}

		return $issued;
	}

	/**
	 * Issues a single license directly (manual admin issuance or subscription-linked issuance).
	 *
	 * @param array<string, mixed>|null $entitlementsOverride
	 * @param array<string, mixed>      $metadata
	 *
	 * @return array{license: License, rawKey: string}
	 */
	public function issueManual(
		int $siteId,
		int $policyId,
		string $customerEmail,
		?int $userId = null,
		?int $subscriptionId = null,
		?int $maxSeatsOverride = null,
		?\DateTimeImmutable $expiresAtOverride = null,
		?array $entitlementsOverride = null,
		array $metadata = [],
		string $actorType = 'user',
	): array {
		$policy = $this->entityManager->getRepository(LicensePolicy::class)->findOneBy([
			'id' => $policyId,
			'siteId' => $siteId,
		]);
		if (!$policy instanceof LicensePolicy) {
			throw new \InvalidArgumentException(sprintf('License policy #%d not found.', $policyId));
		}

		$email = strtolower(trim($customerEmail));
		if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException('A valid customer email is required.');
		}

		$generated = $this->keyService->generate($siteId, $policyId, $policy->getKeyPrefix());
		$expiresAt = $expiresAtOverride;
		if (null === $expiresAt && null !== $policy->getValidityDays() && $policy->getValidityDays() > 0) {
			$expiresAt = new \DateTimeImmutable()->add(new \DateInterval(sprintf('P%dD', $policy->getValidityDays())));
		}

		$license = new License(
			siteId: $siteId,
			policyId: $policyId,
			customerEmail: $email,
			keyHash: $generated['keyHash'],
			hashKeyId: $generated['hashKeyId'],
			encryptionKeyId: $generated['encryptionKeyId'],
			keyCiphertext: $generated['keyCiphertext'],
			keyLast4: $generated['keyLast4'],
			subscriptionId: $subscriptionId,
			userId: $userId,
			maxSeats: $maxSeatsOverride ?? $policy->getMaxSeats(),
			expiresAt: $expiresAt,
			entitlementsJson: $entitlementsOverride ?? $policy->getEntitlementsJson(),
			metadataJson: $metadata,
		);

		$this->entityManager->persist($license);
		$this->entityManager->flush();

		$this->notifyIssued($license, $policy, null, $actorType);

		return [
			'license' => $license,
			'rawKey' => $generated['rawKey'],
		];
	}

	private function issueSingle(
		int $siteId,
		LicensePolicy $policy,
		string $customerEmail,
		?int $userId,
		int $orderId,
		int $orderItemId,
		int $sequenceIndex,
		?string $orderNumber,
		string $actorType,
	): ?License {
		$policyId = (int) $policy->getId();
		$generated = $this->keyService->generate($siteId, $policyId, $policy->getKeyPrefix());
		$now = new \DateTimeImmutable();
		$expiresAt = null !== $policy->getValidityDays() && $policy->getValidityDays() > 0 ?
			$now->add(new \DateInterval(sprintf('P%dD', $policy->getValidityDays()))) :
			null;

		$conn = $this->entityManager->getConnection();
		$licTable = $this->tableNames->resolve('ecommerce_licenses');

		// Use DBAL ON CONFLICT DO NOTHING RETURNING id so concurrent order/payment
		// events never trigger a UniqueConstraintViolationException that closes the shared EntityManager.
		$insertedId = $conn->fetchOne(
			sprintf(
				'INSERT INTO %s (
					site_id, policy_id, order_id, order_item_id, sequence_index, subscription_id,
					user_id, customer_email, key_hash, hash_key_id, encryption_key_id,
					key_ciphertext, key_last4, state, max_seats, active_seats_count,
					expires_at, grace_until, entitlements_json, metadata_json, issued_at, updated_at
				) VALUES (
					:siteId, :policyId, :orderId, :orderItemId, :sequenceIndex, NULL,
					:userId, :customerEmail, :keyHash, :hashKeyId, :encryptionKeyId,
					:keyCiphertext, :keyLast4, :state, :maxSeats, 0,
					:expiresAt, NULL, :entitlementsJson, :metadataJson, :issuedAt, :updatedAt
				)
				ON CONFLICT (site_id, order_id, order_item_id, sequence_index) WHERE order_id IS NOT NULL
				DO NOTHING
				RETURNING id',
				$licTable,
			),
			[
				'siteId' => $siteId,
				'policyId' => $policyId,
				'orderId' => $orderId,
				'orderItemId' => $orderItemId,
				'sequenceIndex' => max(0, $sequenceIndex),
				'userId' => $userId,
				'customerEmail' => strtolower(trim($customerEmail)),
				'keyHash' => $generated['keyHash'],
				'hashKeyId' => $generated['hashKeyId'],
				'encryptionKeyId' => $generated['encryptionKeyId'],
				'keyCiphertext' => $generated['keyCiphertext'],
				'keyLast4' => strtoupper(substr($generated['keyLast4'], -4)),
				'state' => License::STATE_ACTIVE,
				'maxSeats' => $policy->getMaxSeats(),
				'expiresAt' => $expiresAt?->format('Y-m-d H:i:sP'),
				'entitlementsJson' => json_encode($policy->getEntitlementsJson(), JSON_THROW_ON_ERROR),
				'metadataJson' => '{}',
				'issuedAt' => $now->format('Y-m-d H:i:sP'),
				'updatedAt' => $now->format('Y-m-d H:i:sP'),
			],
		);

		if (false === $insertedId || null === $insertedId) {
			return null;
		}

		$license = $this->entityManager->find(License::class, (int) $insertedId);
		if (!$license instanceof License) {
			return null;
		}

		$this->notifyIssued($license, $policy, $orderNumber, $actorType);

		return $license;
	}

	private function notifyIssued(
		License $license,
		LicensePolicy $policy,
		?string $orderNumber,
		string $actorType,
	): void {
		$siteId = $license->getSiteId();
		$licenseId = $license->getId();
		$maskedKey = $license->getMaskedKey($policy->getKeyPrefix());

		$safePayload = [
			'site_id' => $siteId,
			'license_id' => $licenseId,
			'policy_id' => $policy->getId(),
			'order_id' => $license->getOrderId(),
			'subscription_id' => $license->getSubscriptionId(),
			'key_last4' => $license->getKeyLast4(),
			'state' => $license->getState(),
			'active_seats_count' => $license->getActiveSeatsCount(),
			'max_seats' => $license->getMaxSeats(),
		];

		$this->auditRecorder->record(
			summary: sprintf('Issued software license #%d (%s)', (int) $licenseId, $maskedKey),
			action: 'ecom_lic_issued',
			objectType: 'ecommerce_license',
			objectId: $licenseId,
			afterState: $safePayload,
			siteId: $siteId,
			actorType: $actorType,
		);

		$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
			siteId: $siteId,
			eventType: 'ecommerce.license.issued',
			data: $safePayload,
			idempotencyKey: sprintf('ecom_lic_iss:%d', (int) $licenseId),
		));

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			'ecommerce.license.issued',
			$safePayload,
			idempotencyKey: sprintf('ecom_lic_iss:%d', (int) $licenseId),
		);

		if ('' !== $license->getCustomerEmail() && 'redacted@deleted.invalid' !== $license->getCustomerEmail() && null !== $licenseId) {
			$this->messageBus->dispatch(new SendLicenseEmailMessage(
				siteId: $siteId,
				licenseId: $licenseId,
				senderKey: EcommerceLicensingEmailSenderProvider::LICENSE_ISSUED,
				recipientEmail: $license->getCustomerEmail(),
				context: [
					'masked_key' => $maskedKey,
					'order_number' => $orderNumber ?? '',
					'expires_at' => $license->getExpiresAt()?->format('Y-m-d') ?? 'Perpetual',
					'portal_hint' => 'Sign in to your customer portal to view your full license key and manage devices.',
				],
				includeKey: $policy->isIncludeKeyInEmail(),
			));
		}
	}

	private function findMatchingPolicy(int $siteId, int $variantId, int $productId): ?LicensePolicy
	{
		$repo = $this->entityManager->getRepository(LicensePolicy::class);
		if ($variantId > 0) {
			$byVariant = $repo->findOneBy([
				'siteId' => $siteId,
				'variantId' => $variantId,
				'enabled' => true,
			]);
			if ($byVariant instanceof LicensePolicy) {
				return $byVariant;
			}
		}

		if ($productId > 0) {
			$byProduct = $repo->findOneBy([
				'siteId' => $siteId,
				'productId' => $productId,
				'variantId' => null,
				'enabled' => true,
			]);
			if ($byProduct instanceof LicensePolicy) {
				return $byProduct;
			}
		}

		return null;
	}
}
