<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Reusable;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Web\BlockEditor\Render\RootContainerRule;
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;

/**
 * Application service for creating, expanding, cloning, converting, and
 * detaching {@see ReusableBlock} entries (synced components & starter patterns).
 */
final readonly class ReusableBlockService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ReusableBlockUsageRepository $usages,
		private SyncedComponentTreeValidator $treeValidator,
		private ?RenderedFragmentCache $renderedFragmentCache = null,
		private ?ContentPublishingManager $publishingManager = null,
		private ?BlockTreeSanitizer $treeSanitizer = null,
		private ?PresenceStore $presence = null,
	) {
	}

	/**
	 * Creates a new ReusableBlock from a single canvas block node (or list of nodes).
	 * Non-container roots are wrapped in a `container` so `RootContainerRule` is
	 * always satisfied, while `reusable_root_type` records the primary inner type.
	 *
	 * @param array<string,mixed>|list<array<string,mixed>> $nodeOrNodes
	 */
	public function createFromSubtree(
		string $title,
		string $kind,
		array $nodeOrNodes,
		int $siteId,
		User $actor,
		?string $category = null,
		?string $description = null,
		bool $publish = false,
	): ReusableBlock {
		$trimmedTitle = trim($title);
		if ('' === $trimmedTitle || mb_strlen($trimmedTitle) > 255) {
			throw new \InvalidArgumentException('Title must be between 1 and 255 characters.');
		}

		$nodes = array_is_list($nodeOrNodes) ? $nodeOrNodes : [$nodeOrNodes];
		if ([] === $nodes) {
			throw new \InvalidArgumentException('At least one block node is required.');
		}

		$firstType = (string) ($nodes[0]['type'] ?? 'container');
		$wrappedNodes = $this->normalizeMainNodes($nodes);
		$cleanNodes = $this->regenerateGeneratedIds($this->stripCssPreviewData($wrappedNodes));
		$tree = ['main' => $cleanNodes];
		if (null !== $this->treeSanitizer) {
			$tree = $this->treeSanitizer->sanitizeTree($tree);
		}

		$violation = $this->treeValidator->validateForContext($tree, 'reusable_block', 0, $siteId);
		if (null !== $violation) {
			throw new \InvalidArgumentException($violation->message);
		}

		$block = new ReusableBlock();
		$block->setProperties(new ArrayCollection());
		$block->setSiteId($siteId);
		$block->setCreatorId($actor->getId() ?? 0);
		$block->setCreatedDate(new \DateTimeImmutable());
		$block->setKind($kind);
		$block->setCategory($category);
		$block->setRootType($firstType);
		$block->setSlug($this->slugify($trimmedTitle));
		$block->setTitle($trimmedTitle);
		if (null !== $description && '' !== trim($description)) {
			$block->setDescription(trim($description));
		}
		$block->setBlocksDraft($tree);
		$block->setDraftVersion(1);
		if ($publish && null === $this->publishingManager) {
			$block->setBlocks($tree);
			$block->setIsPublished(true);
			$block->setPublishState('published');
		}

		$this->entityManager->persist($block);
		$this->entityManager->flush();

		if ($publish && null !== $this->publishingManager && null !== $block->getId()) {
			$outcome = $this->publishingManager->requestPublish('reusable_block', (int) $block->getId(), $actor);
			if ($outcome['ok'] && !($outcome['workflowRequired'] ?? false)) {
				$block->setBlocks($tree);
				$block->setIsPublished(true);
				$this->entityManager->flush();
			}
		}

		return $block;
	}

	/**
	 * Returns deep-cloned concrete block nodes with fresh `blk_*` IDs for
	 * inserting a Starter Pattern or detaching a Synced Component.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function expandForDetach(ReusableBlock $block, bool $useDraft = false): array
	{
		if (!$useDraft) {
			if (true !== $block->isPublished()) {
				return [];
			}
			$tree = $block->getBlocks() ?? [];
		} else {
			$tree = $block->getBlocksDraft() ?? $block->getBlocks() ?? [];
		}
		$nodes = is_array($tree['main'] ?? null) ? $tree['main'] : [];

		return $this->regenerateGeneratedIds($nodes);
	}

	/**
	 * Replaces every `synced_component` reference to `$block` across all
	 * templates, pages, shells, and other reusable blocks with detached local
	 * block copies inside a single transaction.
	 */
	public function detachAllUsages(ReusableBlock $block, ?int $siteId = null): int
	{
		$blockId = (int) ($block->getId() ?? 0);
		if ($blockId <= 0) {
			return 0;
		}

		$usageRows = $this->usages->findByReusableBlockId($blockId, $siteId);
		if ([] === $usageRows) {
			return 0;
		}

		$contexts = [];
		foreach ($usageRows as $row) {
			if (null !== $siteId && (int) $row->getSiteId() !== $siteId) {
				continue;
			}
			$key = $row->getContextType().':'.$row->getContextId();
			$contexts[$key] = [$row->getContextType(), (int) $row->getContextId()];
		}

		$detachedCount = 0;
		$replacedNotices = [];
		$this->entityManager->getConnection()->transactional(function () use ($contexts, $block, $blockId, $siteId, &$detachedCount, &$replacedNotices): void {
			foreach ($contexts as [$contextType, $contextId]) {
				$entity = $this->loadContextEntity($contextType, $contextId);
				if (!$entity instanceof DbObject) {
					continue;
				}
				if (null !== $siteId && (int) $entity->getSiteId() !== $siteId) {
					continue;
				}

				$changed = false;
				$propNames = match ($contextType) {
					'template', 'reusable_block' => ['blocks', 'blocks_draft'],
					'shell' => ['blocks'],
					default => ['dynamic_blocks', 'dynamic_blocks_draft', 'dynamic_blocks_locales', 'dynamic_blocks_draft_locales'],
				};

				foreach ($propNames as $propName) {
					$prop = $entity->getProperties()->get($propName);
					$val = $prop?->getValue();
					if (!is_array($val)) {
						continue;
					}
					$isDraft = str_contains($propName, 'draft');
					if ('shell' === $contextType) {
						$updated = $this->replaceInNodeList($val, $block, $blockId, $isDraft, $detachedCount);
						if ($updated !== $val) {
							$entity->setProperty($propName, $updated);
							$changed = true;
						}
					} elseif (str_ends_with($propName, '_locales')) {
						$updated = $val;
						foreach ($val as $localeKey => $localeRegions) {
							if (!is_array($localeRegions)) {
								continue;
							}
							foreach ($localeRegions as $regionId => $nodes) {
								if (is_array($nodes)) {
									$updated[$localeKey][$regionId] = $this->replaceInNodeList($nodes, $block, $blockId, $isDraft, $detachedCount);
								}
							}
						}
						if ($updated !== $val) {
							$entity->setProperty($propName, $updated);
							$changed = true;
						}
					} else {
						$updated = $val;
						foreach ($val as $regionId => $nodes) {
							if (is_array($nodes)) {
								$updated[$regionId] = $this->replaceInNodeList($nodes, $block, $blockId, $isDraft, $detachedCount);
							}
						}
						if ($updated !== $val) {
							$entity->setProperty($propName, $updated);
							$changed = true;
						}
					}
				}

				if ($changed) {
					$epoch = (int) ($entity->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue() ?? 0);
					$newEpoch = $epoch + 1;
					$entity->setProperty(RoomChannel::EPOCH_PROPERTY, $newEpoch);
					if (in_array($contextType, ['template', 'reusable_block', 'page', 'customcontententry', 'object'], true)) {
						$revType = in_array($contextType, ['template', 'reusable_block'], true) ? $contextType : 'object';
						$versionKey = BlockContentKeys::forContext($revType)->versionKey;
						$ver = (int) ($entity->getProperties()->get($versionKey)?->getValue() ?? 0);
						$entity->setProperty($versionKey, $ver + 1);
						$replacedNotices[] = [$revType, $contextId, $newEpoch];
					}
					$this->entityManager->persist($entity);
				}
			}

			$this->entityManager->flush();
		});

		foreach ($replacedNotices as [$revType, $contextId, $newEpoch]) {
			$this->presence?->setContentReplaced($revType, $contextId, $newEpoch, 0, null);
		}
		$this->renderedFragmentCache?->invalidateTags([(new CacheTag(''))->object($blockId), CacheTag::legacyReusableBlock($blockId)]);

		return $detachedCount;
	}

	public function cloneBlock(ReusableBlock $source, int $targetSiteId, User $actor, ?string $newTitle = null): ReusableBlock
	{
		$title = $newTitle ?? ($source->getTitle().' (Copy)');
		$blocks = $source->getBlocksDraft() ?? $source->getBlocks() ?? ['main' => []];
		$mainNodes = is_array($blocks['main'] ?? null) ? $blocks['main'] : [];

		return $this->createFromSubtree(
			$title,
			$source->getKind(),
			$mainNodes,
			$targetSiteId,
			$actor,
			$source->getCategory(),
			is_string($source->getDescription()) ? $source->getDescription() : null,
			false,
		);
	}

	public function convertKind(ReusableBlock $block, string $targetKind, bool $detachFirst = false): ReusableBlock
	{
		$normalized = strtolower(trim($targetKind));
		if (!in_array($normalized, ReusableBlock::KINDS, true)) {
			throw new \InvalidArgumentException(sprintf('Unknown reusable block kind "%s".', $targetKind));
		}
		if ($block->getKind() === $normalized) {
			return $block;
		}

		$id = (int) ($block->getId() ?? 0);
		if (ReusableBlock::KIND_PATTERN === $normalized && $id > 0) {
			$existing = $this->usages->findByReusableBlockId($id);
			if ([] !== $existing) {
				if (!$detachFirst) {
					throw new \DomainException('Synced component is still in use and cannot be converted to a pattern without detaching.');
				}
				$this->detachAllUsages($block);
			}
		}

		$block->setKind($normalized);
		$this->entityManager->persist($block);
		$this->entityManager->flush();

		if ($id > 0) {
			$this->renderedFragmentCache?->invalidateTags([(new CacheTag(''))->object($id), CacheTag::legacyReusableBlock($id)]);
		}

		return $block;
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 *
	 * @return list<array<string,mixed>>
	 */
	private function normalizeMainNodes(array $nodes): array
	{
		if (1 === count($nodes) && RootContainerRule::isAllowedAtRoot((string) ($nodes[0]['type'] ?? ''))) {
			return $nodes;
		}

		$allContainers = true;
		foreach ($nodes as $n) {
			if (!RootContainerRule::isAllowedAtRoot((string) ($n['type'] ?? ''))) {
				$allContainers = false;
				break;
			}
		}
		if ($allContainers) {
			return $nodes;
		}

		return [[
			'id' => 'blk_'.bin2hex(random_bytes(6)),
			'type' => 'container',
			'content' => [],
			'style' => ['base' => ['layout' => 'block']],
			'element' => [],
			'children' => $nodes,
		]];
	}

	/**
	 * @param array<mixed> $nodes
	 *
	 * @return list<array<string,mixed>>
	 */
	private function replaceInNodeList(array $nodes, ReusableBlock $block, int $targetId, bool $isDraft, int &$count): array
	{
		$out = [];
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}
			if ('synced_component' === ($node['type'] ?? null) && (int) ($node['content']['componentId'] ?? 0) === $targetId) {
				++$count;
				foreach ($this->expandForDetach($block, $isDraft) as $expanded) {
					$out[] = $expanded;
				}
				continue;
			}
			if (is_array($node['children'] ?? null)) {
				$node['children'] = $this->replaceInNodeList($node['children'], $block, $targetId, $isDraft, $count);
			}
			$out[] = $node;
		}

		return $out;
	}

	private function loadContextEntity(string $contextType, int $contextId): ?DbObject
	{
		$class = match ($contextType) {
			'template' => Template::class,
			'reusable_block' => ReusableBlock::class,
			'shell' => Shell::class,
			'page' => Page::class,
			'customcontententry' => CustomContentEntry::class,
			default => DbObject::class,
		};

		$entity = $this->entityManager->find($class, $contextId);

		return $entity instanceof DbObject ? $entity : null;
	}

	/**
	 * @param array<mixed> $nodes
	 *
	 * @return list<array<string,mixed>>
	 */
	private function regenerateGeneratedIds(array $nodes): array
	{
		$out = [];
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}
			$id = (string) ($node['id'] ?? '');
			if ('' === $id || str_starts_with($id, 'blk_')) {
				$node['id'] = 'blk_'.bin2hex(random_bytes(6));
			}
			if (is_array($node['children'] ?? null)) {
				$node['children'] = $this->regenerateGeneratedIds($node['children']);
			}
			$out[] = $node;
		}

		return $out;
	}

	/**
	 * @param array<mixed> $value
	 *
	 * @return array<mixed>
	 */
	private function stripCssPreviewData(array $value): array
	{
		foreach ($value as $key => $item) {
			if ('customCssCompiled' === $key) {
				unset($value[$key]);
			} elseif (is_array($item)) {
				$value[$key] = $this->stripCssPreviewData($item);
			}
		}

		return $value;
	}

	private function slugify(string $title): string
	{
		$slug = mb_strtolower(trim($title));
		$slug = preg_replace('/[^a-z0-9]+/u', '-', $slug) ?? '';
		$slug = trim($slug, '-');

		return '' === $slug ? 'reusable-block' : substr($slug, 0, 120);
	}
}
