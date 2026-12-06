<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\BlockType;

use iikiti\CMS\Web\Icon\IconResolver;
use iikiti\CMS\Web\Navigation\MenuLocationRegistry;

/**
 * Provides iikiti's core block types. Plugins provide additional (or replacement)
 * types by implementing {@see BlockTypeInterface}; tagging happens automatically
 * via the attribute on the interface.
 */
final class CoreBlockTypeProvider implements BlockTypeInterface
{
	/**
	 * Wrapper elements an `inline_text` child may render as. `plain` renders a
	 * bare (escaped) text node. The allowlist is enforced both here and in
	 * `templates/blocks/inline_text.twig` so a stored `tag` can never inject markup.
	 */
	public const INLINE_TAGS = ['span', 'em', 'strong', 'b', 'u', 'i', 'small', 'code', 'mark'];

	public function __construct(
		private readonly ?IconResolver $iconResolver = null,
		private readonly ?MenuLocationRegistry $menuLocations = null,
	) {
	}

	#[\Override]
	public function getBlockTypes(): array
	{
		$types = [
			$this->container(),
			$this->dynamic(),
			$this->heading(),
			$this->inlineText(),
			$this->text(),
			$this->image(),
			$this->icon(),
			$this->query(),
			$this->syncedComponent(),
			$this->navigation(),
		];

		return array_map(CommonBlockFields::withCommonStyleFields(...), $types);
	}

	private function container(): BlockType
	{
		return new BlockType(
			type: 'container',
			label: 'Container',
			category: 'layout',
			acceptsChildren: true,
			allowedChildTypes: [], // empty = any block type allowed
			contentFields: [],
			styleFields: [
				['key' => 'layout', 'label' => 'Layout', 'type' => 'select', 'options' => [
					['value' => 'block', 'label' => 'Block'],
					['value' => 'flex', 'label' => 'Flex'],
					['value' => 'grid', 'label' => 'Grid'],
				], 'default' => 'block'],
				['key' => 'gap', 'label' => 'Gap', 'type' => 'spacing'],
				['key' => 'padding', 'label' => 'Padding', 'type' => 'spacing'],
				['key' => 'align', 'label' => 'Alignment', 'type' => 'align',
					'options' => [['value' => 'start', 'label' => 'Start'], ['value' => 'center', 'label' => 'Center'], ['value' => 'end', 'label' => 'End']],
					'default' => 'start'],
			],
			renderTemplate: 'blocks/container.twig',
			editorComponent: 'ContainerBlock',
			elementFields: CommonBlockFields::elementFields(),
			defaults: ['content' => [], 'style' => ['base' => ['layout' => 'block']]],
		);
	}

	private function dynamic(): BlockType
	{
		return new BlockType(
			type: 'dynamic',
			label: 'Dynamic Content',
			category: 'layout',
			acceptsChildren: false,
			renderTemplate: 'blocks/dynamic.twig',
			editorComponent: 'DynamicBlock',
			elementFields: CommonBlockFields::elementFields(),
			defaults: ['content' => ['label' => 'Dynamic content region']],
		);
	}

	private function heading(): BlockType
	{
		return new BlockType(
			type: 'heading',
			label: 'Header',
			category: 'text',
			// A heading is a mini-container for richly emphasised text runs:
			// its only children are `inline_text` blocks (plain text nodes or
			// inline elements — no wysiwyg editing).
			acceptsChildren: true,
			allowedChildTypes: ['inline_text'],
			contentFields: [
				['key' => 'text', 'label' => 'Text', 'type' => 'text'],
				['key' => 'level', 'label' => 'Level', 'type' => 'select',
					'options' => [['value' => '2', 'label' => 'H2'], ['value' => '3', 'label' => 'H3'],
						['value' => '4', 'label' => 'H4'], ['value' => '5', 'label' => 'H5'],
						['value' => '6', 'label' => 'H6']],
					'default' => '2'],
			],
			styleFields: [
				['key' => 'color', 'label' => 'Color', 'type' => 'color'],
				['key' => 'align', 'label' => 'Alignment', 'type' => 'align'],
			],
			renderTemplate: 'blocks/heading.twig',
			editorComponent: 'HeadingBlock',
			elementFields: CommonBlockFields::elementFields(),
			defaults: ['content' => ['level' => '2', 'text' => ''], 'style' => ['base' => []]],
		);
	}

	/**
	 * Select options for the wrapper tag, derived from INLINE_TAGS so the editor
	 * offers exactly the tags the renderer allows.
	 *
	 * @return list<array{value:string,label:string}>
	 */
	private function inlineTagOptions(): array
	{
		$labels = ['em' => 'em (italic)', 'strong' => 'strong', 'b' => 'b (bold)', 'u' => 'u (underline)', 'i' => 'i (italic)', 'mark' => 'mark (highlight)'];
		$options = [['value' => 'plain', 'label' => 'Plain text']];
		foreach (self::INLINE_TAGS as $tag) {
			$options[] = ['value' => $tag, 'label' => $labels[$tag] ?? $tag];
		}

		return $options;
	}

