<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Render;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\CustomCssCompilerInterface;
use iikiti\CMS\Web\BlockEditor\Media\AssetRenderResolver;
use iikiti\CMS\Web\BlockEditor\Query\QueryDefinition;
use iikiti\CMS\Web\BlockEditor\Query\QueryExecutor;
use iikiti\CMS\Web\BlockEditor\Query\QueryFieldCatalog;
use iikiti\CMS\Web\BlockEditor\ResponsiveBreakpoints;
use iikiti\CMS\Web\BlockEditor\Reusable\SyncedComponentResolver;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\CMS\Web\BlockEditor\Schema\BlockSchemaRegistry;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableContext;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Environment;

/**
 * Renders a block tree (stored as JSON) into HTML.
 *
 * - A block's `.iikiti-block` classes and metadata are applied to its single
 *   rendered root element. A wrapper is emitted only for multi-root or text-only
 *   output, or when `BlockType::$childrenInWrapper` requires a semantic container.
 * - In editor mode (`BlockRenderContext::editorMode`) the block root also carries
 *   `data-block-*` attributes (id, type, content, style, bindings) so the Svelte
 *   editor can hydrate the DOM. Public output is stripped of this metadata by
 *   construction (the attributes are only emitted in editor mode).
 * - Block *content* is rendered from the block type's Twig template; containers
 *   render their children recursively into a `children_html` placeholder.
 * - `query` blocks execute their query and render their child list once per
 *   result item (per-result template), resolving each child's dynamic field
 *   bindings against the result row (available to templates as `item`).
 */
final class BlockRenderer
{
	/* Wrapper/fallback tag for block types that do not define one. */
	private const WRAPPER_TAG = 'div';

	/**
	 * Seeded editor-mode hint rendered as the default `main` region text block.
	 * It is instructional content: visible to editors (so they can replace it)
	 * but must never leak to public visitors, so {@see renderNode()} suppresses
	 * this exact block when not in editor mode.
	 */
	private const EDIT_HINT = '<p>Edit this page with <code>?edit</code>.</p>';

	/** Schema field types whose resolved binding values may be overlaid. */
	private const BINDABLE_FIELD_TYPES = ['text', 'textarea', 'richtext', 'url', 'media'];

	private const CSS_LENGTH_PROPERTIES = [
		'width', 'height', 'min-width', 'max-width', 'min-height', 'max-height', 'margin', 'padding', 'gap',
		'row-gap', 'column-gap', 'font-size', 'border-width', 'border-radius', 'top', 'right', 'bottom', 'left',
	];

	/** @var array<string,true> query block ids currently being rendered (cycle guard) */
	private array $activeQueryIds = [];
	/** @var array<int,true> synced component ids currently being expanded (cycle guard) */
	private array $activeSyncedComponentIds = [];
	private int $syncedDepth = 0;
	private readonly WidgetFragmentPlanner $fragmentPlanner;
	/** @var list<BlockChildGateInterface> */
	private readonly array $childGates;

	/**
	 * @param iterable<BlockChildGateInterface> $childGates
	 */
	public function __construct(
		private readonly BlockTypeRegistry $registry,
		private readonly Environment $twig,
		private readonly QueryExecutor $queryExecutor,
		private readonly QueryFieldCatalog $queryFields,
		private readonly CustomCssCompilerInterface $customCssCompiler,
		?WidgetFragmentPlanner $fragmentPlanner = null,
		private readonly ?AssetRenderResolver $assetRenderResolver = null,
		private readonly ?SyncedComponentResolver $syncedComponentResolver = null,
		private readonly ?RichTextSanitizer $richTextSanitizer = null,
		private readonly ?CacheTag $cacheTag = null,
		private readonly ?RequestCacheTagCollector $requestCacheTags = null,
		private readonly ?DynamicVariableResolver $dynamicVariables = null,
		private readonly ?BlockSchemaRegistry $blockSchemas = null,
		#[AutowireIterator('iikiti.cms.block_child_gate')]
		iterable $childGates = [],
		private readonly ?TokenStorageInterface $tokenStorage = null,
		private readonly ?MfaAuthenticationGate $mfaGate = null,
		private readonly ?PublishedContentContext $publishedContext = null,
	) {
		$this->childGates = is_array($childGates) ? array_values($childGates) : iterator_to_array($childGates, false);
		$this->fragmentPlanner = $fragmentPlanner ?? new WidgetFragmentPlanner($registry, random_bytes(32), $this->childGates);
	}

	/**
	 * @param list<array{kind:string,id:string,role:string,tree:list<array<string,mixed>>}> $roots
	 */
	public function planWidgetFragments(array $roots, BlockRenderContext $context, string $revision, int $budget): WidgetFragmentPlan
	{
		return $this->fragmentPlanner->plan($roots, $context, $revision, $budget);
	}

	/**
	 * @param list<array<string,mixed>> $tree Ordered list of block nodes
	 */
	/**
	 * Render a region's root tree. Only containers are valid at the root
	 * (RootContainerRule); invalid root nodes are skipped publicly so they never
	 * render outside a container. Editors still see them, and the save-time
	 * validation reports them.
	 *
	 * @param list<array<string,mixed>> $tree
	 */
	public function renderRegionTree(
		?array $tree,
		BlockRenderContext $context,
		?WidgetFragmentPlan $fragmentPlan = null,
		?string $rootPath = null,
		?string $fragmentTargetPath = null,
	): string {
		if (null === $tree || [] === $tree) {
			return '';
		}

		$rules = ['responsive' => [], 'customCss' => [], 'syncedExpansions' => 0];
		$nodes = [];
		foreach ($tree as $node) {
			$type = (string) ($node['type'] ?? '');
			if ($context->editorMode || RootContainerRule::isAllowedAtRoot($type)) {
				$nodes[] = $node;
			}
		}

		$context = $this->prefetchAssetsForNodes($nodes, $context);
		$this->warmDynamicVariables($nodes, $context);
		$html = $this->renderNodesWithRules($nodes, $context, $rules, $fragmentPlan, $rootPath ?? '', $fragmentTargetPath);

		return $html.$this->responsiveStylesheet($rules['responsive']).$this->customCssStylesheet($rules['customCss'], $context);
	}

