<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Render;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\HttpFoundation\Request;

/**
 * Read-only contextual state for block rendering.
 */
final readonly class BlockRenderContext
{
	/**
	 * @param array<string,list<array<string,mixed>>> $dynamicBlocks Per-object
	 *                                                               dynamic-block children keyed by dynamic-block id (for `dynamic` blocks)
	 * @param bool                                    $canEdit       whether the current user is logged in and authorised to
	 *                                                               edit the current page/template (independent of `?edit`),
	 *                                                               used to gate editor-only placeholder content
	 * @param mixed                                   $item          the query result row currently being rendered (per-result
	 *                                                               template rendering of `query` block children); null when
	 *                                                               no per-item context is active
	 * @param int                                     $queryDepth    how many `query` per-result loops we are inside —
	 *                                                               guards against nested `query` blocks multiplying
	 *                                                               per-row execution and rendering (query-in-query
	 *                                                               falls back to the block's legacy rendering)
	 */
	public function __construct(
		public bool $editorMode,
		public bool $canEdit = false,
		public ?Site $site = null,
		public ?DbObject $object = null,
		public ?Request $request = null,
		public array $dynamicBlocks = [],
		public mixed $item = null,
		public int $queryDepth = 0,
		public ?CustomCssCollector $customCssCollector = null,
		/** @var array<string,string> */
		public array $prefetchedEmbeds = [],
		public ?RenderCacheTagCollector $renderCacheTags = null,
		/** @var array<int,array<string,mixed>> */
		public array $prefetchedAssets = [],
		public bool $previewMode = false,
		public ?\DateTimeImmutable $previewAt = null,
		public bool $useDrafts = false,
		/** @var array<int, ?array{id:int,title:string,version:int,published:bool,nodes:list<array<string,mixed>>}> */
		public array $prefetchedSyncedComponents = [],
	) {
	}

	#[\NoDiscard]
	public function withEditorMode(bool $editorMode): self
	{
		return clone($this, ['editorMode' => $editorMode]);
	}

	#[\NoDiscard]
	public function withCollectors(?CustomCssCollector $customCssCollector, ?RenderCacheTagCollector $renderCacheTags): self
	{
		return clone($this, [
			'customCssCollector' => $customCssCollector,
			'renderCacheTags' => $renderCacheTags,
		]);
	}

	#[\NoDiscard]
	public function withUseDrafts(bool $useDrafts): self
	{
		return clone($this, ['useDrafts' => $useDrafts]);
	}

	/** @param array<int, ?array{id:int,title:string,version:int,published:bool,nodes:list<array<string,mixed>>}> $components */
	#[\NoDiscard]
	public function withPrefetchedSyncedComponents(array $components): self
	{
		return clone($this, ['prefetchedSyncedComponents' => $components]);
	}

	/** @param array<string,string> $embeds */
	#[\NoDiscard]
	public function withPrefetchedEmbeds(array $embeds): self
	{
		return clone($this, ['prefetchedEmbeds' => $embeds]);
	}

	/** @param array<int,array<string,mixed>> $assets */
	#[\NoDiscard]
	public function withPrefetchedAssets(array $assets): self
	{
		return clone($this, ['prefetchedAssets' => $assets]);
	}

	#[\NoDiscard]
	public function withRenderCacheTags(?RenderCacheTagCollector $tags): self
	{
		return clone($this, ['renderCacheTags' => $tags]);
	}

	/**
	 * Per-result rendering context for `query` block children: every descendant
	 * of the query block is re-rendered once per query result, with the result
	 * row available as `item` (and the row's field bindings resolved against it).
	 */
	#[\NoDiscard]
	public function withItem(mixed $item): self
	{
		return clone($this, ['item' => $item, 'queryDepth' => $this->queryDepth + 1]);
	}
}
