<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\BlockEditor\Render;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\ObjectPropertyDefinition;
use iikiti\CMS\Plugin\ObjectPropertyDefinitionProviderInterface;
use iikiti\CMS\Plugin\ObjectPropertyDefinitionRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\LocaleResolver;
use iikiti\CMS\Service\LocalizedPropertyResolver;
use iikiti\CMS\Tests\Support\IconResolverFactory;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Value\LocalizedValue;
use iikiti\Extension\CustomCss\Css\CustomCssCompiler;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\BlockType\CoreBlockTypeProvider;
use iikiti\Extension\Forms\BlockType\FormBlockTypeProvider;
use iikiti\CMS\Web\BlockEditor\Query\QueryDefinition;
use iikiti\CMS\Web\BlockEditor\Query\QueryExecutor;
use iikiti\CMS\Web\BlockEditor\Query\QueryFieldCatalog;
use iikiti\CMS\Web\BlockEditor\Query\QuerySourceInterface;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use iikiti\CMS\Web\BlockEditor\Render\CustomCssCollector;
use iikiti\CMS\Web\BlockEditor\Render\WidgetFragmentPlan;
use iikiti\CMS\Web\BlockEditor\Twig\LocalizedTextExtension;
use iikiti\CMS\Web\BlockEditor\Twig\RichTextSanitizerExtension;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class BlockRendererTest extends TestCase
{
	private BlockRenderer $renderer;

	protected function setUp(): void
	{
		$this->renderer = $this->makeRenderer();
	}

	private function makeRenderer(?QuerySourceInterface $source = null, ?QueryFieldCatalog $queryFields = null): BlockRenderer
	{
		$loader = new FilesystemLoader(__DIR__.'/../../../../templates');
		$loader->addPath(__DIR__.'/../../../../plugins/iikiti-forms/templates', 'Forms');
		$twig = new Environment($loader, [
			'strict_variables' => false,
		]);
		// The app registers BlockTwigExtension globally; the bare test environment
		// stubs `iikiti_query` so query.twig compiles. The stub throws to prove the
		// renderer supplies `items` itself (no double query execution).
		$twig->addFunction(new \Twig\TwigFunction('iikiti_query', static function (): never {
			throw new \RuntimeException('iikiti_query must not be called when the renderer supplies items');
		}, ['is_safe' => ['html']]));
		$twig->addFunction(new \Twig\TwigFunction('iikiti_icon', static fn (): string => '<svg viewBox="0 0 24 24"><path d="M0 0"></path></svg>', ['is_safe' => ['html']]));
		$assetResolver = new \iikiti\CMS\Web\BlockEditor\Media\AssetRenderResolver();
		$twig->addFunction(new \Twig\TwigFunction('iikiti_asset_media', static fn (mixed $source, array $options = [], array $prefetched = []): ?array => $assetResolver->resolveForRender($source, $options, $prefetched)));
		$twig->addExtension(new \Twig\Extension\AttributeExtension(LocalizedTextExtension::class));
		$twig->addExtension(new \Twig\Extension\AttributeExtension(RichTextSanitizerExtension::class));
		$twig->addRuntimeLoader(new \Twig\RuntimeLoader\FactoryRuntimeLoader([
			LocalizedTextExtension::class => static fn (): LocalizedTextExtension => new LocalizedTextExtension(),
			RichTextSanitizerExtension::class => static fn (): RichTextSanitizerExtension => new RichTextSanitizerExtension(new RichTextSanitizer()),
		]));

		return new BlockRenderer(
			new BlockTypeRegistry([
				new CoreBlockTypeProvider(IconResolverFactory::bundledOnly()),
				new FormBlockTypeProvider(),
			]),
			$twig,
			new QueryExecutor(null !== $source ? [$source] : []),
			$queryFields ?? new QueryFieldCatalog($this->createStub(EntityManagerInterface::class)),
			new CustomCssCompiler(),
		);
	}

	/**
	 * A query source serving in-memory DbObject rows (keyed by `objects` source).
	 *
	 * @param list<DbObject> $items
	 */
	private function makeSource(array $items): QuerySourceInterface
	{
		return new class($items) implements QuerySourceInterface {
			/** @param list<DbObject> $items */
			public function __construct(
				private readonly array $items,
			) {
			}

			#[\Override]
			public function getName(): string
			{
				return 'objects';
			}

			#[\Override]
			public function execute(QueryDefinition $definition, ?int $siteId): array
			{
				return $this->items;
			}
		};
	}

	/**
	 * A DbObject with its property collection initialised and one property set.
	 */
	private function makeObject(string $title): DbObject
	{
		$object = new DbObject();
		$properties = (new \ReflectionClass(DbObject::class))->getProperty('properties');
		$properties->setValue($object, new ArrayCollection());
		$object->setProperty('title', $title);

		return $object;
	}

	private function resetSiteContext(): void
	{
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, true);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, true);
	}

	public function testPublicRegionRenderSkipsRootLevelNonContainers(): void
	{
		$tree = [
			['type' => 'text', 'content' => ['content' => '<p>Root leak</p>'], 'style' => ['base' => []]],
			['type' => 'container', 'content' => [], 'style' => ['base' => []], 'children' => [
				['type' => 'text', 'content' => ['content' => '<p>Nested ok</p>'], 'style' => ['base' => []]],
			]],
		];

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));

		self::assertStringNotContainsString('Root leak', $html);
		self::assertStringContainsString('Nested ok', $html);
	}

	public function testRenderTreeEmitsNoMetadataInThePublicMode(): void
	{
		$context = new BlockRenderContext(editorMode: false);
		$html = $this->renderer->renderRegionTree($this->sampleTree(), $context);

		$this->assertStringContainsString('iikiti-block iikiti-block--text', $html);
		$this->assertStringNotContainsString('data-block-id', $html);
		self::assertStringNotContainsString('data-block-type', $html);
	}

	public function testRenderTreeEmitsMetadataInTheEditMode(): void
	{
		$context = new BlockRenderContext(editorMode: true);
		$html = $this->renderer->renderRegionTree($this->sampleTree(), $context);

		$this->assertStringContainsString('data-block-type="text"', $html);
		$this->assertStringContainsString('data-block-content=', $html);
		$this->assertStringContainsString('data-block-style=', $html);
		$this->assertStringContainsString('iikiti-text', $html);
	}

	public function testContainerRecursivelyRendersChildren(): void
	{
		$tree = [
			[
				'id' => 'c1',
				'type' => 'container',
				'content' => [],
				'style' => ['base' => ['layout' => 'flex']],
				'children' => [['type' => 'heading', 'content' => ['level' => '2', 'text' => 'Hi']]],
			],
		];

		$html = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		$this->assertStringContainsString('iikiti-container', $html);
		$this->assertStringContainsString('iikiti-heading', $html);
		$this->assertStringContainsString('<h2', $html);
	}

	public function testAsyncWidgetSlotsRenderParentsBeforeMarkedDescendants(): void
	{
		$tree = [[
			'id' => 'root',
			'type' => 'container',
			'renderMode' => 'always',
			'children' => [
				['id' => 'inline', 'type' => 'text', 'content' => ['content' => 'Inline child']],
				['id' => 'async', 'type' => 'text', 'content' => ['content' => 'Async child'], 'renderMode' => 'always'],
			],
		]];
		$context = new BlockRenderContext(editorMode: false);
		$rootPath = WidgetFragmentPlan::rootPath('region', 'main');
		$plan = $this->renderer->planWidgetFragments([
			['kind' => 'region', 'id' => 'main', 'role' => 'main', 'tree' => $tree],
		], $context, str_repeat('d', 64), 10);

		$region = $this->renderer->renderRegionTree($tree, $context, $plan, $rootPath);
		$root = $plan->entry($plan->descriptors()[0]['id']);
		self::assertNotNull($root);
		$rootHtml = $this->renderer->renderWidgetFragment($root['node'], $context, $plan, $root['path']);
		$child = $plan->entry($plan->descriptors()[1]['id']);
		self::assertNotNull($child);
		$childHtml = $this->renderer->renderWidgetFragment($child['node'], $context, $plan, $child['path']);

		self::assertStringContainsString($plan->descriptors()[0]['slot'], $region);
		self::assertStringContainsString('Inline child', $rootHtml);
		self::assertStringContainsString($plan->descriptors()[1]['slot'], $rootHtml);
		self::assertStringContainsString('Async child', $childHtml);
	}

	public function testSingleRootWidgetUsesItsContentElementAsTheBlockElement(): void
	{
		$html = $this->renderer->renderTree([[
			'id' => 'button-root',
			'type' => 'button',
			'content' => ['text' => 'Save', 'type' => 'button'],
			'style' => ['base' => ['display' => 'inline-block']],
		]], new BlockRenderContext(editorMode: true));

		self::assertStringContainsString('<button type="button" class="iikiti-block iikiti-block--button iikiti-block-id--button-root" style="display:inline-block;" data-block-id="button-root"', $html);
		self::assertSame(1, substr_count($html, '<button'));
		self::assertStringNotContainsString('<div class="iikiti-block iikiti-block--button', $html);
	}

	public function testIconUsesOneStyledSvgElement(): void
	{
		$html = $this->renderer->renderTree([[
			'id' => 'icon-root',
			'type' => 'icon',
			'content' => ['name' => 'box', 'renderer' => 'svg'],
			'style' => ['base' => ['display' => 'inline-block', 'size' => 24]],
		]], new BlockRenderContext(editorMode: true));

		self::assertStringContainsString('<svg viewBox="0 0 24 24" class="iikiti-block iikiti-block--icon iikiti-block-id--icon-root" style="display:inline-block;font-size:24px;" data-block-icon="box" data-block-id="icon-root"', $html);
		self::assertSame(1, substr_count($html, '<svg'));
		self::assertStringNotContainsString('<span class="iikiti-icon-block"', $html);
		self::assertStringNotContainsString('<div class="iikiti-block iikiti-block--icon', $html);
	}

	public function testCaptionedImageMergesBlockClassesOntoFigureRoot(): void
	{
		$html = $this->renderer->renderTree([[
			'id' => 'captioned-image',
			'type' => 'image',
			'content' => ['source' => ['url' => '/image.jpg'], 'alt' => 'A view', 'caption' => 'Image caption'],
		]], new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('<figure class="iikiti-block iikiti-block--image iikiti-block-id--captioned-image iikiti-image-figure">', $html);
		self::assertStringContainsString('<img src="/image.jpg"', $html);
		self::assertStringContainsString('<figcaption class="iikiti-image-caption">Image caption</figcaption>', $html);
	}

	public function testMultipleRootWidgetContentKeepsItsRequiredBlockWrapper(): void
	{
		$loader = new \Twig\Loader\ChainLoader([
			new \Twig\Loader\ArrayLoader([
				'@Test/multi_root.twig' => '<span class="a">One</span><span class="b">Two</span>',
			]),
			new FilesystemLoader(__DIR__.'/../../../../templates'),
		]);
		$twig = new Environment($loader, ['strict_variables' => false]);
		$customType = new \iikiti\CMS\Web\BlockEditor\BlockType\BlockType(
			type: 'multi_root_test',
			label: 'Multi Root Test',
			category: 'content',
			renderTemplate: '@Test/multi_root.twig',
		);
		$provider = new class($customType) implements \iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface {
			public function __construct(private readonly \iikiti\CMS\Web\BlockEditor\BlockType\BlockType $definition)
			{
			}

			/** @return list<\iikiti\CMS\Web\BlockEditor\BlockType\BlockType> */
			#[\Override]
			public function getBlockTypes(): array
			{
				return [$this->definition];
			}
		};
		$renderer = new BlockRenderer(
			new BlockTypeRegistry([$provider]),
			$twig,
			new QueryExecutor([]),
			new QueryFieldCatalog($this->createStub(EntityManagerInterface::class)),
			new CustomCssCompiler(),
		);

		$html = $renderer->renderTree([[
			'id' => 'multi-root-1',
			'type' => 'multi_root_test',
			'content' => [],
		]], new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('<div class="iikiti-block iikiti-block--multi_root_test iikiti-block-id--multi-root-1">', $html);
		self::assertStringContainsString('<span class="a">One</span><span class="b">Two</span>', $html);
	}

	public function testUnknownBlockTypeRendersPlaceholder(): void
	{
		$html = $this->renderer->renderTree([['type' => 'not_a_block']], new BlockRenderContext(editorMode: false));

		$this->assertStringContainsString('iikiti-block--placeholder', $html);
		$this->assertStringNotContainsString('data-block-type', $html);
	}

	public function testEditHintBlockIsHiddenFromPublicButShownToEditors(): void
	{
		$tree = [
			[
				'type' => 'text',
				'content' => ['content' => '<p>Edit this page with <code>?edit</code>.</p>'],
				'style' => ['base' => []],
			],
			[
				'type' => 'text',
				'content' => ['content' => '<p>Public content</p>'],
				'style' => ['base' => []],
			],
		];

		$public = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false, canEdit: false));
		$editor = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: true, canEdit: true));

		// Public output: instructional hint is suppressed for non-editors,
		// real content survives.
		self::assertStringNotContainsString('Edit this page with', $public);
		self::assertStringContainsString('Public content', $public);
		self::assertStringNotContainsString('data-block-id', $public);
		self::assertStringNotContainsString('data-block-type', $public);

		// Editor output (logged-in editor): hint is visible and hydratable.
		self::assertStringContainsString('Edit this page with', $editor);
		self::assertStringContainsString('data-block-type="text"', $editor);
	}

	public function testCanEditWithoutEditorModeShowsContentButNoMetadata(): void
	{
		// Pre-editor mode: user is logged in and can edit, but ?edit is not in
		// the URL. Blocks should be visible (edit hint shown) but data-block-*
		// metadata must be absent — it is only emitted in editorMode.
		$tree = [
			[
				'type' => 'text',
				'content' => ['content' => '<p>Edit this page with <code>?edit</code>.</p>'],
				'style' => ['base' => []],
			],
			[
				'type' => 'text',
				'content' => ['content' => '<p>Public content</p>'],
				'style' => ['base' => []],
			],
		];

		$html = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false, canEdit: true));

		// Edit hint is visible to editors even without ?edit.
		self::assertStringContainsString('Edit this page with', $html);
		self::assertStringContainsString('Public content', $html);
		// No block metadata — only emitted in editorMode.
		self::assertStringNotContainsString('data-block-id', $html);
		self::assertStringNotContainsString('data-block-type', $html);
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	/**
	 * Root-level non-containers are not rendered publicly (RootContainerRule), so
	 * fixtures place their blocks inside a container, matching real trees.
	 *
	 * @param list<array<string,mixed>> $nodes
	 *
	 * @return list<array<string,mixed>>
	 */
	private function inContainer(array $nodes): array
	{
		return [['id' => 'root-container', 'type' => 'container', 'content' => [], 'style' => ['base' => []], 'children' => $nodes]];
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private function sampleTree(): array
	{
		return $this->inContainer([
			[
				'id' => 'b1',
				'type' => 'text',
				'content' => ['content' => '<p>Hello</p>'],
				'style' => ['base' => ['color' => '#000']],
			],
		]);
	}

	public function testEachBlockGetsAPerBlockClassFromItsId(): void
	{
		$tree = [[
			'id' => 'hero-title',
			'type' => 'container',
			'children' => [],
		]];

		$html = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('iikiti-block-id--hero-title', $html);
	}

	public function testUnsafeIdsGetAHashSuffixSoDistinctIdsStayDistinct(): void
	{
		$spaced = BlockRenderer::blockIdClass('my block');
		$dotted = BlockRenderer::blockIdClass('my.block');

		self::assertMatchesRegularExpression('/^iikiti-block-id--my-block-[0-9a-f]{8}$/', $spaced);
		self::assertMatchesRegularExpression('/^iikiti-block-id--my-block-[0-9a-f]{8}$/', $dotted);
		self::assertNotSame($spaced, $dotted);
	}

	public function testSafeIdsAreUsedWithoutAHashSuffix(): void
	{
		self::assertSame('iikiti-block-id--blk_abc123', BlockRenderer::blockIdClass('blk_abc123'));
	}

	public function testElementIdAndCssClassRenderOnTheSingleRootElement(): void
	{
		$tree = [[
			'type' => 'text',
			'content' => ['content' => '<p>Hi</p>'],
			'element' => ['id' => 'hero', 'cssClass' => 'lead muted'],
		]];

		$html = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('class="iikiti-block iikiti-block--text lead muted iikiti-text"', $html);
		self::assertStringContainsString('id="hero"', $html);
	}

	public function testElementAttributesUseAnAllowlist(): void
	{
		$tree = [[
			'type' => 'text',
			'content' => ['content' => '<p>Hi</p>'],
			'element' => ['attributes' => [
				['name' => 'data-foo', 'value' => 'bar'],
				['name' => 'title', 'value' => 'Hello "world"'],
				['name' => 'onclick', 'value' => 'alert(1)'],
				['name' => 'style', 'value' => 'color:red'],
				['name' => 'href', 'value' => 'javascript:alert(1)'],
				['name' => '2bad', 'value' => 'x'],
			]],
		]];

		$html = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('data-foo="bar"', $html);
		self::assertStringContainsString('title="Hello &quot;world&quot;"', $html);
		self::assertStringNotContainsString('onclick', $html);
		self::assertStringNotContainsString('style="color:red"', $html);
		self::assertStringNotContainsString('javascript:', $html);
		self::assertStringNotContainsString('2bad', $html);
	}

	public function testElementMetadataIsEmittedInEditMode(): void
	{
		$tree = [[
			'type' => 'text',
			'content' => ['content' => '<p>Hi</p>'],
			'element' => ['id' => 'x'],
		]];

		$html = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: true));

		self::assertStringContainsString('data-block-element=', $html);
	}

	public function testHeadingRendersInlineTextChildrenInsideTheHeadingElement(): void
	{
		$tree = [
			[
				'type' => 'heading',
				'content' => ['level' => '2', 'text' => 'Hi '],
				'style' => ['base' => []],
				'children' => [
					['type' => 'inline_text', 'content' => ['text' => 'world', 'tag' => 'strong'], 'style' => ['base' => []]],
					['type' => 'inline_text', 'content' => ['text' => '!'], 'style' => ['base' => []]],
				],
			],
		];

		$html = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		// Inline children decorate their actual inline element; bare text still
		// receives a span because it needs an element for block metadata.
		self::assertStringContainsString(
			'<h2 class="iikiti-block iikiti-block--heading iikiti-heading" data-block-children>Hi <strong class="iikiti-block iikiti-block--inline_text">world</strong><span class="iikiti-block iikiti-block--inline_text">!</span></h2>',
			$html
		);
	}

	public function testInlineTextTagIsAllowlisted(): void
	{
		$tree = [
			['type' => 'inline_text', 'content' => ['text' => '<img src=x onerror=alert(1)>', 'tag' => 'script'], 'style' => ['base' => []]],
			['type' => 'inline_text', 'content' => ['text' => 'ok', 'tag' => 'em'], 'style' => ['base' => []]],
		];

		$html = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		// A disallowed `tag` falls back to a bare escaped text node.
		self::assertStringNotContainsString('<script', $html);
		self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
		self::assertStringContainsString('<em class="iikiti-block iikiti-block--inline_text">ok</em>', $html);
	}

	public function testQueryChildrenRenderOncePerResultWithBindingsResolved(): void
	{
		$renderer = $this->makeRenderer($this->makeSource([
			$this->makeObject('First <b>row</b>'),
			$this->makeObject('Second'),
		]));

		$tree = [
			[
				'type' => 'query',
				'content' => ['source' => 'objects', 'objectType' => '', 'limit' => 10],
				'style' => ['base' => []],
				'children' => [
					[
						'type' => 'heading',
						'content' => ['level' => '3', 'text' => 'Fallback'],
						'style' => ['base' => []],
						// The heading text is bound to each row's `title`.
						'bindings' => ['text' => 'title'],
					],
				],
			],
		];

		$html = $renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		// One child render per result row, with the binding resolved per row.
		self::assertSame(2, substr_count($html, 'iikiti-query__item'));
		self::assertSame(2, substr_count($html, '<h3 class="iikiti-block iikiti-block--heading iikiti-heading" data-block-children>'));
		// Resolved values are reduced to plain text (markup stripped) before the
		// template escapes them once — raw markup never reaches the output.
		self::assertStringContainsString('<h3 class="iikiti-block iikiti-block--heading iikiti-heading" data-block-children>First row</h3>', $html);
		self::assertStringContainsString('Second', $html);
		// The static fallback never leaks when the binding resolves.
		self::assertStringNotContainsString('Fallback', $html);
		self::assertStringNotContainsString('<b>', $html);
	}

	public function testMixedLanguageQueryBindingPreservesLocalesAndEscapesSegments(): void
	{
		$this->resetSiteContext();
		$page = new Page();
		$page->setProperty('title', LocalizedValue::fromSegments([
			['text' => 'Bonjour, ', 'locale' => 'fr-CA'],
			['text' => '<img src=x onerror=alert(1)>', 'locale' => 'en-CA'],
		]));
		$page->setProperty('summary', LocalizedValue::fromTranslations([
			'en-GB' => 'Colour',
			'fr-CA' => 'Couleur',
		]));
		$user = new User();
		$user->setPreferredLocale('es');
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($user);
		$provider = $this->createStub(ObjectPropertyDefinitionProviderInterface::class);
		$provider->method('getObjectPropertyDefinitions')->willReturn([
			new ObjectPropertyDefinition(
				'page',
				'title',
				['fr-CA', 'en-CA'],
				LocaleTag::fromString('en-CA'),
				allowMixedLanguage: true,
			),
			new ObjectPropertyDefinition('page', 'summary', ['en-GB', 'fr-CA'], LocaleTag::fromString('en-GB')),
		]);
		$localized = new LocalizedPropertyResolver(
			new LocaleResolver(),
			new ObjectPropertyDefinitionRegistry([$provider]),
			$this->createStub(ApplicationRegistry::class),
			$security,
		);
		$fields = new QueryFieldCatalog($this->createStub(EntityManagerInterface::class), [], $localized);
		$renderer = $this->makeRenderer($this->makeSource([$page]), $fields);
		$tree = [[
			'type' => 'query',
			'content' => ['source' => 'objects', 'objectType' => '', 'limit' => 10],
			'style' => ['base' => []],
			'children' => [[
				'type' => 'heading',
				'content' => ['level' => '3', 'text' => 'Fallback'],
				'style' => ['base' => []],
				'bindings' => ['text' => 'title'],
			], [
				'type' => 'heading',
				'content' => ['level' => '4', 'text' => 'Fallback'],
				'style' => ['base' => []],
				'bindings' => ['text' => 'properties.summary'],
			]],
		]];

		$html = $renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('<span lang="fr-CA">Bonjour, </span>', $html);
		self::assertStringContainsString('<span lang="en-CA">&lt;img src=x onerror=alert(1)&gt;</span>', $html);
		self::assertStringContainsString('<span lang="en-GB">Colour</span>', $html);
		self::assertStringNotContainsString('<img', $html);
	}

	public function testQueryBindingFallsBackToStaticContentWhenUnresolved(): void
	{
		$renderer = $this->makeRenderer($this->makeSource([
			$this->makeObject('Row one'), // has no `slug` property
		]));

		$tree = [
			[
				'type' => 'query',
				'content' => ['source' => 'objects', 'objectType' => '', 'limit' => 10],
				'style' => ['base' => []],
				'children' => [
					[
						'type' => 'heading',
						'content' => ['level' => '3', 'text' => 'Static fallback'],
						'style' => ['base' => []],
						'bindings' => ['text' => 'slug'],
					],
				],
			],
		];

		$html = $renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		// Unresolvable binding (null) keeps the field's static content.
		self::assertStringContainsString('Static fallback', $html);
	}

	public function testBindingsMetadataIsEmittedInEditMode(): void
	{
		$tree = [[
			'type' => 'text',
			'content' => ['content' => '<p>Hi</p>'],
			'bindings' => ['content' => 'title'],
		]];

		$html = $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: true));

		self::assertStringContainsString('data-block-bindings=', $html);
		self::assertStringNotContainsString('data-block-bindings', $this->renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false)));
	}

	public function testSensitiveAndNonTextBindingsNeverOverlay(): void
	{
		$object = $this->makeObject('Visible title');
		$object->setProperty('password', 'hash-secret');
		$renderer = $this->makeRenderer($this->makeSource([$object]));

		$tree = [[
			'type' => 'query',
			'content' => ['source' => 'objects', 'objectType' => '', 'limit' => 10],
			'style' => ['base' => []],
			'children' => [
				// Sensitive accessor: must fall back to the static text.
				['type' => 'heading', 'content' => ['level' => '3', 'text' => 'Static A'], 'style' => ['base' => []], 'bindings' => ['text' => 'password']],
				// Select field (level) is not a bindable target: the tampered row value must not reach the tag name.
				['type' => 'heading', 'content' => ['level' => '3', 'text' => 'Static B'], 'style' => ['base' => []], 'bindings' => ['level' => 'title']],
			],
		]];

		$html = $renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		self::assertStringNotContainsString('hash-secret', $html);
		self::assertStringContainsString('Static A', $html);
		self::assertStringNotContainsString('Visible title', $html);
		self::assertStringContainsString('<h3 class="iikiti-block iikiti-block--heading iikiti-heading"', $html);
	}

	public function testInvalidHeadingLevelFallsBackToH2(): void
	{
		$html = $this->renderer->renderTree([[
			'type' => 'heading',
			'content' => ['level' => '2" onmouseover="x', 'text' => 'Hi'],
			'style' => ['base' => []],
		]], new BlockRenderContext(editorMode: false));

		self::assertStringNotContainsString('onmouseover', $html);
		self::assertStringContainsString('<h2 class="iikiti-block iikiti-block--heading iikiti-heading"', $html);
	}

	public function testEditorKeepsQueryChildTemplateWhenNoRows(): void
	{
		$renderer = $this->makeRenderer($this->makeSource([]));
		$tree = [[
			'type' => 'query',
			'content' => ['source' => 'objects', 'objectType' => '', 'limit' => 10],
			'style' => ['base' => []],
			'children' => [['type' => 'heading', 'content' => ['level' => '3', 'text' => 'Template'], 'style' => ['base' => []]]],
		]];

		$editorHtml = $renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: true));
		$publicHtml = $renderer->renderRegionTree($this->inContainer($tree), new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('data-block-item-children', $editorHtml);
		self::assertStringContainsString('Template', $editorHtml);
		self::assertStringContainsString('No results found.', $publicHtml);
		self::assertStringNotContainsString('Template', $publicHtml);
	}

	public function testFormBlocksRenderNativeSemanticElementsAndEditorMetadata(): void
	{
		$tree = $this->inContainer([[
			'id' => 'form-1',
			'type' => 'form',
			'content' => ['action' => '/send', 'method' => 'POST'],
			'children' => [[
				'id' => 'fieldset-1',
				'type' => 'fieldset',
				'children' => [
					['id' => 'legend-1', 'type' => 'legend', 'content' => ['text' => 'Profile']],
					['type' => 'input', 'content' => ['label' => 'Name', 'name' => 'name', 'type' => 'text']],
					['type' => 'textarea', 'content' => ['label' => 'Biography', 'name' => 'bio', 'rows' => 4]],
					['type' => 'select', 'content' => ['label' => 'Country', 'name' => 'country', 'options' => [['label' => 'Canada', 'value' => 'ca']]]],
					['type' => 'range', 'content' => ['label' => 'Rating', 'name' => 'rating', 'min' => 0, 'max' => 10, 'step' => 1, 'value' => 5]],
					['type' => 'checkbox', 'content' => ['label' => 'Subscribe', 'name' => 'subscribe', 'value' => 'yes', 'checked' => true]],
					['type' => 'radio', 'content' => ['label' => 'Option A', 'name' => 'choice', 'value' => 'a']],
					['type' => 'button', 'content' => ['text' => 'Action']],
					['type' => 'button', 'content' => ['text' => 'Send', 'type' => 'submit']],
				],
			]],
		]]);

		$publicHtml = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));
		$editorHtml = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: true));

		self::assertStringContainsString('<form class="iikiti-block iikiti-block--form iikiti-block-id--form-1" action="/send" method="post" data-block-children>', $publicHtml);
		self::assertStringContainsString('<fieldset class="iikiti-block iikiti-block--fieldset iikiti-block-id--fieldset-1" data-block-children><legend class="iikiti-block iikiti-block--legend iikiti-block-id--legend-1">Profile
</legend>', $publicHtml);
		self::assertStringContainsString('<input type="text" name="name">', $publicHtml);
		self::assertStringContainsString('<textarea rows="4" name="bio"></textarea>', $publicHtml);
		self::assertStringContainsString('<option value="ca">Canada</option>', $publicHtml);
		self::assertStringContainsString('<input type="range" name="rating" min="0" max="10" step="1" value="5">', $publicHtml);
		self::assertStringContainsString('<input type="checkbox" name="subscribe" value="yes" checked>', $publicHtml);
		self::assertStringContainsString('<input type="radio" name="choice" value="a">', $publicHtml);
		self::assertStringContainsString('<button type="button" class="iikiti-block iikiti-block--button">Action</button>', $publicHtml);
		self::assertStringContainsString('<button type="submit" class="iikiti-block iikiti-block--button">Send</button>', $publicHtml);
		self::assertStringNotContainsString('data-block-id', $publicHtml);
		self::assertStringContainsString('data-block-id="form-1"', $editorHtml);
		self::assertStringContainsString('data-block-children', $editorHtml);
	}

	public function testButtonDefaultsToButtonAndCanSubmitInsideAnyContainer(): void
	{
		$tree = $this->inContainer([
			['type' => 'button', 'content' => ['text' => 'Open']],
			['type' => 'button', 'content' => ['text' => 'Send', 'type' => 'submit']],
		]);

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('<button type="button" class="iikiti-block iikiti-block--button">Open</button>', $html);
		self::assertStringContainsString('<button type="submit" class="iikiti-block iikiti-block--button">Send</button>', $html);
	}

	public function testFormActionAndInputMarkupRejectUnsafeValuesAndEscapeText(): void
	{
		$tree = $this->inContainer([[
			'type' => 'form',
			'content' => ['action' => 'javascript:alert(1)', 'method' => 'delete'],
			'element' => ['attributes' => [['name' => 'action', 'value' => 'javascript:alert(2)'], ['name' => 'method', 'value' => 'delete']]],
			'children' => [[
				'type' => 'input',
				'content' => ['type' => 'submit" onfocus="alert(1)', 'label' => '<img src=x onerror=alert(1)>', 'name' => 'field', 'value' => '<script>bad</script>'],
			], [
				'type' => 'select',
				'content' => ['options' => [['label' => '<script>bad</script>', 'value' => 'x']], 'value' => 'x'],
			]],
		]]);

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('<form class="iikiti-block iikiti-block--form" method="post" data-block-children>', $html);
		self::assertStringNotContainsString('javascript:', $html);
		self::assertStringContainsString('<input type="text" name="field" value="&lt;script&gt;bad&lt;/script&gt;">', $html);
		self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
		self::assertStringContainsString('&lt;script&gt;bad&lt;/script&gt;</option>', $html);
		self::assertStringNotContainsString('<script>bad</script>', $html);
	}

	public function testStyleValuesRenderOnBlocksAndAtResponsiveBreakpoints(): void
	{
		$tree = $this->inContainer([[
			'id' => 'responsive-title',
			'type' => 'heading',
			'content' => ['level' => '2', 'text' => 'Responsive'],
			'style' => [
				'base' => ['width' => 320, 'fontSize' => '24', 'color' => '#123456'],
				'md' => ['width' => '80%', 'backgroundColor' => '#abcdef'],
			],
		]]);

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));

		self::assertStringNotContainsString('style="width:320px;color:#123456;"', $html);
		self::assertStringContainsString('.iikiti-block-id--responsive-title.iikiti-block-id--responsive-title{width:320px;font-size:24px;color:#123456}', $html);
		self::assertStringContainsString('@media (min-width:768px){.iikiti-block-id--responsive-title.iikiti-block-id--responsive-title{width:80%;background-color:#abcdef}}', $html);
	}

	public function testWidgetCustomCssIsScopedResponsiveAndCannotCloseItsStyleElement(): void
	{
		$tree = $this->inContainer([[
			'id' => 'card-css',
			'type' => 'text',
			'content' => ['content' => 'Card'],
			'style' => [
				'base' => [
					'customCss' => 'color: red; content: "</style><script>alert(1)</script>"; &:hover { color: blue; }',
					'customCssCompiled' => '.iikiti-custom-css-scope-placeholder{color:red}',
				],
				'md' => ['customCss' => 'font-weight: bold;', 'customCssCompiled' => '.iikiti-custom-css-scope-placeholder{font-weight:bold}'],
			],
		]]);

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('.iikiti-block-id--card-css.iikiti-block-id--card-css{color:red;content:"\\3C /style><script>alert(1)</script>";&:hover{color:blue}}', $html);
		self::assertStringContainsString('@media(min-width: 768px){.iikiti-block-id--card-css.iikiti-block-id--card-css{font-weight:bold}}', $html);
		self::assertStringNotContainsString('</style><script>', $html);

		$editorHtml = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: true));
		self::assertStringNotContainsString('customCssCompiled', $editorHtml);
	}

	public function testIconCustomCssTargetsTheWidgetRootInEditor(): void
	{
		$tree = $this->inContainer([[
			'id' => 'icon-css',
			'type' => 'icon',
			'content' => ['name' => 'layout-dashboard', 'renderer' => 'svg'],
			'style' => ['base' => ['customCss' => 'background: red;']],
		]]);

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));

		self::assertStringContainsString('.iikiti-block-id--icon-css.iikiti-block-id--icon-css{background:red}', $html);
		self::assertStringNotContainsString('>.iikiti-icon-block{background:red}', $html);
	}

	public function testEditorReloadCustomCssUsesTheHydratedBlockId(): void
	{
		$tree = $this->inContainer([[
			'id' => 'icon-preview',
			'type' => 'icon',
			'content' => ['name' => 'layout-dashboard', 'renderer' => 'svg'],
			'style' => ['base' => ['customCss' => 'background: red;']],
		]]);

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: true));

		self::assertStringContainsString('data-block-id="icon-preview"', $html);
		self::assertStringContainsString('<style data-iikiti-custom-css>[data-block-id=icon-preview] .iikiti-icon-block{background:red}</style>', $html);
	}

	public function testEditorKeepsWidgetCustomCssInAnUpdatableOwnedStylesheet(): void
	{
		$collector = new CustomCssCollector();
		$context = new BlockRenderContext(editorMode: true, customCssCollector: $collector);
		$this->renderer->renderRegionTree([[
			'id' => 'icon-preview',
			'type' => 'icon',
			'content' => ['name' => 'box', 'renderer' => 'svg'],
			'style' => ['base' => ['customCss' => 'background:red;']],
		]], $context);

		self::assertSame(
			'<style id="iikiti-custom-css-block-icon-preview" data-iikiti-custom-css>[data-block-id=icon-preview] .iikiti-icon-block{background:red}</style>',
			$collector->stylesheets(),
		);
	}

	public function testInvalidStyleValuesAreOmittedFromInlineAndResponsiveCss(): void
	{
		$tree = $this->inContainer([[
			'id' => 'unsafe-style',
			'type' => 'text',
			'content' => ['content' => 'Safe'],
			'style' => [
				'base' => ['color' => 'red;position:fixed', 'backgroundColor' => 'red</style><script>alert(1)</script>'],
				'xl' => ['boxShadow' => 'none;}</style><script>alert(1)</script>'],
			],
		]]);

		$html = $this->renderer->renderRegionTree($tree, new BlockRenderContext(editorMode: false));

		self::assertStringNotContainsString('red;position:fixed', $html);
		self::assertStringNotContainsString('</style><script>', $html);
		self::assertStringNotContainsString('alert(1)', $html);
		self::assertStringContainsString('Safe', $html);
	}
}
