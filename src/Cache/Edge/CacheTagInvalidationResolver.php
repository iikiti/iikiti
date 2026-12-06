<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\DeliveryToken;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Entity\Object\NavigationMenuItem;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use Psr\Log\LoggerInterface;

/**
 * Maps written ORM entities and property changes to targeted cache tags.
 */
final readonly class CacheTagInvalidationResolver
{
	/** Fields whose change affects navigation, listings, or route resolution. */
	private const array LISTING_RELEVANT_FIELDS = [
		'title',
		'name',
		'slug',
		'path',
		'pagePath',
		'parent',
		'parentId',
		'sortOrder',
		'position',
		'navVisible',
		'inNavigation',
		'isPublished',
		'published',
		'publishAt',
		'publishedAt',
		'unpublishAt',
		'publishState',
		'status',
	];

	private CacheTag $cacheTag;

	public function __construct(
		?CacheTag $cacheTag = null,
		private ?LoggerInterface $logger = null,
	) {
		$this->cacheTag = $cacheTag ?? new CacheTag('');
	}

	/**
	 * @param list<object>                   $inserted
	 * @param list<object>                   $updated
	 * @param list<object>                   $deleted
	 * @param array<int,array<string,mixed>> $changeSets keyed by spl_object_id($entity)
	 *
	 * @return array{tagsBySite:array<int,list<string>>,fallbackGlobal:bool}
	 */
	public function resolve(array $inserted, array $updated, array $deleted, array $changeSets = []): array
	{
		$tagsBySite = [];
		$fallbackGlobal = false;

		foreach ($inserted as $entity) {
			$this->collectForEntity($entity, true, [], $tagsBySite, $fallbackGlobal);
		}
		foreach ($deleted as $entity) {
			$this->collectForEntity($entity, true, [], $tagsBySite, $fallbackGlobal);
		}
		foreach ($updated as $entity) {
			$changedFields = array_keys($changeSets[spl_object_id($entity)] ?? []);
			$this->collectForEntity($entity, false, $changedFields, $tagsBySite, $fallbackGlobal);
		}

		foreach ($tagsBySite as $siteId => $tagMap) {
			$tagsBySite[$siteId] = array_keys($tagMap);
		}

		/** @var array<int,list<string>> $tagsBySite */
		return [
			'tagsBySite' => $tagsBySite,
			'fallbackGlobal' => $fallbackGlobal,
		];
	}

	/**
	 * @param list<string>                  $changedFields
	 * @param array<int,array<string,true>> $tagsBySite
	 */
	private function collectForEntity(
		object $entity,
		bool $isCreateOrDelete,
		array $changedFields,
		array &$tagsBySite,
		bool &$fallbackGlobal,
	): void {
		if ($entity instanceof DigitalAssetVariant) {
			$asset = $entity->getAsset();
			$assetId = $asset->getId();
			if (null !== $assetId) {
				$siteId = max(0, (int) $asset->getSiteId());
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->object($assetId));
			}

			return;
		}

		if ($entity instanceof ObjectProperty) {
			$owner = $entity->getObject();
			if ($owner instanceof DbObject) {
				$propName = $entity->getName();
				$this->collectForDbObject($owner, false, '' !== $propName ? [$propName] : [], $tagsBySite, $fallbackGlobal);
			}

			return;
		}

		if ($entity instanceof DbObject) {
			$this->collectForDbObject($entity, $isCreateOrDelete, $changedFields, $tagsBySite, $fallbackGlobal);
		}
	}

	/**
	 * @param list<string>                  $changedFields
	 * @param array<int,array<string,true>> $tagsBySite
	 */
	private function collectForDbObject(
		DbObject $entity,
		bool $isCreateOrDelete,
		array $changedFields,
		array &$tagsBySite,
		bool &$fallbackGlobal,
	): void {
		// Infrastructure noise denylist: token writes never purge edge/fragment caches.
		if ($entity instanceof ApiToken || $entity instanceof DeliveryToken) {
			return;
		}

		$id = $entity->getId();
		$siteId = max(0, (int) $entity->getSiteId());

		if ($entity instanceof Site) {
			if (null !== $id) {
				$this->addTag($tagsBySite, (int) $id, $this->cacheTag->site($id));
			}

			return;
		}

		if ($entity instanceof User) {
			if (null !== $id) {
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->object($id));
			}

			return;
		}

		if ($entity instanceof Page || $entity instanceof CustomContentEntry || $entity instanceof TaxonomyTerm) {
			if (null !== $id) {
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->object($id));
			}
			if ($siteId > 0 && ($isCreateOrDelete || $this->hasListingRelevantChange($changedFields))) {
				$type = $entity instanceof Page ? 'page' : ($entity instanceof TaxonomyTerm ? 'term' : 'custom_content');
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->listing($siteId, $type));
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->listing($siteId, 'objects'));
			}

			return;
		}

		if ($entity instanceof NavigationMenu) {
			if (null !== $id) {
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->object($id));
			}
			if ($siteId > 0) {
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->listing($siteId, 'menu'));
			}

			return;
		}

		if ($entity instanceof NavigationMenuItem) {
			if (null !== $id) {
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->object($id));
			}
			$menuId = $entity->getMenuId();
			if ($menuId > 0) {
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->object($menuId));
			}
			if ($siteId > 0) {
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->listing($siteId, 'menu'));
			}

			return;
		}

		if ($entity instanceof Template || $entity instanceof Shell || $entity instanceof ReusableBlock || $entity instanceof AbstractDigitalAsset || $entity instanceof Taxonomy) {
			if (null !== $id) {
				$this->addTag($tagsBySite, $siteId, $this->cacheTag->object($id));
			}

			return;
		}

		// Unmapped DbObject subtype: fail safe with site-wide tag + global fragment fallback.
		$this->logger?->notice('Unmapped DbObject subtype in CacheTagInvalidationResolver; falling back to site-wide invalidation.', [
			'class' => $entity::class,
			'site_id' => $siteId,
		]);
		if (null !== $id) {
			$this->addTag($tagsBySite, $siteId, $this->cacheTag->object($id));
		}
		if ($siteId > 0) {
			$this->addTag($tagsBySite, $siteId, $this->cacheTag->site($siteId));
		}
		$fallbackGlobal = true;
	}

	/** @param list<string> $changedFields */
	private function hasListingRelevantChange(array $changedFields): bool
	{
		if ([] === $changedFields) {
			return true;
		}
		foreach ($changedFields as $field) {
			if (in_array($field, self::LISTING_RELEVANT_FIELDS, true)) {
				return true;
			}
		}

		return false;
	}

	/** @param array<int,array<string,true>> $tagsBySite */
	private function addTag(array &$tagsBySite, int $siteId, string $tag): void
	{
		$tagsBySite[$siteId][$tag] = true;
	}
}