	/**
	 * Render a nested (child) block list. No root rule applies here: containers
	 * may hold any block type.
	 *
	 * @param list<array<string,mixed>> $tree Ordered list of block nodes
	 */
	public function renderTree(
		?array $tree,
		BlockRenderContext $context,
		?WidgetFragmentPlan $fragmentPlan = null,
		?string $rootPath = null,
		?string $fragmentTargetPath = null,
	): string {
		if (null === $tree || [] === $tree) {
			return '';
		}

		$rules = ['responsive' => [], 'customCss' => [], 'syncedExpansions' => 0];
		$context = $this->prefetchAssetsForNodes($tree, $context);
		$this->warmDynamicVariables($tree, $context);

		$html = $this->renderNodesWithRules($tree, $context, $rules, $fragmentPlan, $rootPath ?? '', $fragmentTargetPath);

		return $html.$this->responsiveStylesheet($rules['responsive']).$this->customCssStylesheet($rules['customCss'], $context);
	}

	/**
	 * @param list<array<string,mixed>>                                                                                                                     $nodes
	 * @param array{responsive:array<string,array<string,array{width:int,declarations:array<string,string>}>>,customCss:list<string>,syncedExpansions?:int} $rules
	 */
	private function renderNodesWithRules(
		array $nodes,
		BlockRenderContext $context,
		array &$rules,
		?WidgetFragmentPlan $fragmentPlan = null,
		string $parentPath = '',
		?string $fragmentTargetPath = null,
	): string {
		$html = '';
		foreach ($nodes as $index => $node) {
			$path = '' === $parentPath ? (string) $index : WidgetFragmentPlan::childPath($parentPath, $index);
			$html .= $this->renderNodeWithRules($node, $context, $rules, $fragmentPlan, $path, $fragmentTargetPath);
		}

		return $html;
	}

	/**
	 * @param array<string,mixed> $node
	 */
	public function renderNode(array $node, BlockRenderContext $context): string
	{
		$rules = ['responsive' => [], 'customCss' => [], 'syncedExpansions' => 0];
		$context = $this->prefetchAssetsForNodes([$node], $context);
		$this->warmDynamicVariables([$node], $context);

		$html = $this->renderNodeWithRules($node, $context, $rules);

		return $html.$this->responsiveStylesheet($rules['responsive']).$this->customCssStylesheet($rules['customCss'], $context);
	}

	/** @param array<string,mixed> $node */
	public function renderWidgetFragment(array $node, BlockRenderContext $context, WidgetFragmentPlan $fragmentPlan, string $path): string
	{
		if (null === $fragmentPlan->descriptorAtPath($path)) {
			return '';
		}

		$rules = ['responsive' => [], 'customCss' => [], 'syncedExpansions' => 0];
		$context = $this->prefetchAssetsForNodes([$node], $context);
		$this->warmDynamicVariables([$node], $context);
		$html = $this->renderNodeWithRules($node, $context, $rules, $fragmentPlan, $path, $path);

		return $html.$this->responsiveStylesheet($rules['responsive']).$this->customCssStylesheet($rules['customCss'], $context);
	}

	/**
	 * @param array<string,mixed>                                                                                                                           $node
	 * @param array{responsive:array<string,array<string,array{width:int,declarations:array<string,string>}>>,customCss:list<string>,syncedExpansions?:int} $rules
	 */
	private function renderNodeWithRules(
		array $node,
		BlockRenderContext $context,
		array &$rules,
		?WidgetFragmentPlan $fragmentPlan = null,
		string $path = '',
		?string $fragmentTargetPath = null,
	): string {
		$descriptor = null !== $fragmentPlan ? $fragmentPlan->descriptorAtPath($path) : null;
		if (null !== $descriptor && $path !== $fragmentTargetPath) {
			return '<template data-iikiti-widget-slot="'.htmlspecialchars($descriptor['slot'], ENT_QUOTES).'"></template>';
		}

		$type = (string) ($node['type'] ?? '');
		$blockType = $this->registry->get($type);

		// Unknown block type: render a safe placeholder but still emit metadata so
		// the editor recognises the node.
		if (null === $blockType) {
			return $this->wrap($this->placeholder($type), $node, $context, null, [], $rules);
		}

		$content = is_array($node['content'] ?? null) ? $node['content'] : [];
		$children = $node['children'] ?? [];

		// The seeded "Edit this page with ?edit" hint is instructional content for
		// editors only; suppress it from visitors who cannot edit (so it only
		// appears to logged-in editors, with or without `?edit`).
		if (!$context->canEdit && 'text' === $type && ($content['content'] ?? '') === self::EDIT_HINT) {
			return '';
		}

		// `dynamic` blocks source their children from the object's per-object
		// dynamic block storage (keyed by the block id) rather than the template tree.
		if (($node['type'] ?? '') === 'dynamic') {
			$dynamicId = (string) ($node['id'] ?? '');
			$dynamicChildren = $context->dynamicBlocks[$dynamicId] ?? $children;
			$children = is_array($dynamicChildren) ? $dynamicChildren : [];
		}

		$childNodes = is_array($children) ? array_values(array_filter($children, 'is_array')) : [];

		// `query` blocks act as per-result templates. Nested queries (inside another
		// query's row loop) fall back to the legacy rendering to bound the work.
		$extraVars = [];
		if ('query' === $type && $blockType->acceptsChildren && [] !== $childNodes && 0 === $context->queryDepth) {
			if (null !== $context->site && null !== $context->site->getId()) {
				$rawSource = is_string($node['props']['source'] ?? null) ? $node['props']['source'] : 'objects';
				$listingTag = ($this->cacheTag ?? new CacheTag(''))->listing($context->site->getId(), $rawSource);
				$context->renderCacheTags?->add($listingTag);
				$this->requestCacheTags?->add($listingTag);
			}
			$extraVars = $this->queryRowVars($node, $content, $childNodes, $context, $rules, $fragmentPlan, $path, $fragmentTargetPath);
		} elseif ('synced_component' === $type) {
			$extraVars = $this->syncedComponentVars($content, $context, $rules);
		}

		// Per-item dynamic bindings: overlay resolved row values onto the block's
		// static content before the template renders it (null = keep static).
		if (null !== $context->item) {
			$content = $this->resolveBindings($node, $content, $context->item, $blockType);
		}

		if ('text' === $type && is_string($content['content'] ?? null)) {
			$content['content'] = ($this->richTextSanitizer ?? new RichTextSanitizer())->sanitize($content['content']);
		}

		if (!$context->editorMode && null !== $this->dynamicVariables) {
			$content = $this->resolveDynamicVariablesInContent($content, $blockType, $context);
		}

		$renderChildren = $blockType->acceptsChildren && [] !== $childNodes && [] === $extraVars;
		if (!$context->editorMode) {
			$matchedGate = false;
			$allAllowed = true;
			foreach ($this->childGates as $gate) {
				if (!$gate->supports($type)) {
					continue;
				}
				$matchedGate = true;
				if (!$gate->allowsChildren($node, $content, $context)) {
					$allAllowed = false;
					$renderChildren = false;
					break;
				}
			}
			if ($matchedGate) {
				$extraVars['gate_allowed'] = $allAllowed;
			}
		}

		$childrenHtml = $renderChildren ?
			$this->renderNodesWithRules($childNodes, $context, $rules, $fragmentPlan, $path, $fragmentTargetPath) :
			'';

		$inner = $this->renderTemplate($blockType, $node, $content, $childrenHtml, $context, $extraVars);

		return $this->wrap($inner, $node, $context, $blockType, $content, $rules);
	}

