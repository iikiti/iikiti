<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\CustomContent;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\SchemaEvolution\SchemaWriteLock;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Web\Routing\ReservedRoutePrefixRegistry;

/**
 * Reusable programmatic manager for creating and updating CustomContentEntry
 * records (used by Admin controllers and Form → Object Mapping).
 */
final readonly class CustomContentEntryManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentTypeDefinitionRepository $contentTypes,
		private CustomContentEntryRepository $entries,
		private CustomContentEntryValidator $validator,
		private DatabaseTableNameResolver $tableNames,
		private ReservedRoutePrefixRegistry $reservedPrefixes,
		private ?SchemaWriteLock $schemaWriteLock = null,
	) {
	}

	/**
	 * @param array<string,mixed> $values
	 *
	 * @return array{entry:CustomContentEntry,action:'created'|'updated'}
	 */
	public function createOrUpdate(
		int $siteId,
		string $contentTypeSlug,
		string $title,
		array $values,
		string $mode = 'create',
		?string $upsertMatchProperty = null,
		string $initialStatus = 'default',
		int $creatorId = 0,
	): array {
		$ct = $this->contentTypes->findOneBy(['site' => $siteId, 'slug' => $contentTypeSlug]);
		if (!$ct instanceof ContentTypeDefinition) {
			throw new \InvalidArgumentException(sprintf('Custom content type "%s" not found for site %d.', $contentTypeSlug, $siteId));
		}

		$cleanValues = $this->validator->validateAndSanitizeEntryValues($ct, $values, $siteId);

		$existing = null;
		if ('upsert' === $mode && null !== $upsertMatchProperty && '' !== trim($upsertMatchProperty)) {
			$matchVal = $cleanValues[$upsertMatchProperty] ?? null;
			if (is_scalar($matchVal) && '' !== (string) $matchVal) {
				$existing = $this->findBySiteAndProperty($siteId, $contentTypeSlug, $upsertMatchProperty, (string) $matchVal);
			}
		}

		if ($existing instanceof CustomContentEntry) {
			$this->entityManager->getConnection()->transactional(function () use ($existing, $title, $cleanValues): void {
				if ('' !== trim($title)) {
					$existing->setTitle(mb_substr(trim($title), 0, 255));
				}
				foreach ($cleanValues as $fieldName => $fieldValue) {
					if (null !== $fieldValue) {
						$existing->setProperty($fieldName, $fieldValue);
					}
				}
				$this->entityManager->flush();
			});

			return ['entry' => $existing, 'action' => 'updated'];
		}

		$cleanTitle = '' !== trim($title) ? mb_substr(trim($title), 0, 255) : ucfirst($contentTypeSlug).' '.date('Y-m-d H:i');
		$baseSlug = $this->slugify($cleanTitle);
		$slug = $this->allocateUniqueSlug($siteId, $contentTypeSlug, $baseSlug);

		$entry = new CustomContentEntry();
		$entry->setProperties(new ArrayCollection());
		$entry->setSiteId($siteId);
		$entry->setCreatorId($creatorId);
		$entry->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$entry->setContentTypeSlug($contentTypeSlug);
		$entry->setSlug($slug);
		$entry->setTitle($cleanTitle);

		if (!$ct->isPublishableType()) {
			$entry->setIsPublished(true);
			$entry->setPublishState('published');
		} elseif ('published' === $initialStatus) {
			$entry->setIsPublished(true);
			$entry->setPublishState('published');
		} else {
			$entry->setIsPublished(false);
			$entry->setPublishState('default' === $initialStatus ? 'draft' : $initialStatus);
		}

		foreach ($cleanValues as $fieldName => $fieldValue) {
			if (null !== $fieldValue) {
				$entry->setProperty($fieldName, $fieldValue);
			}
		}

		$path = null;
		if ($ct->hasPublicRoutes()) {
			$prefix = trim($ct->getRoutePrefix() ?? '', '/');
			$candidate = '' !== $prefix ? $prefix.'/'.$slug : $slug;
			if (!$this->reservedPrefixes->isReserved($candidate) && strlen($candidate) <= 512) {
				$path = $candidate;
				$entry->setPath($path);
			}
		}

		$this->entityManager->getConnection()->transactional(function () use ($entry, $path, $siteId, $contentTypeSlug): void {
			$this->schemaWriteLock?->assertWritable($siteId, $contentTypeSlug);
			$this->entityManager->persist($entry);
			$this->entityManager->flush();
			if (null !== $path) {
				$this->entityManager->getConnection()->executeStatement(
					$this->tableNames->qualifySql('INSERT INTO custom_content_route_paths (site_id, entry_id, path) VALUES (:siteId, :entryId, :path) ON CONFLICT DO NOTHING'),
					['siteId' => $siteId, 'entryId' => (int) $entry->getId(), 'path' => $path],
				);
			}
		});

		return ['entry' => $entry, 'action' => 'created'];
	}

	public function findBySiteAndProperty(int $siteId, string $contentTypeSlug, string $propertyName, string $value): ?CustomContentEntry
	{
		$id = $this->entityManager->getConnection()->fetchOne(
			$this->tableNames->qualifySql(
				"SELECT ol.id FROM object_lookup ol
				 INNER JOIN object_properties op ON op.object_id = ol.id
				 WHERE ol.site_id = :siteId AND ol.type = 'customcontententry' AND ol.cce_content_type_slug = :slug
				   AND op.name = :prop AND op.value = :val
				 LIMIT 1",
			),
			['siteId' => $siteId, 'slug' => $contentTypeSlug, 'prop' => $propertyName, 'val' => $value],
		);
		if (!is_numeric($id)) {
			return null;
		}
		$entry = $this->entries->find((int) $id);

		return $entry instanceof CustomContentEntry ? $entry : null;
	}

	private function allocateUniqueSlug(int $siteId, string $contentTypeSlug, string $baseSlug): string
	{
		$candidate = $baseSlug;
		for ($i = 0; $i < 5; ++$i) {
			$exists = $this->entityManager->getConnection()->fetchOne(
				$this->tableNames->qualifySql("SELECT 1 FROM object_lookup WHERE site_id = :siteId AND type = 'customcontententry' AND cce_content_type_slug = :typeSlug AND cce_slug = :slug LIMIT 1"),
				['siteId' => $siteId, 'typeSlug' => $contentTypeSlug, 'slug' => $candidate],
			);
			if (false === $exists) {
				return $candidate;
			}
			$candidate = mb_substr($baseSlug, 0, 110).'-'.bin2hex(random_bytes(4));
		}

		return mb_substr($baseSlug, 0, 100).'-'.bin2hex(random_bytes(6));
	}

	private function slugify(string $value): string
	{
		$slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $value), '-'));

		return '' !== $slug ? mb_substr($slug, 0, 120) : 'entry-'.bin2hex(random_bytes(4));
	}
}
