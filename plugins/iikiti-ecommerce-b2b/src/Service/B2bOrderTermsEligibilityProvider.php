<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;
use iikiti\Extension\EcommerceB2b\Entity\B2bOrderMeta;
use iikiti\Extension\EcommerceCore\Contract\OrderTermsEligibilityProviderInterface;

/**
 * Guards `start_processing_on_terms` and `cancel_unpaid_terms` transitions on `ecommerce_order`.
 */
final readonly class B2bOrderTermsEligibilityProvider implements OrderTermsEligibilityProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function hasActiveNetTerms(int $siteId, int $orderId): bool
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(EcommerceB2bBundle::PLUGIN_SLUG)) {
			return false;
		}

		/** @var B2bOrderMeta|null $meta */
		$meta = $this->entityManager->getRepository(B2bOrderMeta::class)->findOneBy([
			'siteId' => $siteId,
			'orderId' => $orderId,
		]);

		return $meta instanceof B2bOrderMeta && $meta->getPaymentTermsDays() > 0;
	}

	#[\Override]
	public function canCancelUnpaidTermsOrder(int $siteId, int $orderId): bool
	{
		if (!$this->hasActiveNetTerms($siteId, $orderId)) {
			return false;
		}

		$conn = $this->entityManager->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$shippedCount = (int) $conn->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s.ecommerce_shipments WHERE order_id = :orderId', $q),
			['orderId' => $orderId],
		);

		return 0 === $shippedCount;
	}
}
