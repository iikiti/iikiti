<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\SearchActionResource;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Search\Entity\SearchConfigGroup;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Entity\SearchIndexField;
use iikiti\CMS\Search\Entity\SiteGroup;
use iikiti\CMS\Search\Enum\SearchFieldSourceType;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProcessorInterface<mixed,mixed>
 */
#[AutoconfigureTag('api_platform.state_processor')]
readonly class SearchActionProcessor implements ProcessorInterface
{
	public function __construct(
		private SearchIndexRepository $indexRepository,
		private IndexManager $indexManager,
		private EntityManagerInterface $entityManager,
		private ?AuditRecorder $auditRecorder = null,
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[\Override]
	public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
	{
		$user = $this->security?->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy) {
			throw new AccessDeniedHttpException('Authentication and site access policy are required.');
		}
		$isGlobalAdmin = $this->siteAccessPolicy->isGlobalAdmin($user);

		$indexId = $uriVariables['id'] ?? null;
		$index = null;

		if (null !== $indexId) {
			$index = $this->indexRepository->find($indexId);
			if (null === $index) {
				throw new NotFoundHttpException(sprintf('Search index with id "%s" not found.', $indexId));
			}
			if (!$isGlobalAdmin) {
				$indexSiteId = (int) $index->getSiteId();
				if (
					0 === $indexSiteId ||
					!SiteRegistry::hasCurrent() ||
					(int) (SiteRegistry::getCurrent()->getId() ?? 0) !== $indexSiteId ||
					!$this->siteAccessPolicy->canManageSite($user, SiteRegistry::getCurrent())
				) {
					throw new AccessDeniedHttpException('Only global administrators can manage global or cross-site search indexes.');
				}
			}
		}

		if (in_array($operation->getName(), ['admin_search_rebuild_all', 'admin_search_config_init'], true) && !$isGlobalAdmin) {
			throw new AccessDeniedHttpException('Only global administrators can run global search maintenance actions.');
		}

		return match ($operation->getName()) {
			'admin_search_index_create_table' => null !== $index ?
				$this->createIndex($index) :
				throw new NotFoundHttpException('Search index id is required.'),
			'admin_search_index_drop_table' => null !== $index ?
				$this->dropIndex($index) :
				throw new NotFoundHttpException('Search index id is required.'),
			'admin_search_index_rebuild_table' => null !== $index ?
				$this->rebuildIndex($index) :
				throw new NotFoundHttpException('Search index id is required.'),
			'admin_search_rebuild_all' => $this->rebuildAll($data),
			'admin_search_config_init' => $this->initializeDefaults(),
			default => $data,
		};
	}

	private function createIndex(SearchIndex $index): SearchActionResource
	{
		$id = $index->getId();
		if (null === $id) {
			return $this->failure('Failed to create index: %s', 'Search index has no id.');
		}
		try {
			$this->indexManager->createIndex($id);

			return $this->success('Created search index table for "%s".', $index->getSlug());
		} catch (\Throwable $e) {
			return $this->failure('Failed to create index: %s', $e->getMessage());
		}
	}

	private function dropIndex(SearchIndex $index): SearchActionResource
	{
		$id = $index->getId();
		if (null === $id) {
			return $this->failure('Failed to drop index: %s', 'Search index has no id.');
		}
		try {
			$this->indexManager->dropIndex($id);
			$this->auditRecorder?->record(
				sprintf('Dropped search index "%s"', $index->getSlug()),
				'search_index_dropped',
				'search_index',
				$id,
				details: ['slug' => $index->getSlug()],
				siteId: null !== $index->getSiteId() ? (int) $index->getSiteId() : null,
			);

			return $this->success('Dropped search index table for "%s".', $index->getSlug());
		} catch (\Throwable $e) {
			return $this->failure('Failed to drop index: %s', $e->getMessage());
		}
	}

	private function rebuildIndex(SearchIndex $index): SearchActionResource
	{
		$id = $index->getId();
		if (null === $id) {
			return $this->failure('Failed to rebuild index: %s', 'Search index has no id.');
		}
		try {
			$this->indexManager->rebuildIndex($id);
			$this->auditRecorder?->record(
				sprintf('Rebuilt search index "%s"', $index->getSlug()),
				'search_index_rebuilt',
				'search_index',
				$id,
				details: ['slug' => $index->getSlug()],
				siteId: null !== $index->getSiteId() ? (int) $index->getSiteId() : null,
			);

			return $this->success('Rebuilt search index for "%s".', $index->getSlug());
		} catch (\Throwable $e) {
			return $this->failure('Failed to rebuild index: %s', $e->getMessage());
		}
	}

	private function rebuildAll(mixed $data): SearchActionResource
	{
		try {
			$siteIds = $data instanceof SearchActionResource ? $data->siteIds : null;
			$count = $this->indexManager->rebuildAll($siteIds);
			$this->auditRecorder?->record(
				sprintf('Rebuilt %d search index(es)', $count),
				'search_index_rebuilt',
				'search_index',
				details: ['rebuilt_count' => $count, 'site_ids' => $siteIds],
			);

			return new SearchActionResource(
				status: 'success',
				message: sprintf('Rebuilt %d search index(es).', $count),
				result: ['count' => $count],
			);
		} catch (\Throwable $e) {
			return $this->failure('Failed to rebuild indexes: %s', $e->getMessage());
		}
	}

	private function initializeDefaults(): SearchActionResource
	{
		$connection = $this->entityManager->getConnection();
		$connection->beginTransaction();

		try {
			$frontend = $this->createDefaultIndex(
				'frontend',
				'Front-end Search',
				SearchIndexType::Frontend,
				'Default front-end search index for public site search.',
				[
					['title', SearchFieldSourceType::Property, 'title', 4],
					['content', SearchFieldSourceType::Property, 'content', 3],
					['body', SearchFieldSourceType::Property, 'body', 3],
					['excerpt', SearchFieldSourceType::Property, 'excerpt', 2],
					['tags', SearchFieldSourceType::Property, 'tags', 2],
					['slug', SearchFieldSourceType::Property, 'slug', 1],
					['type', SearchFieldSourceType::Column, 'type', 1],
				],
			);
			$admin = $this->createDefaultIndex(
				'admin',
				'Administration Search',
				SearchIndexType::Admin,
				'System-level administration search index. System-locked: cannot be deleted, but fields can be managed.',
				[
					['title', SearchFieldSourceType::Property, 'title', 4],
					['content', SearchFieldSourceType::Property, 'content', 3],
					['body', SearchFieldSourceType::Property, 'body', 3],
					['excerpt', SearchFieldSourceType::Property, 'excerpt', 2],
					['tags', SearchFieldSourceType::Property, 'tags', 2],
					['slug', SearchFieldSourceType::Property, 'slug', 1],
					['type', SearchFieldSourceType::Column, 'type', 2],
					['id', SearchFieldSourceType::Column, 'id', 1],
					['created_date', SearchFieldSourceType::Column, 'created_date', 1],
					['keywords', SearchFieldSourceType::Property, 'keywords', 2],
					['meta_description', SearchFieldSourceType::Property, 'meta_description', 2],
				],
			);

			$this->entityManager->flush();

			$group = new SearchConfigGroup('default', 'Default Search Configuration');
			$group->setDescription('Default search configuration group containing frontend and admin search indexes.');
			$group->setSystem(true);
			$indexIds = array_values(array_filter(
				[$frontend->getId(), $admin->getId()],
				static fn (int|string|null $id): bool => null !== $id
			));
			$group->setSearchIndexIds($indexIds);
			$this->entityManager->persist($group);

			$siteGroup = new SiteGroup('default', 'All Sites');
			$siteGroup->setDescription('Default site group containing all sites.');
			$siteGroup->setSystem(true);
			$this->entityManager->persist($siteGroup);
			$this->entityManager->flush();
			$connection->commit();

			return $this->success('Default search configurations created successfully.');
		} catch (\Throwable $e) {
			$connection->rollBack();

			return $this->failure('%s', $e->getMessage());
		}
	}

	/**
	 * @param list<array{0:string,1:SearchFieldSourceType,2:string,3:int}> $fields
	 */
	private function createDefaultIndex(
		string $slug,
		string $name,
		SearchIndexType $type,
		string $description,
		array $fields,
	): SearchIndex {
		$index = new SearchIndex($slug, $name, $type, 'postgresql', 'english');
		$index->setDescription($description);
		$index->setSystemLocked(SearchIndexType::Admin === $type);

		foreach ($fields as $position => [$fieldName, $sourceType, $source, $weight]) {
			$field = new SearchIndexField($fieldName, $sourceType, $source);
			$field->setWeight($weight);
			$field->setPosition($position + 1);
			$index->addField($field);
		}

		$this->entityManager->persist($index);

		return $index;
	}

	private function success(string $message, mixed ...$args): SearchActionResource
	{
		return new SearchActionResource(
			status: 'success',
			message: sprintf($message, ...$args),
		);
	}

	private function failure(string $message, mixed ...$args): SearchActionResource
	{
		return new SearchActionResource(
			status: 'error',
			message: sprintf($message, ...$args),
		);
	}
}
