<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceShipping\EcommerceShippingBundle;
use iikiti\Extension\EcommerceShipping\Entity\ShippingMethod;
use iikiti\Extension\EcommerceShipping\Entity\ShippingZone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceShippingBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce')]
final class ShippingAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	#[Route('/shipping-zones', name: 'api_admin_ecommerce_shipping_zones_list', methods: ['GET'])]
	public function listZones(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<ShippingZone> $zones */
		$zones = $this->entityManager->getRepository(ShippingZone::class)->findBy(['siteId' => $siteId]);

		return $this->json(array_map(static fn (ShippingZone $z): array => [
			'id' => $z->getId(),
			'code' => $z->getCode(),
			'name' => $z->getName(),
			'countries' => $z->getCountriesJson(),
			'states' => $z->getStatesJson(),
			'postalPrefixes' => $z->getPostalPrefixesJson(),
			'isFallback' => $z->isFallback(),
		], $zones));
	}

	#[Route('/shipping-methods', name: 'api_admin_ecommerce_shipping_methods_list', methods: ['GET'])]
	public function listMethods(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<ShippingMethod> $methods */
		$methods = $this->entityManager->getRepository(ShippingMethod::class)->findBy(['siteId' => $siteId]);

		return $this->json(array_map(static fn (ShippingMethod $m): array => [
			'id' => $m->getId(),
			'zoneId' => $m->getZoneId(),
			'code' => $m->getCode(),
			'name' => $m->getName(),
			'calculatorType' => $m->getCalculatorType(),
			'enabled' => $m->isEnabled(),
			'allowedUserGroupIds' => $m->getAllowedUserGroupIds(),
		], $methods));
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}
}
