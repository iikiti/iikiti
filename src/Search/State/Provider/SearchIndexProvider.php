<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\SearchIndexResource;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides {@see SearchIndexResource} data for the admin API.
 *
 * @implements ProviderInterface<SearchIndexResource>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class SearchIndexProvider implements ProviderInterface
{
	public function __construct(
		private SearchIndexRepository $indexRepository,
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
	{
		[$isGlobalAdmin, $manageableSiteIds] = $this->resolveVisibilityContext();

		$id = $uriVariables['id'] ?? null;

		if (null !== $id) {
			$index = $this->indexRepository->find($id);
			if (null === $index) {
				return null;
			}
			if (!$this->canViewIndex($index, $isGlobalAdmin, $manageableSiteIds)) {
				throw new AccessDeniedHttpException('You do not have permission to view this search index.');
			}

			return SearchIndexResource::fromEntity($index);
		}

		/** @var list<SearchIndex> $indexes */
		$indexes = $this->indexRepository->findAll();
		$visible = array_values(array_filter(
			$indexes,
			fn (SearchIndex $index): bool => $this->canViewIndex($index, $isGlobalAdmin, $manageableSiteIds),
		));

		usort($visible, static fn (SearchIndex $a, SearchIndex $b): int => strcmp($a->getName(), $b->getName()));

		return array_map(SearchIndexResource::fromEntity(...), $visible);
	}

	/**
	 * @return array{0:bool,1:list<string>}
	 */
	private function resolveVisibilityContext(): array
	{
		if (null === $this->security || null === $this->siteAccessPolicy) {
			return [true, []];
		}

		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authentication required.');
		}

		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return [true, []];
		}

		return [false, array_map('strval', $this->siteAccessPolicy->getManageableSiteIds($user))];
	}

	/**
	 * @param list<string> $manageableSiteIds
	 */
	private function canViewIndex(SearchIndex $index, bool $isGlobalAdmin, array $manageableSiteIds): bool
	{
		if ($isGlobalAdmin) {
			return true;
		}
		if ($index->isSystemLocked()) {
			return false;
		}
		$siteId = $index->getSiteId();
		if (null === $siteId) {
			return true;
		}

		return in_array((string) $siteId, $manageableSiteIds, true);
	}
}
