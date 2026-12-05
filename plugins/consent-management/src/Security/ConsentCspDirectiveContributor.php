<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Security;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\CspDirectiveContributorInterface;
use iikiti\Extension\ConsentManagement\Repository\ConsentServiceDefinitionRepository;
use iikiti\Extension\ConsentManagement\Service\ConsentService;

/**
 * Contributes deduplicated script-src, frame-src, and connect-src origins
 * strictly for enabled consent-managed services on the active site so unlocked
 * scripts and embeds are not blocked by prod CSP.
 */
final readonly class ConsentCspDirectiveContributor implements CspDirectiveContributorInterface
{
	private const MAX_ORIGINS_PER_DIRECTIVE = 24;

	public function __construct(
		private PluginActivationChecker $activationChecker,
		private ConsentService $consentService,
		private ConsentServiceDefinitionRepository $serviceRepository,
	) {
	}

	/**
	 * @return array<string, list<string>>
	 */
	public function getDirectives(string $environment): array
	{
		if (!SiteRegistry::hasCurrent()) {
			return [];
		}

		$site = SiteRegistry::getCurrent();
		if (!$this->activationChecker->isActiveForSite('consent-management', $site)) {
			return [];
		}

		$ctx = $this->consentService->resolveGroupContext($site);
		$services = $this->serviceRepository->findEnabledForGroup($ctx['group']?->getId());
		if ([] === $services) {
			return [];
		}

		$scriptOrigins = [];
		$frameOrigins = [];
		$connectOrigins = [];

		foreach ($services as $service) {
			$mode = $service->getBlockingMode();
			foreach ($service->getDomains() as $domain) {
				$host = strtolower(trim($domain));
				if ('' === $host || str_contains($host, ' ') || str_contains($host, ';')) {
					continue;
				}
				$withoutScheme = (string) preg_replace('#^https?://#i', '', $host);
				$hostname = explode('/', $withoutScheme)[0];
				if ('' === $hostname) {
					continue;
				}
				$origin = 'https://'.$hostname;
				if ('iframe' === $mode || 'all' === $mode) {
					$frameOrigins[$origin] = true;
				}
				if ('script' === $mode || 'all' === $mode) {
					$scriptOrigins[$origin] = true;
					$connectOrigins[$origin] = true;
				}
			}
		}

		$directives = [];
		if ([] !== $scriptOrigins) {
			$directives['script-src'] = array_slice(array_keys($scriptOrigins), 0, self::MAX_ORIGINS_PER_DIRECTIVE);
		}
		if ([] !== $frameOrigins) {
			$directives['frame-src'] = array_slice(array_keys($frameOrigins), 0, self::MAX_ORIGINS_PER_DIRECTIVE);
		}
		if ([] !== $connectOrigins) {
			$directives['connect-src'] = array_slice(array_keys($connectOrigins), 0, self::MAX_ORIGINS_PER_DIRECTIVE);
		}

		return $directives;
	}
}
