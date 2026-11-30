<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Reusable;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;

/**
 * Maintains the `reusable_block_usages` inverted index whenever templates,
 * pages, shells, or reusable blocks are saved or deleted.
 */
final class ReusableBlockUsageIndexer
{
	/** @var list<string> */
	public const TRACKED_PROPERTY_NAMES = [
		'blocks',
		'blocks_draft',
		'dynamic_blocks',
		'dynamic_blocks_draft',
		'dynamic_blocks_locales',
		'dynamic_blocks_draft_locales',
	];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ReusableBlockUsageRepository $usages,
	) {
	}

	public function reindexContext(string $contextType, int|string $contextId): void
	{
		$normalizedType = strtolower(trim($contextType));
		$entity = $this->loadEntity($normalizedType, $contextId);
		if (!$entity instanceof DbObject) {
			$this->usages->deleteForContext($normalizedType, $contextId);

			return;
		}

		$this->usages->replaceContextUsages($normalizedType, $contextId, $this->extractForEntity($entity, $normalizedType));
	}

	public function deleteContext(string $contextType, int|string $contextId): void
	{
		$this->usages->deleteForContext($contextType, $contextId);
	}

	public function rebuildAll(): int
	{
		return $this->entityManager->getConnection()->transactional(function (): int {
			$this->usages->deleteAll();
			$count = 0;
			$classes = [
				Template::class => 'template',
				ReusableBlock::class => 'reusable_block',
				Shell::class => 'shell',
				Page::class => 'page',
				CustomContentEntry::class => 'customcontententry',
			];
			foreach ($classes as $class => $type) {
				$lastId = 0;
				while (true) {
					/** @var ObjectRepository<DbObject> $repo */
					$repo = $this->entityManager->getRepository($class);
					/** @var list<DbObject> $batch */
					$batch = $repo->createQueryBuilder('e', null, ['filterBySite' => false, 'filterByPublished' => false])
						->leftJoin('e.properties', 'props')
						->addSelect('props')
						->andWhere('e.id > :lastId')
						->setParameter('lastId', $lastId)
						->orderBy('e.id', 'ASC')
						->setMaxResults(100)
						->getQuery()
						->getResult();
					if ([] === $batch) {
						break;
					}
					foreach ($batch as $entity) {
						$id = $entity->getId();
						if (null === $id) {
							continue;
						}
						$lastId = (int) $id;
						$this->usages->replaceContextUsages($type, $id, $this->extractForEntity($entity, $type));
						++$count;
					}
					$this->entityManager->clear();
				}
			}

			return $count;
		});
	}

	public static function contextTypeForObject(DbObject $object): ?string
	{
		return match (true) {
			$object instanceof Template => 'template',
			$object instanceof ReusableBlock => 'reusable_block',
			$object instanceof Shell => 'shell',
			$object instanceof Page => 'page',
			$object instanceof CustomContentEntry => 'customcontententry',
			default => null,
		};
	}

	/**
	 * @return list<array{reusableBlockId: int, siteId: int, isDraft: bool, blockPath: string}>
	 */
	public function extractForEntity(DbObject $entity, string $contextType): array
	{
		$siteId = (int) $entity->getSiteId();
		$specs = match ($contextType) {
			'template', 'reusable_block' => [
				['name' => 'blocks', 'isDraft' => false, 'treeMode' => 'regions'],
				['name' => 'blocks_draft', 'isDraft' => true, 'treeMode' => 'regions'],
			],
			'shell' => [
				['name' => 'blocks', 'isDraft' => false, 'treeMode' => 'list'],
			],
			default => [
				['name' => 'dynamic_blocks', 'isDraft' => false, 'treeMode' => 'regions'],
				['name' => 'dynamic_blocks_draft', 'isDraft' => true, 'treeMode' => 'regions'],
				['name' => 'dynamic_blocks_locales', 'isDraft' => false, 'treeMode' => 'locale_regions'],
				['name' => 'dynamic_blocks_draft_locales', 'isDraft' => true, 'treeMode' => 'locale_regions'],
			],
		};

		$rows = [];
		$props = $entity->getProperties();
		foreach ($specs as $spec) {
			$prop = $props->get($spec['name']);
			if (!$prop instanceof ObjectProperty) {
				continue;
			}
			$value = $prop->getValue();
			if (!is_array($value) || [] === $value) {
				continue;
			}

			if ('list' === $spec['treeMode']) {
				$this->walkNodes($value, $spec['name'], $siteId, $spec['isDraft'], $rows);
			} elseif ('locale_regions' === $spec['treeMode']) {
				foreach ($value as $locale => $regions) {
					if (!is_array($regions)) {
						continue;
					}
					foreach ($regions as $regionId => $nodes) {
						if (is_array($nodes)) {
							$this->walkNodes($nodes, $spec['name'].'.'.$locale.'.'.$regionId, $siteId, $spec['isDraft'], $rows);
						}
					}
				}
			} else {
				foreach ($value as $regionId => $nodes) {
					if (is_array($nodes)) {
						$this->walkNodes($nodes, $spec['name'].'.'.$regionId, $siteId, $spec['isDraft'], $rows);
					}
				}
			}
		}

		return $rows;
	}

	/**
	 * @param array<mixed>                                                                    $nodes
	 * @param list<array{reusableBlockId: int, siteId: int, isDraft: bool, blockPath: string}> $rows
	 */
	private function walkNodes(array $nodes, string $prefix, int $siteId, bool $isDraft, array &$rows): void
	{
		foreach ($nodes as $index => $node) {
			if (!is_array($node)) {
				continue;
			}
			$path = $prefix.'.'.$index;
			if ('synced_component' === ($node['type'] ?? null)) {
				$componentId = $node['content']['componentId'] ?? null;
				if (is_numeric($componentId) && (int) $componentId > 0) {
					$rows[] = [
						'reusableBlockId' => (int) $componentId,
						'siteId' => $siteId,
						'isDraft' => $isDraft,
						'blockPath' => $path,
					];
				}
			}
			if (is_array($node['children'] ?? null)) {
				$this->walkNodes($node['children'], $path.'.children', $siteId, $isDraft, $rows);
			}
		}
	}

	private function loadEntity(string $contextType, int|string $contextId): ?DbObject
	{
		$class = match ($contextType) {
			'template' => Template::class,
			'reusable_block' => ReusableBlock::class,
			'shell' => Shell::class,
			'page' => Page::class,
			'customcontententry' => CustomContentEntry::class,
			default => DbObject::class,
		};

		$repo = $this->entityManager->getRepository($class);
		/** @psalm-suppress TooManyArguments */
		$entity = $repo->find($contextId, null, null, ['filterBySite' => false, 'filterByPublished' => false, 'cache' => false]);

		return $entity instanceof DbObject ? $entity : null;
	}
}
