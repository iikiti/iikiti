<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Registry;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportDatasetProviderInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ExportDatasetRegistry
{
	/** @var list<ExportDatasetProviderInterface> */
	private array $providers;

	/**
	 * @param iterable<ExportDatasetProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.export_dataset_provider')]
		iterable $providers,
		private readonly PluginActivationChecker $pluginActivationChecker,
		private readonly AuthorizationCheckerInterface $authorizationChecker,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly TokenStorageInterface $tokenStorage,
	) {
		$this->providers = [];
		foreach ($providers as $provider) {
			$this->providers[] = $provider;
		}
	}

	/**
	 * Returns all active, authorized export datasets for the given site.
	 *
	 * @return list<ExportDatasetDefinition>
	 */
	public function listAuthorized(int $siteId): array
	{
		$results = [];
		$seen = [];

		foreach ($this->providers as $provider) {
			foreach ($provider->getDatasets($siteId) as $def) {
				if (isset($seen[$def->key])) {
					continue;
				}
				if (null !== $def->pluginSlug && !$this->isPluginActive($def->pluginSlug)) {
					continue;
				}
				if (!$this->isAuthorized($def)) {
					continue;
				}
				$seen[$def->key] = true;
				$results[] = $def;
			}
		}

		usort($results, static fn (ExportDatasetDefinition $a, ExportDatasetDefinition $b): int => [$a->group, $a->label] <=> [$b->group, $b->label]);

		return $results;
	}

	/**
	 * Resolves a dataset definition and its provider, enforcing plugin activation
	 * and per-dataset authorization.
	 *
	 * @return array{definition: ExportDatasetDefinition, provider: ExportDatasetProviderInterface}
	 */
	public function resolveAuthorized(string $datasetKey, int $siteId): array
	{
		foreach ($this->providers as $provider) {
			if (!$provider->supports($datasetKey, $siteId)) {
				continue;
			}
			foreach ($provider->getDatasets($siteId) as $def) {
				if ($def->key !== $datasetKey) {
					continue;
				}
				if (null !== $def->pluginSlug && !$this->isPluginActive($def->pluginSlug)) {
					throw new NotFoundHttpException(sprintf('Export dataset "%s" is not active on this site.', $datasetKey));
				}
				if (!$this->isAuthorized($def)) {
					throw new AccessDeniedException(sprintf('Access denied for export dataset "%s".', $datasetKey));
				}

				return ['definition' => $def, 'provider' => $provider];
			}
		}

		throw new NotFoundHttpException(sprintf('Export dataset "%s" not found.', $datasetKey));
	}

	private function isPluginActive(string $pluginSlug): bool
	{
		if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			return $this->pluginActivationChecker->isActiveForSite($pluginSlug, SiteRegistry::getCurrent());
		}

		return $this->pluginActivationChecker->isActive($pluginSlug);
	}

	private function isAuthorized(ExportDatasetDefinition $def): bool
	{
		if (!$def->siteScoped) {
			$user = $this->tokenStorage->getToken()?->getUser();
			if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
				return false;
			}
		}

		return $this->authorizationChecker->isGranted($def->requiredPermission);
	}
}