	/**
	 * Execute a query block and render its stored child list once per result row.
	 *
	 * - A failing query degrades to the empty state instead of failing the page.
	 * - A block that is already being rendered (self-referencing tree data) is
	 *   rendered as a placeholder instead of recursing.
	 * - In editor mode the child template is always emitted (even with zero rows)
	 *   so an editor draft saved while the query is empty keeps its children.
	 *
	 * @param array<string,mixed>                                                                                                                           $node
	 * @param array<string,mixed>                                                                                                                           $content
	 * @param list<array<string,mixed>>                                                                                                                     $children
	 * @param array{responsive:array<string,array<string,array{width:int,declarations:array<string,string>}>>,customCss:list<string>,syncedExpansions?:int} $rules
	 *
	 * @return array<string,mixed> template variables (`items`, `children_items`, `children_template`)
	 */
	private function queryRowVars(
		array $node,
		array $content,
		array $children,
		BlockRenderContext $context,
		array &$rules,
		?WidgetFragmentPlan $fragmentPlan,
		string $path,
		?string $fragmentTargetPath,
	): array {
		$blockId = (string) ($node['id'] ?? '');
		if ('' !== $blockId && isset($this->activeQueryIds[$blockId])) {
			return ['items' => [], 'children_items' => [], 'query_error' => 'Self-referencing query block.'];
		}

		try {
			$items = $this->queryExecutor->execute(QueryDefinition::fromArray($content), $this->siteIdFor($context));
		} catch (\Throwable) {
			$items = [];
		}

		$childrenItems = [];
		if ('' !== $blockId) {
			$this->activeQueryIds[$blockId] = true;
		}
		try {
			foreach ($items as $item) {
				$childrenItems[] = $this->renderNodesWithRules($children, $context->withItem($item), $rules, $fragmentPlan, $path, $fragmentTargetPath);
			}
		} finally {
			if ('' !== $blockId) {
				unset($this->activeQueryIds[$blockId]);
			}
		}

		$vars = ['items' => $items, 'children_items' => $childrenItems];
		if ($context->editorMode) {
			$vars['children_template'] = $this->renderNodesWithRules($children, $context, $rules, $fragmentPlan, $path, $fragmentTargetPath);
		}

		return $vars;
	}

	/**
	 * Expands a `synced_component` leaf block using prefetched component nodes.
	 * Inner nodes render with `editorMode: false` so editor DOM hydration never
	 * absorbs internal component blocks into the host page's tree.
	 *
	 * @param array<string,mixed>                                                                                                                           $content
	 * @param array{responsive:array<string,array<string,array{width:int,declarations:array<string,string>}>>,customCss:list<string>,syncedExpansions?:int} $rules
	 *
	 * @return array<string,mixed>
	 */
	private function syncedComponentVars(array $content, BlockRenderContext $context, array &$rules): array
	{
		$rawId = $content['componentId'] ?? null;
		$componentId = is_numeric($rawId) ? (int) $rawId : 0;
		if ($componentId <= 0) {
			return ['synced_html' => '', 'synced_component' => null];
		}

		$entry = $context->prefetchedSyncedComponents[$componentId] ?? null;
		if (!is_array($entry)) {
			return ['synced_html' => '', 'synced_component' => null];
		}

		$expansions = $rules['syncedExpansions'] ?? 0;
		if (isset($this->activeSyncedComponentIds[$componentId]) ||
			$this->syncedDepth >= SyncedComponentResolver::MAX_DEPTH ||
			$expansions >= SyncedComponentResolver::MAX_TOTAL_EXPANSIONS
		) {
			return ['synced_html' => '', 'synced_component' => null];
		}

		$objectTag = ($this->cacheTag ?? new CacheTag(''))->object($componentId);
		$context->renderCacheTags?->add($objectTag);
		$this->requestCacheTags?->add($objectTag);

		$this->activeSyncedComponentIds[$componentId] = true;
		$rules['syncedExpansions'] = $expansions + 1;
		++$this->syncedDepth;
		try {
			$innerContext = $context->
				withEditorMode(false)->
				withUseDrafts($context->editorMode || $context->useDrafts);
			$syncedHtml = $this->renderNodesWithRules($entry['nodes'], $innerContext, $rules);
		} finally {
			--$this->syncedDepth;
			unset($this->activeSyncedComponentIds[$componentId]);
		}

		return [
			'synced_html' => $syncedHtml,
			'synced_component' => [
				'id' => $entry['id'],
				'title' => $entry['title'],
			],
		];
	}

	/**
	 * CSS class naming one block, derived from its node id. Ids made only of safe
	 * characters are used as-is; any other id gets a short hash of the original
	 * so distinct ids stay distinct after sanitizing.
	 */
	public static function blockIdClass(string $blockId): string
	{
		$safe = preg_replace('/[^a-z0-9_-]/i', '-', $blockId);
		if ($safe !== $blockId) {
			$safe .= '-'.substr(hash('sha256', $blockId), 0, 8);
		}

		return 'iikiti-block-id--'.$safe;
	}

