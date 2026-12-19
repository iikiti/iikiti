<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Controller\Api\Storefront;

use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\EcommerceCoreBundle;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommerceCore\Schedule\StoreHoursEvaluator;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleDefinition;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceCoreBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/store')]
final class StoreHoursPublicController extends AbstractController
{
	public function __construct(
		private readonly StoreSettingsRepository $settingsRepository,
		private readonly StoreHoursEvaluator $hoursEvaluator,
	) {
	}

	#[Route('/hours', name: 'api_ecommerce_store_hours', methods: ['GET'])]
	public function getHours(): JsonResponse
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return $this->json(['error' => 'Site context is required.'], 400);
		}
		$siteId = SiteRegistry::getCurrent()->getId();
		if (null === $siteId || (int) $siteId <= 0) {
			return $this->json(['error' => 'Site context is required.'], 400);
		}

		$settings = $this->settingsRepository->findForSite((int) $siteId) ?? new StoreSettings((int) $siteId);
		$hoursJson = $settings->getStoreHoursJson();
		$definition = null !== $hoursJson ?
			StoreScheduleDefinition::fromArray($hoursJson, $settings->getStoreTimezone()) :
			StoreScheduleDefinition::alwaysOpen($settings->getStoreTimezone());

		$evaluation = $this->hoursEvaluator->evaluate($definition);

		$response = $this->json([
			...$evaluation->toArray(),
			'closedBehavior' => $settings->getClosedBehavior(),
			'closedMessage' => $settings->getClosedMessage(),
		]);
		$response->setPublic();
		$response->setMaxAge(60);
		$response->setVary(['Host', 'X-SITE-HOST'], false);

		return $response;
	}
}