	private function inlineText(): BlockType
	{
		return new BlockType(
			type: 'inline_text',
			label: 'Inline Text',
			// `inline` category types are only offered where a parent explicitly
			// allows them (i.e. inside a `heading` block).
			category: 'inline',
			acceptsChildren: false,
			contentFields: [
				['key' => 'text', 'label' => 'Text', 'type' => 'text', 'required' => true],
				['key' => 'tag', 'label' => 'Wrapper element', 'type' => 'select',
					'options' => $this->inlineTagOptions(),
					'default' => 'plain'],
			],
			styleFields: [
				['key' => 'color', 'label' => 'Color', 'type' => 'color'],
			],
			renderTemplate: 'blocks/inline_text.twig',
			editorComponent: 'InlineTextBlock',
			// Inline content must not render as a `div` inside e.g. `<h2>`.
			wrapperTag: 'span',
			elementFields: CommonBlockFields::elementFields(),
			defaults: ['content' => ['text' => '', 'tag' => 'plain'], 'style' => ['base' => []]],
		);
	}

	private function text(): BlockType
	{
		return new BlockType(
			type: 'text',
			label: 'Text',
			category: 'text',
			acceptsChildren: false,
			contentFields: [
				['key' => 'content', 'label' => 'Content', 'type' => 'richtext', 'required' => true],
			],
			styleFields: [
				['key' => 'color', 'label' => 'Color', 'type' => 'color'],
				['key' => 'align', 'label' => 'Alignment', 'type' => 'align'],
			],
			renderTemplate: 'blocks/text.twig',
			editorComponent: 'TextBlock',
			elementFields: CommonBlockFields::elementFields(),
			defaults: ['content' => ['content' => ''], 'style' => ['base' => []]],
		);
	}

	private function image(): BlockType
	{
		return new BlockType(
			type: 'image',
			label: 'Image',
			category: 'media',
			acceptsChildren: false,
			contentFields: [
				['key' => 'source', 'label' => 'Source', 'type' => 'media', 'required' => true, 'accept' => 'image/*', 'allowExternalUrl' => true],
				['key' => 'alt', 'label' => 'Alt text', 'type' => 'text', 'required' => false, 'placeholder' => 'Inherits asset default alt text'],
				['key' => 'decorative', 'label' => 'Decorative image', 'type' => 'toggle', 'default' => false],
				['key' => 'caption', 'label' => 'Caption', 'type' => 'text'],
				['key' => 'link', 'label' => 'Link URL', 'type' => 'url'],
				['key' => 'sizes', 'label' => 'Sizes', 'type' => 'text', 'default' => '100vw'],
				['key' => 'loading', 'label' => 'Loading', 'type' => 'select', 'default' => 'lazy', 'options' => [
					['value' => 'lazy', 'label' => 'Lazy'],
					['value' => 'eager', 'label' => 'Eager'],
				]],
				['key' => 'fetchpriority', 'label' => 'Fetch priority', 'type' => 'select', 'default' => 'auto', 'options' => [
					['value' => 'auto', 'label' => 'Auto'],
					['value' => 'high', 'label' => 'High'],
					['value' => 'low', 'label' => 'Low'],
				]],
			],
			styleFields: [
				['key' => 'width', 'label' => 'Width', 'type' => 'number', 'prefix' => 'px'],
				['key' => 'height', 'label' => 'Height', 'type' => 'number', 'prefix' => 'px'],
			],
			renderTemplate: 'blocks/image.twig',
			editorComponent: 'ImageBlock',
			elementFields: CommonBlockFields::elementFields(),
			defaults: [
				'content' => [
					'source' => ['source' => 'asset', 'assetId' => null, 'url' => ''],
					'decorative' => false,
					'sizes' => '100vw',
					'loading' => 'lazy',
					'fetchpriority' => 'auto',
				],
				'style' => ['base' => []],
			],
		);
	}

	private function icon(): BlockType
	{
		$iconOptions = array_map(
			static fn (string $name): array => ['value' => $name, 'label' => $name],
			$this->iconResolver?->allReferences() ?? [],
		);

		return new BlockType(
			type: 'icon',
			label: 'Icon',
			category: 'media',
			acceptsChildren: false,
			contentFields: [
				['key' => 'name', 'label' => 'Icon', 'type' => 'select', 'options' => $iconOptions, 'required' => true,
					'default' => $iconOptions[0]['value'] ?? ''],
				['key' => 'renderer', 'label' => 'Renderer', 'type' => 'select',
					'options' => [['value' => 'svg', 'label' => 'Inline SVG'], ['value' => 'font', 'label' => 'Icon font']], 'default' => 'svg'],
			],
			styleFields: [
				['key' => 'size', 'label' => 'Size', 'type' => 'number', 'prefix' => 'px', 'default' => 24],
				['key' => 'color', 'label' => 'Color', 'type' => 'color'],
			],
			renderTemplate: 'blocks/icon.twig',
			editorComponent: 'IconBlock',
			defaults: ['content' => ['name' => 'box', 'renderer' => 'svg'], 'style' => ['base' => ['size' => 24]]],
			elementFields: CommonBlockFields::elementFields(),
		);
	}

