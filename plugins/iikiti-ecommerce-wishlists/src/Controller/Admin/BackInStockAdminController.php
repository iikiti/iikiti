<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Controller\Admin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceWishlists\EcommerceWishlistsBundle;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceWishlistsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/back-in-stock')]
final class BackInStockAdminController extends AbstractController
{
	public function __construct(
		private readonly Connection $connection,
	) {
	}

	#[Route('/demand', name: 'api_admin_ecommerce_bis_demand', methods: ['GET'])]
	public function demand(): JsonResponse
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);

		$rows = $this->connection->fetchAllAssociative(
			"SELECT variant_id, COUNT(*) AS waiting_count
			 FROM ecommerce_back_in_stock_subscriptions
			 WHERE site_id = :siteId AND status = 'active'
			 GROUP BY variant_id
			 ORDER BY waiting_count DESC
			 LIMIT 50",
			['siteId' => $siteId],
		);

		return $this->json($rows);
	}
}