	/**
	 * @param array<string,mixed>                                                                                                                           $node
	 * @param array{responsive:array<string,array<string,array{width:int,declarations:array<string,string>}>>,customCss:list<string>,syncedExpansions?:int} $rules
	 */
	private function wrap(string $inner, array $node, BlockRenderContext $context, ?BlockType $blockType, mixed $content, array &$rules): string
	{
		$type = (string) ($node['type'] ?? '');
		$sanitizedType = preg_replace('/[^a-z0-9_-]/i', '-', $type);
		$element = is_array($node['element'] ?? null) ? $node['element'] : [];
		$class = 'iikiti-block iikiti-block--'.$sanitizedType;

		// Per-block class so styles can target one specific block. Built from the
		// node id; a hash suffix is added only when sanitizing changed the id, so
		// two distinct ids can never collapse onto the same class.
		$blockId = (string) ($node['id'] ?? '');
		if ('' !== $blockId) {
			$class .= ' '.self::blockIdClass($blockId);
		}

		$extraClass = is_string($element['cssClass'] ?? null) ? trim($element['cssClass']) : '';
		if ('' !== $extraClass) {
			$class .= ' '.$extraClass;
		}

		$html = ' class="'.htmlspecialchars($class, ENT_QUOTES).'"';
		$hasResponsiveStyle = $this->hasResponsiveStyles($node, $blockType, $type);
		$style = $this->styleForOutput(is_array($node['style'] ?? null) ? $node['style'] : [], $blockType, $type, $hasResponsiveStyle);
		if ('' !== $style && !in_array($type, ['container', 'query', 'image'], true)) {
			$html .= ' style="'.htmlspecialchars($style, ENT_QUOTES).'"';
		}

		$elementId = is_string($element['id'] ?? null) ? trim($element['id']) : '';
		if ('' !== $elementId) {
			$html .= ' id="'.htmlspecialchars($elementId, ENT_QUOTES).'"';
		}

		$html .= $this->renderElementAttributes($element, $blockType);
		$html .= $this->renderWrapperContentAttributes($blockType, $content);
		if (!$context->editorMode && null !== $this->blockSchemas && $this->blockSchemas->hasContributors()) {
			foreach ($this->blockSchemas->resolveMicrodataAttributes($node, $context->site, $context->object) as $attrName => $attrVal) {
				$html .= '' === $attrVal ?
					' '.$attrName :
					' '.$attrName.'="'.htmlspecialchars($attrVal, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"';
			}
		}
		if ('icon' === $type && is_string($content['name'] ?? null)) {
			$html .= ' data-block-icon="'.htmlspecialchars($content['name'], ENT_QUOTES).'"';
		}

		if (true === $blockType?->childrenInWrapper) {
			$html .= ' data-block-children';
		}

		if ($context->editorMode) {
			$html .= ' data-block-id="'.htmlspecialchars((string) ($node['id'] ?? ''), ENT_QUOTES).'"';
			$html .= ' data-block-type="'.htmlspecialchars($type, ENT_QUOTES).'"';
			$contentJson = $this->safeJson($node['content'] ?? null);
			$editorStyle = $node['style'] ?? null;
			if (is_array($editorStyle)) {
				foreach ($editorStyle as &$layer) {
					if (is_array($layer)) {
						unset($layer['customCssCompiled']);
					}
				}
				unset($layer);
			}
			$styleJson = $this->safeJson($editorStyle);
			$elementJson = $this->safeJson($node['element'] ?? null);
			$bindingsJson = $this->safeJson($node['bindings'] ?? null);
			$html .= ' data-block-content="'.$contentJson.'"';
			$html .= ' data-block-style="'.$styleJson.'"';
			$html .= ' data-block-element="'.$elementJson.'"';
			$html .= ' data-block-bindings="'.$bindingsJson.'"';
		}

		$tag = $blockType->wrapperTag ?? self::WRAPPER_TAG;
		if (1 !== preg_match('/^[a-z][a-z0-9-]*$/i', $tag)) {
			$tag = self::WRAPPER_TAG;
		}

		$this->collectResponsiveStyles($node, $blockType, $type, $rules['responsive']);
		$this->collectCustomCss($node, $type, $context, $rules['customCss']);

		if (true !== $blockType?->childrenInWrapper && null !== ($startTag = $this->singleRootStartTag($inner))) {
			return $this->decorateRootElement($inner, $startTag, $html);
		}

		return '<'.$tag.$html.'>'.$inner.'</'.$tag.'>';
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 */
	private function warmDynamicVariables(array $nodes, BlockRenderContext $context): void
	{
		if ($context->editorMode || null === $this->dynamicVariables) {
			return;
		}
		$allNodes = $nodes;
		foreach ($context->dynamicBlocks as $dynamicChildren) {
			foreach ($dynamicChildren as $child) {
				$allNodes[] = $child;
			}
		}
		foreach ($context->prefetchedSyncedComponents as $component) {
			if (null !== $component) {
				foreach ($component['nodes'] as $componentNode) {
					$allNodes[] = $componentNode;
				}
			}
		}
		$dynCtx = $this->buildDynamicVariableContext($context);
		$this->dynamicVariables->warmForTree(
			$allNodes,
			$context->site,
			$dynCtx,
			$context->renderCacheTags,
			$this->requestCacheTags,
		);
	}

	/**
	 * @param array<string,mixed> $content
	 *
	 * @return array<string,mixed>
	 */
	private function resolveDynamicVariablesInContent(array $content, BlockType $blockType, BlockRenderContext $context): array
	{
		if (null === $this->dynamicVariables) {
			return $content;
		}
		$dynCtx = null;
		foreach ($blockType->contentFields as $field) {
			$key = is_string($field['key'] ?? null) ? $field['key'] : '';
			$fieldType = is_string($field['type'] ?? null) ? $field['type'] : '';
			if ('' === $key || !is_string($content[$key] ?? null)) {
				continue;
			}
			$rawValue = $content[$key];
			if (!str_contains($rawValue, '{{') && !str_contains($rawValue, '<iikiti-token')) {
				continue;
			}
			$dynCtx ??= $this->buildDynamicVariableContext($context);
			if ('richtext' === $fieldType) {
				$content[$key] = $this->dynamicVariables->resolveText($rawValue, $context->site, allowHtml: true, editorMode: false, context: $dynCtx, renderCacheTags: $context->renderCacheTags, requestCacheTags: $this->requestCacheTags);
			} elseif ('url' === $fieldType) {
				$content[$key] = $this->dynamicVariables->resolveUrl($rawValue, $context->site, context: $dynCtx, renderCacheTags: $context->renderCacheTags, requestCacheTags: $this->requestCacheTags);
			} elseif (in_array($fieldType, ['text', 'textarea'], true)) {
				$content[$key] = $this->dynamicVariables->resolveText($rawValue, $context->site, allowHtml: false, editorMode: false, context: $dynCtx, renderCacheTags: $context->renderCacheTags, requestCacheTags: $this->requestCacheTags);
			}
		}

		return $content;
	}

	private function buildDynamicVariableContext(BlockRenderContext $context): DynamicVariableContext
	{
		$user = null;
		// Short-circuit on null token so anonymous requests never touch the session.
		if (null !== $this->tokenStorage) {
			$token = $this->tokenStorage->getToken();
			if (null !== $token) {
				$candidate = $token->getUser();
				if ($candidate instanceof User && (null === $this->mfaGate || $this->mfaGate->allowsFullyAuthenticatedUser())) {
					$user = $candidate;
				}
			}
		}

		$now = $context->previewAt ?? $this->publishedContext?->getAsOf();
		$locale = $context->request?->getLocale();
		if (null === $locale || '' === $locale) {
			$locale = $context->site?->getDefaultLocale()?->getTag();
		}

		return new DynamicVariableContext(
			site: $context->site,
			object: $context->object,
			item: $context->item,
			user: $user,
			now: $now,
			publishScope: $this->publishedContext?->getMode(),
			locale: $locale,
			deliveryMode: false,
			editorMode: $context->editorMode,
			preserveUserTokens: false,
		);
	}

	/**
	 * Return the opening tag range only when the rendered content has exactly
	 * one top-level element. Text-only and multi-root templates still need a block
	 * wrapper to carry editor metadata and element-level styles.
	 *
	 * @return array{offset:int,length:int}|null
	 */
	private function singleRootStartTag(string $html): ?array
	{
		preg_match_all('/<!--[\\s\\S]*?-->|<\\/?[a-z][a-z0-9:-]*(?:\\s[^<>]*?)?\\s*\\/?>|[^<]+|</i', $html, $matches, PREG_OFFSET_CAPTURE);
		$stack = [];
		$root = null;
		$rootClosed = false;
		$voidTags = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

		foreach ($matches[0] as [$token, $offset]) {
			if (str_starts_with($token, '<!--')) {
				continue;
			}
			if (!str_starts_with($token, '<') || '<' === $token) {
				if ([] === $stack && '' !== trim($token)) {
					return null;
				}
				continue;
			}

			if (1 !== preg_match('/^<(\\/?)([a-z][a-z0-9:-]*)\\b([^>]*)>$/i', $token, $tagMatch)) {
				return null;
			}
			$closing = '/' === $tagMatch[1];
			$name = strtolower($tagMatch[2]);
			if ($closing) {
				if ([] === $stack || array_pop($stack) !== $name) {
					return null;
				}
				if ([] === $stack) {
					$rootClosed = true;
				}
				continue;
			}

			if ($rootClosed) {
				return null;
			}
			if (null === $root) {
				$root = ['offset' => $offset, 'length' => strlen($token)];
			} elseif ([] === $stack) {
				return null;
			}

			if (!str_ends_with(rtrim($tagMatch[3]), '/') && !in_array($name, $voidTags, true)) {
				$stack[] = $name;
			} elseif ([] === $stack) {
				$rootClosed = true;
			}
		}

		return null !== $root && $rootClosed && [] === $stack ? $root : null;
	}

	/** @param array{offset:int,length:int} $startTag */
	private function decorateRootElement(string $html, array $startTag, string $attributes): string
	{
		$openingTag = substr($html, $startTag['offset'], $startTag['length']);
		preg_match('/^<([a-z][a-z0-9:-]*)/i', $openingTag, $tagMatch);
		$tag = $tagMatch[1] ?? '';
		$existingAttributes = substr($openingTag, strlen($tag) + 1, -1);
		$mergedAttributes = $this->mergeRootAttributes($existingAttributes, $attributes);
		$replacement = '<'.$tag.$mergedAttributes.(str_ends_with(rtrim($existingAttributes), '/') ? '/>' : '>');

		return substr_replace($html, $replacement, $startTag['offset'], $startTag['length']);
	}

	private function mergeRootAttributes(string $existing, string $incoming): string
	{
		$attributes = [];
		foreach ([$existing, $incoming] as $source) {
			preg_match_all('/([a-zA-Z_:][a-zA-Z0-9:._-]*)(?:\\s*=\\s*"([^"]*)")?/', $source, $matches, PREG_SET_ORDER);
			foreach ($matches as $match) {
				$name = $match[1];
				$key = strtolower($name);
				$value = $match[2] ?? null;
				if (isset($attributes[$key]) && in_array($key, ['class', 'style'], true)) {
					$separator = 'class' === $key ? ' ' : ';';
					$attributes[$key] = [$name, trim((string) $value.$separator.(string) $attributes[$key][1], ' ;')];
				} else {
					$attributes[$key] = [$name, $value];
				}
			}
		}

		$out = '';
		foreach ($attributes as [$name, $value]) {
			$out .= null === $value ? ' '.$name : ' '.$name.'="'.$value.'"';
		}

		return $out;
	}

	private function renderWrapperContentAttributes(?BlockType $blockType, mixed $content): string
	{
		if (null === $blockType || !is_array($content)) {
			return '';
		}
		$out = '';
		foreach ($blockType->contentFields as $field) {
			if (($field['wrapperAttribute'] ?? false) !== true) {
				continue;
			}
			$key = is_string($field['key'] ?? null) ? $field['key'] : '';
			if ('' === $key || !$this->isSafeAttributeName($key)) {
				continue;
			}
			$value = $content[$key] ?? $field['default'] ?? null;
			if ('method' === strtolower($key)) {
				$value = is_string($value) ? strtolower(trim($value)) : '';
				if (!in_array($value, ['get', 'post'], true)) {
					$value = 'post';
				}
			} elseif ('action' === strtolower($key)) {
				if (!is_string($value) && !is_int($value) && !is_float($value)) {
					continue;
				}
				$value = trim((string) $value);
				if ('' === $value || !$this->isSafeFormAction($value)) {
					continue;
				}
			} else {
				if (!is_string($value) && !is_int($value) && !is_float($value)) {
					continue;
				}
				$value = (string) $value;
			}
			$out .= ' '.$key.'="'.htmlspecialchars($value, ENT_QUOTES).'"';
		}

		return $out;
	}

	private function isSafeFormAction(string $action): bool
	{
		if (1 === preg_match('/[\x00-\x1F\x7F]/', $action)) {
			return false;
		}
		if (1 === preg_match('/^([a-z][a-z0-9+.-]*):/i', $action, $match)) {
			return in_array(strtolower($match[1]), ['http', 'https'], true);
		}

		return true;
	}

	/**
	 * Render the user-editable arbitrary HTML attributes onto the block wrapper.
	 * Applies an allowlist/deny-list to prevent attribute-injection XSS: attribute
	 * names must be valid, `on*` event handlers and `style` are rejected, and
	 * `javascript:`/`data:` URL schemes are stripped from values.
	 *
	 * @param array<string,mixed> $element
	 */
	private function renderElementAttributes(array $element, ?BlockType $blockType = null): string
	{
		$attributes = $element['attributes'] ?? null;
		if (!is_array($attributes)) {
			return '';
		}
		$excludedNames = [];
		foreach ($blockType->contentFields ?? [] as $field) {
			if (($field['wrapperAttribute'] ?? false) === true && is_string($field['key'] ?? null)) {
				$excludedNames[] = strtolower($field['key']);
			}
		}

		$out = '';
		foreach ($attributes as $attribute) {
			if (!is_array($attribute)) {
				continue;
			}
			$name = (string) ($attribute['name'] ?? '');
			$value = (string) ($attribute['value'] ?? '');
			if (in_array(strtolower($name), $excludedNames, true) || '' === $name || !$this->isSafeAttributeName($name) || !$this->isSafeAttributeValue($value)) {
				continue;
			}
			$out .= ' '.$name.'="'.htmlspecialchars($value, ENT_QUOTES).'"';
		}

		return $out;
	}

	private function isSafeAttributeName(string $name): bool
	{
		if (1 !== preg_match('/^[a-z][a-z0-9:_-]*$/i', $name)) {
			return false;
		}

		if (str_starts_with(strtolower($name), 'on')) {
			return false;
		}

		return 'style' !== strtolower($name);
	}

	private function isSafeAttributeValue(string $value): bool
	{
		$cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($value));
		$trimmed = strtolower(is_string($cleaned) ? $cleaned : trim($value));

		return !str_starts_with($trimmed, 'javascript:') &&
			!str_starts_with($trimmed, 'data:') &&
			!str_starts_with($trimmed, 'vbscript:');
	}

	/**
	 * @param array<string,mixed> $node
	 * @param array<string,mixed> $content
	 * @param array<string,mixed> $extraVars Additional template variables (e.g.
	 *                                       `items`/`children_items` for query blocks)
	 */
	private function renderTemplate(
		BlockType $blockType,
		array $node,
		array $content,
		string $childrenHtml,
		BlockRenderContext $context,
		array $extraVars = [],
	): string {
		if (null === $blockType->renderTemplate) {
			return $this->placeholder($blockType->type);
		}

		try {
			return $this->twig->render($blockType->renderTemplate, [
				'block' => $node,
				'content' => $content,
				'style' => $this->styleForOutput(
					is_array($node['style'] ?? null) ? $node['style'] : [],
					$blockType,
					$blockType->type,
					$this->hasResponsiveStyles($node, $blockType, $blockType->type),
				),
				'children_html' => $childrenHtml,
				'editor_mode' => $context->editorMode,
				'site' => $context->site,
				'object' => $context->object,
				// The query result row currently being rendered (per-result
				// template rendering); null outside a `query` child context.
				'item' => $context->item,
				'iikiti_prefetched_embeds' => $context->prefetchedEmbeds,
				'iikiti_prefetched_assets' => $context->prefetchedAssets,
				'render_cache' => $context->renderCacheTags ?? new RenderCacheTagCollector(),
			] + $extraVars);
		} catch (\Throwable $e) {
			return $this->placeholder($blockType->type, $e->getMessage());
		}
	}

	/**
	 * Overlay resolved dynamic bindings onto the block's static content. Keys
	 * must already exist in the content map (they come from the block type's
	 * schema). Bound values cannot inject markup. Mixed-language spans are
	 * generated from validated locale tags and escaped text only.
	 *
	 * @param array<string,mixed> $node
	 * @param array<string,mixed> $content
	 *
	 * @return array<string,mixed>
	 */
	private function resolveBindings(array $node, array $content, mixed $item, BlockType $blockType): array
	{
		$bindings = is_array($node['bindings'] ?? null) ? $node['bindings'] : [];
		if ([] === $bindings) {
			return $content;
		}

		// Only text-like schema fields are bind targets. Select/number fields are
		// never overlaid: a row value must not reach a markup-position context such
		// as the heading level interpolated into the tag name.
		$bindable = [];
		foreach ($blockType->contentFields as $field) {
			if (in_array($field['type'] ?? '', self::BINDABLE_FIELD_TYPES, true)) {
				$bindable[(string) ($field['key'] ?? '')] = true;
			}
		}

		foreach ($bindings as $fieldKey => $spec) {
			$key = is_string($fieldKey) ? $fieldKey : '';
			if ('' === $key || !isset($bindable[$key]) || !is_string($spec)) {
				continue;
			}
			$localized = $this->queryFields->resolveLocalized($item, $spec);
			if (null !== $localized) {
				if (is_array($localized->value)) {
					$content[$key] = $localized->value;
				} elseif (is_string($localized->value) && null !== $localized->locale) {
					$content[$key] = [[
						'text' => $localized->value,
						'locale' => $localized->locale->getTag(),
					]];
				} else {
					$content[$key] = $localized->value;
				}
				continue;
			}

			$value = $this->queryFields->resolve($item, $spec);
			if (null !== $value) {
				$content[$key] = strip_tags($value);
			}
		}

		return $content;
	}

	/**
	 * Batch-prefetches all DAM assets referenced by the block tree (and any
	 * dynamic-region child trees in the render context) in 2 queries before
	 * Twig templates run, avoiding N+1 lookups.
	 *
	 * @param array<mixed> $nodes
	 */
	private function prefetchAssetsForNodes(array $nodes, BlockRenderContext $context): BlockRenderContext
	{
		if (null !== $this->syncedComponentResolver) {
			$context = $this->syncedComponentResolver->prefetchForNodes($nodes, $context);
		}

		if (null === $this->assetRenderResolver) {
			return $context;
		}

		$assetIds = AssetRenderResolver::collectAssetIds($nodes);
		foreach ($context->dynamicBlocks as $dynamicNodes) {
			foreach (AssetRenderResolver::collectAssetIds($dynamicNodes) as $id) {
				$assetIds[] = $id;
			}
		}
		foreach (SyncedComponentResolver::allPrefetchedNodes($context->prefetchedSyncedComponents) as $syncedNode) {
			foreach (AssetRenderResolver::collectAssetIds([$syncedNode]) as $id) {
				$assetIds[] = $id;
			}
		}

		$missingIds = [];
		foreach (array_values(array_unique($assetIds)) as $id) {
			if (!array_key_exists($id, $context->prefetchedAssets)) {
				$missingIds[] = $id;
			}
		}
		if ([] === $missingIds) {
			return $context;
		}

		$site = $this->siteFor($context);
		if (null === $site) {
			return $context;
		}

		$loaded = $this->assetRenderResolver->prefetchForSite(
			$missingIds,
			$site,
			$context->editorMode || $context->canEdit,
		);
		if ([] === $loaded) {
			return $context;
		}

		return $context->withPrefetchedAssets($context->prefetchedAssets + $loaded);
	}

	private function siteFor(BlockRenderContext $context): ?Site
	{
		$site = $context->site;
		if (null === $site) {
			try {
				if (SiteRegistry::hasCurrent()) {
					$site = SiteRegistry::getCurrent();
				}
			} catch (\Throwable) {
				return null; // no site scope active
			}
		}

		return $site;
	}

	/**
	 * Site scope for query execution: the render context's site, falling back to
	 * the current request's site (mirrors BlockTwigExtension::query()). Outside
	 * a site-scoped request (e.g. plain unit rendering) queries run unscoped.
	 */
	private function siteIdFor(BlockRenderContext $context): ?int
	{
		$site = $this->siteFor($context);

		return null !== $site ? (int) $site->getId() : null;
	}

	private function placeholder(string $type, ?string $error = null): string
	{
		$msg = null !== $error && '' !== $error ?
			sprintf('Block of type "%s" failed to render: %s', $type, $error) :
			sprintf('Block of type "%s" has no renderer.', $type);

		return '<em class="iikiti-block--placeholder">'.htmlspecialchars($msg, ENT_QUOTES).'</em>';
	}

	private function safeJson(mixed $value): string
	{
		$encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		return htmlspecialchars((string) $encoded, ENT_QUOTES);
	}

	/** @param array<string,mixed> $style */
	private function styleForOutput(array $style, ?BlockType $blockType, string $type, bool $responsive = false): string
	{
		if ($responsive) {
			return '';
		}
		$declarations = $this->styleDeclarations($style['base'] ?? [], $blockType, $type);
		$pairs = [];
		foreach ($declarations as $property => $value) {
			$pairs[] = $property.':'.$value.';';
		}

		return implode('', $pairs);
	}

	/**
	 * @param array<string,mixed>                                                            $node
	 * @param array<string,array<string,array{width:int,declarations:array<string,string>}>> $rules
	 */
	private function collectResponsiveStyles(array $node, ?BlockType $blockType, string $type, array &$rules): void
	{
		$blockId = $node['id'] ?? null;
		$style = $node['style'] ?? null;
		if (!is_string($blockId) || '' === $blockId || !is_array($style)) {
			return;
		}

		$blockClass = self::blockIdClass($blockId);
		$blockSelector = '.'.$blockClass.'.'.$blockClass;
		$selector = match ($type) {
			'container', 'query', 'icon' => $blockSelector,
			'image' => ':is('.$blockSelector.' .iikiti-image, '.$blockSelector.'.iikiti-image)',
			default => $blockSelector,
		};

		$responsiveLayers = [];
		foreach (ResponsiveBreakpoints::WIDTHS as $breakpoint => $width) {
			$declarations = $this->styleDeclarations($style[$breakpoint] ?? [], $blockType, $type);
			if ([] !== $declarations) {
				$responsiveLayers[$breakpoint] = ['width' => $width, 'declarations' => $declarations];
			}
		}
		if ([] === $responsiveLayers) {
			return;
		}
		$baseDeclarations = $this->styleDeclarations($style['base'] ?? [], $blockType, $type);
		if ([] !== $baseDeclarations) {
			$rules[$selector]['base'] = ['width' => 0, 'declarations' => $baseDeclarations];
		}
		$rules[$selector] = array_replace($rules[$selector] ?? [], $responsiveLayers);
	}

	/** @param array<string,mixed> $node */
	private function hasResponsiveStyles(array $node, ?BlockType $blockType, string $type): bool
	{
		$blockId = $node['id'] ?? null;
		$style = $node['style'] ?? null;
		if (!is_string($blockId) || '' === $blockId || !is_array($style)) {
			return false;
		}
		foreach (ResponsiveBreakpoints::WIDTHS as $breakpoint => $width) {
			if ([] !== $this->styleDeclarations($style[$breakpoint] ?? [], $blockType, $type)) {
				return true;
			}
		}

		return false;
	}

	/** @param array<string,array<string,array{width:int,declarations:array<string,string>}>> $rules */
	private function responsiveStylesheet(array $rules): string
	{
		$css = '';
		foreach ($rules as $selector => $breakpoints) {
			foreach ($breakpoints as $breakpoint => $rule) {
				$declarations = [];
				foreach ($rule['declarations'] as $property => $value) {
					$declarations[] = $property.':'.$value;
				}
				$blockRule = $selector.'{'.implode(';', $declarations).'}';
				$css .= 'base' === $breakpoint ? $blockRule : '@media (min-width:'.$rule['width'].'px){'.$blockRule.'}';
			}
		}

		$safeCss = str_ireplace('</style', '\\3C /style', $css);

		return '' === $safeCss ? '' : '<style data-iikiti-responsive-styles>'.$safeCss.'</style>';
	}

	/**
	 * @param array<string,mixed> $node
	 * @param list<string>        $rules
	 */
	private function collectCustomCss(array $node, string $type, BlockRenderContext $context, array &$rules): void
	{
		$blockId = $node['id'] ?? null;
		$style = $node['style'] ?? null;
		if (!is_string($blockId) || '' === $blockId || !is_array($style)) {
			return;
		}

		$blockClass = self::blockIdClass($blockId);
		$blockSelector = $context->editorMode ?
			'[data-block-id="'.$this->escapeCssString($blockId).'"]' :
			'.'.$blockClass.'.'.$blockClass;
		$selector = match ($type) {
			'container' => $context->editorMode ? $blockSelector.' .iikiti-container' : $blockSelector,
			'query' => $context->editorMode ?
				$blockSelector.' .iikiti-query-preview' :
				$blockSelector,
			'icon' => $context->editorMode ? $blockSelector.' .iikiti-icon-block' : $blockSelector,
			'image' => $context->editorMode ?
				$blockSelector.' .iikiti-image' :
				':is('.$blockSelector.' .iikiti-image, '.$blockSelector.'.iikiti-image)',
			default => $blockSelector,
		};
		$breakpoints = ['base' => 0] + ResponsiveBreakpoints::WIDTHS;
		foreach ($breakpoints as $breakpoint => $width) {
			$layer = $style[$breakpoint] ?? null;
			$css = is_array($layer) ? ($layer['customCss'] ?? null) : null;
			if (!is_string($css) || '' === trim($css)) {
				continue;
			}
			$minWidth = 'base' === $breakpoint ? null : ($width > 0 ? $width : null);
			try {
				$compiled = $this->customCssCompiler->compileScoped($css, $selector, $minWidth);
			} catch (\InvalidArgumentException) {
				continue;
			}

			if (null !== $context->customCssCollector) {
				$context->customCssCollector->append($compiled, 'iikiti-custom-css-block-'.$blockId);
			} else {
				$rules[] = $compiled;
			}
		}
	}

	private function escapeCssString(string $value): string
	{
		return preg_replace_callback('/[\\x00-\\x1F\\x7F"\\\\]/', static function (array $match): string {
			$codePoint = ord($match[0]);

			return '\\'.dechex($codePoint).' ';
		}, $value) ?? '';
	}

	/** @param list<string> $rules */
	private function customCssStylesheet(array $rules, BlockRenderContext $context): string
	{
		if (null !== $context->customCssCollector || [] === $rules) {
			return '';
		}
		$css = str_ireplace('</style', '\\3C /style', implode('', $rules));

		return '<style data-iikiti-custom-css>'.$css.'</style>';
	}

	/** @return array<string,string> */
	private function styleDeclarations(mixed $layer, ?BlockType $blockType, string $type): array
	{
		if (!is_array($layer)) {
			return [];
		}

		$schemaProperties = [];
		$styleFields = null === $blockType ? [] : $blockType->styleFields;
		foreach ($styleFields as $field) {
			$key = $field['key'] ?? null;
			if (!is_string($key)) {
				continue;
			}
			$property = is_string($field['cssProperty'] ?? null) ? $field['cssProperty'] : $this->cssProperty($key);
			if (1 === preg_match('/^[a-z][a-z0-9-]*$/', $property)) {
				$schemaProperties[$key] = $property;
			}
		}

		$declarations = [];
		foreach ($layer as $key => $value) {
			if (!is_string($key) || null === $value) {
				continue;
			}
			$property = $schemaProperties[$key] ?? $this->legacyCssProperty($key, $type);
			if (null === $property || 1 !== preg_match('/^[a-z][a-z0-9-]*$/', $property)) {
				continue;
			}
			$normalized = $this->normalizeCssValue($property, $value);
			if (null !== $normalized) {
				$declarations[$property] = $normalized;
			}
		}

		return $declarations;
	}

	private function legacyCssProperty(string $key, string $type): ?string
	{
		return match ($key) {
			'layout' => 'display',
			'align' => 'container' === $type ? 'justify-content' : 'text-align',
			'size' => 'icon' === $type ? 'font-size' : null,
			default => null,
		};
	}

	private function normalizeCssValue(string $property, mixed $value): ?string
	{
		if (is_int($value) || is_float($value)) {
			if (!is_finite((float) $value)) {
				return null;
			}
			if ('opacity' === $property && ($value < 0 || $value > 1)) {
				return null;
			}
			$unitless = in_array($property, ['opacity', 'font-weight', 'line-height', 'z-index'], true);

			return $unitless || 0.0 === (float) $value ? (string) $value : (string) $value.'px';
		}
		if (!is_string($value)) {
			return null;
		}

		$value = trim($value);
		if ('font-family' === $property) {
			return $this->normalizeFontFamilyValue($value);
		}
		if ('font-style' === $property) {
			$lower = strtolower($value);

			return in_array($lower, ['normal', 'italic', 'oblique'], true) ? $lower : null;
		}
		if ('' === $value || strlen($value) > 256 || 1 === preg_match('/[;{}<>\\\\"\'\x00-\x1F\x7F]/', $value)) {
			return null;
		}
		$isThemeTokenProperty = in_array($property, ['color', 'background-color', 'border-color'], true) ||
			in_array($property, self::CSS_LENGTH_PROPERTIES, true);
		if ($isThemeTokenProperty && 1 === preg_match('/^var\(--(?:forma|ik)-[a-z0-9-]{1,64}\)$/', $value)) {
			return $value;
		}
		if (1 === preg_match('/\\b(?:url|expression|var|attr)\\s*\\(/i', $value)) {
			return null;
		}
		if (in_array($property, ['color', 'background-color', 'border-color'], true)) {
			if (1 !== preg_match('/^(?:#[0-9a-f]{3,8}|[a-z]+|(?:rgb|rgba|hsl|hsla)\([0-9a-zA-Z.,%\/+\s-]+\))$/i', $value)) {
				return null;
			}
		} elseif (1 !== preg_match('/^[a-zA-Z0-9#.%(),\/:+\\s_-]+$/', $value)) {
			return null;
		}
		if ('aspect-ratio' === $property) {
			if ('original' === $value) {
				return null;
			}
			$value = preg_replace('/^(\\d+)\\s*:\\s*(\\d+)$/', '$1 / $2', $value) ?? $value;
		}
		if ('justify-content' === $property && 'start' === $value) {
			$value = 'flex-start';
		} elseif ('justify-content' === $property && 'end' === $value) {
			$value = 'flex-end';
		}
		if (in_array($property, self::CSS_LENGTH_PROPERTIES, true) && 1 === preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)$/', $value)) {
			$value .= 'px';
		}

		return $value;
	}

