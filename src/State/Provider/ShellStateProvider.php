<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\ShellResource;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ShellRepository;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Read side for the Layouts admin screen: list and fetch shells scoped to the
 * current site plus global (`site_id = 0`) shells.
 *
 * @implements ProviderInterface<ShellResource>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class ShellStateProvider implements ProviderInterface
{
	public function __construct(
		private ShellRepository $shellRepository,
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;

		if ('admin_shell_get' === $operation->getName()) {
			$shell = $this->shellRepository->find($uriVariables['id'] ?? null, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$shell instanceof Shell) {
				throw new NotFoundHttpException('Shell not found.');
			}
			$shellSiteId = (int) $shell->getSiteId();
			if (0 !== $shellSiteId && $shellSiteId !== $siteId) {
				throw new NotFoundHttpException('Shell not found.');
			}

			return ShellResource::fromEntity($shell);
		}

		/** @var list<Shell> $shells */
		$shells = $this->shellRepository->createQueryBuilder('s', null, ['filterBySite' => false, 'filterByPublished' => false])->
			leftJoin('s.properties', 'props')->
			addSelect('props')->
			where('s.site IN (:siteIds)')->
			setParameter('siteIds', [$siteId, 0])->
			orderBy('s.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		usort($shells, static fn (Shell $a, Shell $b): int => $a->getPriority() <=> $b->getPriority());

		return array_map(static fn (Shell $shell): ShellResource => ShellResource::fromEntity($shell), $shells);
	}
}
