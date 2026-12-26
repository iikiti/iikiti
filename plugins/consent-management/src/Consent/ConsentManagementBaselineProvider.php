<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Consent;

use iikiti\CMS\Consent\ConsentBaselineProviderInterface;
use iikiti\CMS\Consent\ConsentBaselineSnapshot;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ConsentManagement\Repository\ConsentServiceDefinitionRepository;
use iikiti\Extension\ConsentManagement\Service\ConsentService;

/**
 * Contributes enabled site/group {@see \iikiti\Extension\ConsentManagement\Entity\ConsentServiceDefinition}
 * entries to the global consent drift baseline when `consent-management` is active.
 */
final readonly class ConsentManagementBaselineProvider implements ConsentBaselineProviderInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private SiteRepository $siteRepository,
		private ConsentService $consentService,
		private ConsentServiceDefinitionRepository $serviceRepository,
	) {
	}

	#[\Override]
	public function provideForSite(int $siteId): ConsentBaselineSnapshot
	{
		if ($siteId <= 0) {
			return ConsentBaselineSnapshot::empty();
		}

		$site = $this->siteRepository->find($siteId);
		if (null === $site || !$this->activationChecker->isActiveForSite('consent-management', $site)) {
			return ConsentBaselineSnapshot::empty();
		}

		$ctx = $this->consentService->resolveGroupContext($site);
		$definitions = $this->serviceRepository->findEnabledForGroup($ctx['group']?->getId());
		if ([] === $definitions) {
			return ConsentBaselineSnapshot::empty();
		}

		$cookies = [];
		$storageKeys = [];
		$origins = [];
		$scriptPatterns = [];
		$embedPatterns = [];
		$services = [];

		foreach ($definitions as $service) {
			foreach ($service->getDomains() as $domain) {
				$origins[] = $domain;
			}
			foreach ($service->getScriptPatterns() as $pattern) {
				$scriptPatterns[] = $pattern;
			}
			foreach ($service->getEmbedPatterns() as $pattern) {
				$embedPatterns[] = $pattern;
			}
			foreach ($service->getCookies() as $cookie) {
				$pattern = trim($cookie['namePattern']);
				if ('' !== $pattern) {
					$cookies[] = $pattern;
				}
			}
			foreach ($service->getStorageKeys() as $key) {
				$trimmed = trim($key);
				if ('' !== $trimmed) {
					$storageKeys[] = [
						'storage' => 'any',
						'pattern' => $trimmed,
					];
				}
			}
			$services[$service->getServiceKey()] = [
				'name' => $service->getName(),
				'category' => $service->getCategory(),
				'source' => 'consent-management',
			];
		}

		return new ConsentBaselineSnapshot(
			cookiePatterns: $cookies,
			storageKeyPatterns: $storageKeys,
			allowedOrigins: $origins,
			scriptPatterns: $scriptPatterns,
			embedPatterns: $embedPatterns,
			services: $services,
		);
	}
}
