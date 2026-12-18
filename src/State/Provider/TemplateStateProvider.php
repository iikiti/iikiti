<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\TemplateResource;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\TemplateRepository;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Provides template data for the admin UI (`/admin/templates`), scoped to the
 * current site plus global (`site_id = 0`) templates.
 *
 * @implements ProviderInterface<TemplateResource|TraversablePaginator<TemplateResource>>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class TemplateStateProvider implements ProviderInterface
{
	public function __construct(
		private TemplateRepository $repository,
		#[Autowire('%api/default_pagination_page_size%')]
		private int $pageSize = 25,
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$templateId = $uriVariables['id'] ?? null;

		if (null !== $templateId) {
			$template = $this->repository->find($templateId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$template instanceof Template) {
				return null;
			}
			$tSiteId = (int) $template->getSiteId();
			if (0 !== $tSiteId && $tSiteId !== $siteId) {
				return null;
			}

			return TemplateResource::fromEntity($template);
		}

		$page = max(1, (int) ($context['filters']['page'] ?? 1));
		$itemsPerPage = max(1, min(100, (int) ($context['filters']['itemsPerPage'] ?? $this->pageSize)));
		$offset = ($page - 1) * $itemsPerPage;

		$qb = $this->repository->createQueryBuilder('t', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('t.properties', 'props')->
			addSelect('props')->
			where('t.site IN (:siteIds)')->
			setParameter('siteIds', [$siteId, 0])->
			orderBy('t.id', \SortDirection::Ascending)->
			setMaxResults($itemsPerPage)->
			setFirstResult($offset);

		$paginator = new \Doctrine\ORM\Tools\Pagination\Paginator($qb->getQuery(), fetchJoinCollection: true);
		$results = iterator_to_array($paginator, false);
		$total = count($paginator);

		/** @var list<Template> $results */
		$items = array_map(static fn (Template $t): TemplateResource => TemplateResource::fromEntity($t), $results);

		return new TraversablePaginator(
			new \ArrayIterator($items),
			(float) $page,
			(float) $itemsPerPage,
			(float) $total,
		);
	}
}