	private function query(): BlockType
	{
		return new BlockType(
			type: 'query',
			label: 'Query',
			category: 'content',
			// Children act as a per-result template: `BlockRenderer` executes the
			// query and renders the once-stored child list for every result item,
			// resolving each child's `bindings` (dynamic field mappings) per item.
			acceptsChildren: true,
			allowedChildTypes: [], // empty = any block type allowed
			contentFields: [
				['key' => 'source', 'label' => 'Source', 'type' => 'select',
					'options' => [['value' => 'objects', 'label' => 'Objects']], 'default' => 'objects', 'required' => true],
				['key' => 'objectType', 'label' => 'Object type', 'type' => 'text',
					'placeholder' => 'e.g. page'],
				['key' => 'filters', 'label' => 'Filters', 'type' => 'filters', 'of' => 'objectType'],
				['key' => 'limit', 'label' => 'Limit', 'type' => 'number', 'default' => 10],
				['key' => 'layout', 'label' => 'Layout', 'type' => 'select',
					'options' => [['value' => 'list', 'label' => 'List'], ['value' => 'grid', 'label' => 'Grid']],
					'default' => 'list'],
			],
			styleFields: [
				['key' => 'columns', 'label' => 'Columns', 'type' => 'number', 'default' => 1],
				['key' => 'gap', 'label' => 'Gap', 'type' => 'spacing'],
			],
			renderTemplate: 'blocks/query.twig',
			editorComponent: 'QueryBlock',
			elementFields: CommonBlockFields::elementFields(),
			defaults: ['content' => ['source' => 'objects', 'objectType' => '', 'filters' => [], 'limit' => 10, 'layout' => 'list'],
				'style' => ['base' => ['columns' => 1]]],
		);
	}

	private function syncedComponent(): BlockType
	{
		return new BlockType(
			type: 'synced_component',
			label: 'Synced Component',
			category: 'reusable',
			acceptsChildren: false,
			contentFields: [
				['key' => 'componentId', 'label' => 'Component', 'type' => 'reusable_component', 'required' => true],
			],
			styleFields: [],
			renderTemplate: 'blocks/synced_component.twig',
			editorComponent: 'SyncedComponentBlock',
			elementFields: CommonBlockFields::elementFields(),
			defaults: ['content' => ['componentId' => null], 'style' => ['base' => []]],
		);
	}

	private function navigation(): BlockType
	{
		$locationOptions = [['value' => '', 'label' => 'None (use Menu Slug)']];
		if (null !== $this->menuLocations) {
			foreach ($this->menuLocations->all() as $loc) {
				$locationOptions[] = ['value' => $loc->slug, 'label' => $loc->label];
			}
		} else {
			$locationOptions[] = ['value' => 'primary', 'label' => 'Primary Navigation'];
			$locationOptions[] = ['value' => 'footer', 'label' => 'Footer Navigation'];
			$locationOptions[] = ['value' => 'sidebar', 'label' => 'Sidebar Navigation'];
			$locationOptions[] = ['value' => 'utility', 'label' => 'Utility Bar'];
		}

		return new BlockType(
			type: 'navigation',
			label: 'Navigation Menu',
			category: 'layout',
			acceptsChildren: false,
			contentFields: [
				['key' => 'menuSlug', 'label' => 'Menu slug', 'type' => 'text', 'placeholder' => 'e.g. main-nav'],
				['key' => 'location', 'label' => 'Menu location', 'type' => 'select', 'options' => $locationOptions, 'default' => ''],
				['key' => 'orientation', 'label' => 'Orientation', 'type' => 'select',
					'options' => [
						['value' => 'horizontal', 'label' => 'Horizontal'],
						['value' => 'vertical', 'label' => 'Vertical'],
					],
					'default' => 'horizontal'],
				['key' => 'maxDepth', 'label' => 'Max depth', 'type' => 'number', 'default' => 4],
				['key' => 'ariaLabel', 'label' => 'ARIA label', 'type' => 'text', 'placeholder' => 'Defaults to menu name'],
				['key' => 'showIcons', 'label' => 'Show item icons', 'type' => 'boolean', 'default' => false],
			],
			styleFields: [
				['key' => 'gap', 'label' => 'Gap', 'type' => 'spacing'],
				['key' => 'padding', 'label' => 'Padding', 'type' => 'spacing'],
				['key' => 'align', 'label' => 'Alignment', 'type' => 'align'],
				['key' => 'color', 'label' => 'Color', 'type' => 'color'],
			],
			renderTemplate: 'blocks/navigation.twig',
			editorComponent: 'NavigationBlock',
			elementFields: CommonBlockFields::elementFields(),
			defaults: [
				'content' => [
					'menuSlug' => '',
					'location' => 'primary',
					'orientation' => 'horizontal',
					'maxDepth' => 4,
					'ariaLabel' => '',
					'showIcons' => false,
				],
				'style' => ['base' => []],
			],
		);
	}
}
