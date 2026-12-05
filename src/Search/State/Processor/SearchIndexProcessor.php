<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\SearchIndexResource;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Entity\SearchIndexField;
use iikiti\CMS\Search\Enum\SearchFieldSourceType;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Exception\SystemLockedException;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Service\IndexManager;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Handles CRUD and lifecycle operations on search index configurations.
 *
 * Enforces system-locked protection and tenant/global-admin authorization
 * plus strict field validation to prevent arbitrary SQL expressions.
 *
 * @implements ProcessorInterface<SearchIndexResource,mixed>
 */
#[AutoconfigureTag('api_platform.state_processor')]
readonly class SearchIndexProcessor implements ProcessorInterface
{
	private PostgreSQLSearchSqlHelper $sqlHelper;

	public function __construct(
		private SearchIndexRepository $indexRepository,
		private IndexManager $indexManager,
		private EntityManagerInterface $entityManager,
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		?PostgreSQLSearchSqlHelper $sqlHelper = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
		$this->sqlHelper = $sqlHelper ?? new PostgreSQLSearchSqlHelper();
	}

	#[\Override]
	public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
	{
		return match ($operation->getName()) {
			'admin_search_index_create' => $this->create($data),
			'admin_search_index_update' => $this->update($data, $uriVariables['id'] ?? null),
			'admin_search_index_delete' => $this->delete($uriVariables['id'] ?? null),
			default => $data,
		};
	}

	private function create(SearchIndexResource $resource): SearchIndexResource
	{
		$this->assertAuthorizedForIndex($resource->siteId, $resource->siteId, false);

		if (SearchIndexType::Custom !== SearchIndexType::from($resource->type)) {
			throw new UnprocessableEntityHttpException(sprintf('Cannot create %s type index via API. Use the config:init command for defaults.', $resource->type));
		}

		$index = new SearchIndex(
			$resource->slug,
			$resource->name,
			SearchIndexType::from($resource->type),
			$resource->engine,
			$resource->language,
		);

		$index->setDescription($resource->description);
		$index->setEnabled($resource->isEnabled);
		$index->setSiteId($resource->siteId);
		$index->setOptions($resource->options);

		$this->syncFields($index, $resource->fields);

		$this->entityManager->persist($index);
		$this->entityManager->flush();

		return SearchIndexResource::fromEntity($index);
	}

	private function update(SearchIndexResource $resource, int|string|null $id): SearchIndexResource
	{
		$index = $this->indexRepository->find($id);
		if (null === $index) {
			$this->assertAuthorizedForIndex($resource->siteId, $resource->siteId, false);

			return $resource;
		}

		$existingSiteId = $index->getSiteId();
		$this->assertAuthorizedForIndex(null !== $existingSiteId ? (int) $existingSiteId : null, $resource->siteId, $index->isSystemLocked());

		$index->setName($resource->name);
		$index->setDescription($resource->description);
		$index->setEnabled($resource->isEnabled);
		$index->setSiteId($resource->siteId);
		$index->setLanguage($resource->language);
		$index->setOptions($resource->options);

		if ($index->isSystemLocked()) {
			try {
				$index->setEngine($resource->engine);
			} catch (SystemLockedException) {
				throw new ConflictHttpException(sprintf('Search index "%s" is system-locked and its engine cannot be changed.', $index->getSlug()));
			}
		} else {
			$index->setEngine($resource->engine);
		}

		$this->syncFields($index, $resource->fields);

		$this->entityManager->persist($index);
		$this->entityManager->flush();

		return SearchIndexResource::fromEntity($index);
	}

	private function delete(int|string|null $id): null
	{
		$index = $this->indexRepository->find($id);
		if (null === $index) {
			return null;
		}

		$existingSiteId = $index->getSiteId();
		$normalizedSiteId = null !== $existingSiteId ? (int) $existingSiteId : null;
		$this->assertAuthorizedForIndex($normalizedSiteId, $normalizedSiteId, $index->isSystemLocked());

		if ($index->isSystemLocked()) {
			throw new ConflictHttpException(sprintf('Search index "%s" is system-locked and cannot be deleted.', $index->getSlug()));
		}

		$indexId = $index->getId();
		if (null !== $indexId) {
			try {
				$this->indexManager->dropIndex($indexId);
				$this->auditRecorder?->record(
					sprintf('Dropped search index "%s"', $index->getSlug()),
					'search_index_dropped',
					'search_index',
					$indexId,
					details: ['slug' => $index->getSlug()],
					siteId: $normalizedSiteId,
				);
			} catch (\Throwable) {
				// Log but don't fail — the config can still be removed
			}
		}

		$this->entityManager->remove($index);
		$this->entityManager->flush();

		return null;
	}

	private function assertAuthorizedForIndex(?int $existingSiteId, ?int $targetSiteId, bool $systemLocked): void
	{
		if (null === $this->security || null === $this->siteAccessPolicy) {
			return;
		}

		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authentication required.');
		}

		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return;
		}

		if ($systemLocked || null === $existingSiteId || null === $targetSiteId) {
			throw new AccessDeniedHttpException('Global administrator privileges are required to manage global or system-locked search indexes.');
		}

		$manageableSiteIds = array_map('strval', $this->siteAccessPolicy->getManageableSiteIds($user));
		if (!in_array((string) $existingSiteId, $manageableSiteIds, true) ||
			!in_array((string) $targetSiteId, $manageableSiteIds, true)
		) {
			throw new AccessDeniedHttpException('You do not have permission to manage search indexes for this site.');
		}
	}

	/**
	 * @param list<array{name:string, source_type:string, source:string, weight:int}> $fieldData
	 */
	private function syncFields(SearchIndex $index, array $fieldData): void
	{
		$fieldData = array_values(array_filter(
			$fieldData,
			static fn (array $fieldInfo): bool => 'asset_content' !== $fieldInfo['name'],
		));
		$fieldData[] = [
			'name' => 'asset_content',
			'source_type' => SearchFieldSourceType::Property->value,
			'source' => 'extracted_text',
			'weight' => 1,
		];
		$existing = [];
		foreach ($index->getFields() as $field) {
			$existing[$field->getName()] = $field;
		}

		$updatedNames = [];

		foreach ($fieldData as $fieldInfo) {
			try {
				$name = $this->sqlHelper->assertSafeFieldName($fieldInfo['name']);
				$sourceType = SearchFieldSourceType::tryFrom($fieldInfo['source_type']);
				if (null === $sourceType) {
					throw new \InvalidArgumentException(sprintf('Unknown field source_type "%s".', $fieldInfo['source_type']));
				}
				if (SearchFieldSourceType::Virtual === $sourceType) {
					throw new \InvalidArgumentException('Virtual SQL search fields cannot be configured via the API.');
				}

				$source = trim($fieldInfo['source']);
				if (SearchFieldSourceType::Column === $sourceType || SearchFieldSourceType::Alias === $sourceType) {
					$source = $this->sqlHelper->assertSafeObjectColumn($source);
				} elseif ('' === $source || strlen($source) > 128) {
					throw new \InvalidArgumentException(sprintf('Property source for field "%s" must be 1 to 128 characters.', $name));
				}
			} catch (\InvalidArgumentException $exception) {
				throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
			}

			$weight = max(1, min(4, $fieldInfo['weight']));
			$updatedNames[] = $name;

			$field = $existing[$name] ?? new SearchIndexField(
				$name,
				$sourceType,
				$source,
			);

			$field->setName($name);
			$field->setSourceType($sourceType);
			$field->setSource($source);
			$field->setWeight($weight);
			$field->setSearchIndex($index);

			if (!isset($existing[$name])) {
				$index->addField($field);
			}
		}

		foreach ($index->getFields() as $field) {
			if (!in_array($field->getName(), $updatedNames, true)) {
				$index->removeField($field);
			}
		}
	}
}