	/**
	 * Dedicated `font-family` allowlist keeping double quotes banned so
	 * `mergeRootAttributes()` double-quoted style attribute parsing remains safe.
	 */
	private function normalizeFontFamilyValue(string $value): ?string
	{
		if ('' === $value || strlen($value) > 256 || 1 === preg_match('/[;{}<>\\\\"\x00-\x1F\x7F]/', $value)) {
			return null;
		}
		if (1 === preg_match('/<\/style|\b(?:url|expression|attr)\s*\(/i', $value)) {
			return null;
		}
		if (1 === preg_match('/^var\(--iikiti-dt-font-(?:sans|serif|mono)\)$/', $value)) {
			return $value;
		}

		$generics = ['sans-serif', 'serif', 'monospace', 'system-ui', 'ui-sans-serif', 'ui-serif', 'ui-monospace', '-apple-system', 'blinkmacsystemfont', 'cursive', 'fantasy'];
		$parts = explode(',', $value);
		if (count($parts) > 8) {
			return null;
		}

		$normalized = [];
		foreach ($parts as $rawPart) {
			$part = trim($rawPart);
			if ('' === $part) {
				return null;
			}
			$quoted = str_starts_with($part, "'") && str_ends_with($part, "'") && strlen($part) >= 2;
			$name = $quoted ? substr($part, 1, -1) : $part;
			if (in_array(strtolower($name), $generics, true)) {
				$normalized[] = strtolower($name);
				continue;
			}
			if (1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9 _-]{0,63}$/', $name)) {
				return null;
			}
			$normalized[] = ($quoted || str_contains($name, ' ')) ? "'".$name."'" : $name;
		}

		return implode(', ', $normalized);
	}

	private function cssProperty(string $key): string
	{
		$kebab = preg_replace('/([a-z])([A-Z])/', '$1-$2', $key);

		return strtolower((string) $kebab);
	}
}
