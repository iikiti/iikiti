<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use Doctrine\Common\Collections\ArrayCollection;
use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Preview\PreviewRenderContext;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Filters\InlineAssetMinificationOptionsResolver;
use iikiti\CMS\Profiler\ProfilerQueryDiagnostics;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Response\Composition\DomHtmlResponse;
use iikiti\CMS\Response\Composition\HtmlFragmentComposer;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\CustomCssCollector;
use iikiti\CMS\Web\BlockEditor\Render\RenderCacheTagCollector;
use iikiti\CMS\Web\BlockEditor\Schema\BlockSchemaRegistry;
use iikiti\CMS\Web\BlockEditor\Schema\BlockStructuredDataCollector;
use iikiti\CMS\Web\Fragment\PageFragmentResult;
use iikiti\CMS\Web\Template\TemplateRenderer;
use iikiti\CMS\Web\Template\TemplateResolutionContext;
use iikiti\CMS\Web\Template\TemplateResolver;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Renders a live front-end page through the template/block pipeline.
 *
 * Used by HomeController (no object, `home` context) and ObjectController
 * (an object page, e.g. a Page). It selects published trees for visitors and
 * draft trees for editors, merges in the object's dynamic-block content, and
 * injects the editor bootstrap config (via {@see FrontendConfigProvider}) when
 * the visitor is authorised.
 */
final class PageRendering
{
	/**
	 * @param iterable<PageRenderContributorInterface>            $renderContributors
	 * @param iterable<EditorSettingsContextContributorInterface> $settingsContributors
	 * @param iterable<PagePostRenderContributorInterface>        $postRenderContributors
	 */
	public function __construct(
		private readonly \iikiti\CMS\Web\Icon\IconFontAssets $iconFontAssets,
		private readonly TemplateResolver $resolver,
		private readonly TemplateRenderer $templateRenderer,
		private readonly FrontendConfigProvider $configProvider,
		private readonly EditorSettingsManager $settingsManager,
		private readonly CustomCssCompilerInterface $customCssCompiler,
		private readonly Security $security,
		private readonly Environment $twig,
		private readonly InlineAssetMinificationOptionsResolver $inlineAssetOptions,
		#[AutowireIterator('iikiti.cms.page_render_contributor')]
		private readonly iterable $renderContributors = [],
		#[AutowireIterator('iikiti.cms.editor_settings_contributor')]
		private readonly iterable $settingsContributors = [],
		private readonly ?EditingModeResolver $editingModeResolver = null,
		private readonly ?RequestCacheTagCollector $requestCacheTags = null,
		private readonly ?ProfilerTimer $timer = null,
		private readonly ?ReleasePreviewContext $releasePreview = null,
		private readonly ?BlockSchemaRegistry $blockSchemas = null,
		private readonly ?BlockStructuredDataCollector $blockStructuredData = null,
		#[AutowireIterator('iikiti.cms.page_post_render_contributor')]
		private readonly iterable $postRenderContributors = [],
	) {
	}

	public function render(Request $request, ?DbObject $object = null, bool $home = false): Response
	{
		$state = $this->prepareRenderState($request, $object, $home);
		$template = $state['template'];
		$renderContext = $state['render_context'];
		$customCss = $state['custom_css'];
		$collected = $this->collectRenderContributions($request, $state);
		$state = $collected['state'];
		$layout = $this->baseLayout($request, $state, preCollected: $collected);
		$composer = new HtmlFragmentComposer($layout);
		$this->templateRenderer->renderIntoDocument(
			$template,
			$renderContext,
			$state['region_trees'],
			$composer,
			'template[data-iikiti-fragment="page"]',
			resolutionContext: $state['resolution_context'],
		);

		$fontPaths = $this->iconFontAssets->shouldLink($state['can_edit']) ?
			$this->iconFontAssets->getStylesheetPaths() :
			[];
		$iconFont = [] !== $fontPaths ?
			$this->twig->render('base/_icon_font_link.twig', ['iikiti_icon_font_paths' => $fontPaths]) :
			'';
		$composer->insertIntoPlaceholder('template[data-iikiti-fragment="icon-font"]', $iconFont);

		$composer->insertIntoPlaceholder('template[data-iikiti-fragment="custom-css"]', $this->customCssHtml($customCss, $state['editor_mode']));
		$pageFonts = $this->runPostRenderContributors($request, $state, static fn (): string => $composer->render());
		$composer->insertIntoPlaceholder('template[data-iikiti-fragment="page-fonts"]', $pageFonts);
		if (null !== $renderContext->renderCacheTags) {
			$this->requestCacheTags?->merge($renderContext->renderCacheTags);
		}

		return new DomHtmlResponse($composer->indexedDocument());
	}

	public function renderPreview(Request $request, PreviewRenderContext $preview): Response
	{
		$object = 'template' === $preview->objectType || 'site_home' === $preview->objectType ? null : $preview->targetObject;
		$home = 'site_home' === $preview->objectType;
		$state = $this->prepareRenderState($request, $object, $home, preview: $preview);
		$collected = $this->collectRenderContributions($request, $state);
		$state = $collected['state'];
		$layout = $this->baseLayout($request, $state, preCollected: $collected);
		$composer = new HtmlFragmentComposer($layout);
		$this->templateRenderer->renderIntoDocument(
			$state['template'],
			$state['render_context'],
			$state['region_trees'],
			$composer,
			'template[data-iikiti-fragment="page"]',
			resolutionContext: $state['resolution_context'],
		);
		$composer->insertIntoPlaceholder('template[data-iikiti-fragment="icon-font"]', '');
		$composer->insertIntoPlaceholder('template[data-iikiti-fragment="custom-css"]', $this->customCssHtml($state['custom_css'], false));
		$pageFonts = $this->runPostRenderContributors($request, $state, static fn (): string => $composer->render());
		$composer->insertIntoPlaceholder('template[data-iikiti-fragment="page-fonts"]', $pageFonts);

		return new DomHtmlResponse($composer->indexedDocument());
	}

	/** @return array<string,mixed> */
	public function renderPreviewManifest(Request $request, PreviewRenderContext $preview, bool $inlineMain = false): array
	{
		$object = 'template' === $preview->objectType || 'site_home' === $preview->objectType ? null : $preview->targetObject;
		$home = 'site_home' === $preview->objectType;
		$state = $this->prepareRenderState($request, $object, $home, preview: $preview);
		$manifest = $this->templateRenderer->renderManifest(
			$state['template'],
			$state['render_context'],
			$state['region_trees'],
			$state['resolution_context'],
		);
		$collected = $this->collectRenderContributions($request, $state);
		$state = $collected['state'];
		$pageFonts = $this->runPostRenderContributors($request, $state, null);
		$html = $this->baseLayout($request, $state, [
			'iikiti_use_fragment_composer' => false,
			'iikiti_custom_css_placeholder' => true,
			'iikiti_page_body' => $manifest['html'],
			'iikiti_icon_font' => false,
			'iikiti_icon_font_paths' => [],
			'iikiti_page_fonts' => $pageFonts,
		], preCollected: $collected);

		$result = [
			'html' => $html,
			'styles' => $state['custom_css']->fragments(false),
			'editor_mode' => false,
			'restricted' => true,
			'revision' => $manifest['revision'],
			'fragments' => $manifest['fragments'],
			'inline_asset_minification' => $this->inlineAssetOptions->resolve($request, $preview->site)->toArray(),
		];
		if ($inlineMain) {
			$inlined = $this->renderInlineMainFragment($state, $manifest, $manifest['revision'], previewMode: true);
			if (null !== $inlined) {
				$result['main_fragment'] = $inlined;
			}
		}

		return $result;
	}

	public function renderPreviewFragment(Request $request, PreviewRenderContext $preview, string $kind, string $id, ?string $expectedRevision = null): ?PageFragmentResult
	{
		$object = 'template' === $preview->objectType || 'site_home' === $preview->objectType ? null : $preview->targetObject;
		$home = 'site_home' === $preview->objectType;
		$state = $this->prepareRenderState($request, $object, $home, includePageStyles: false, forFragment: true, preview: $preview);

		return $this->templateRenderer->renderFragment(
			$state['template'],
			$state['render_context'],
			$state['region_trees'],
			$kind,
			$id,
			$state['resolution_context'],
			$expectedRevision,
		);
	}

	/**
	 * Returns a server-rendered layout skeleton and fixed API fragment descriptors.
	 *
	 * @return array{html:string,styles:list<array{id:?string,css:string}>,editor_mode:bool,revision:string,fragments:list<array{kind:string,id:string,role:string,slot:string}>,inline_asset_minification:array{css_minify:bool,js_minify:bool,js_uglify:bool}}
	 */
	public function renderManifest(Request $request, ?DbObject $object = null, bool $home = false, bool $inlineMain = false): array
	{
		$state = $this->prepareRenderState($request, $object, $home);
		$manifest = $this->templateRenderer->renderManifest(
			$state['template'],
			$state['render_context'],
			$state['region_trees'],
			$state['resolution_context'],
		);
		$fontPaths = $this->iconFontAssets->shouldLink($state['can_edit']) ?
			$this->iconFontAssets->getStylesheetPaths() :
			[];
		$collected = $this->collectRenderContributions($request, $state);
		$state = $collected['state'];
		$pageFonts = $this->runPostRenderContributors($request, $state, null);
		// Render the layout skeleton directly with Twig instead of parsing and
		// re-serializing a temporary HTMLDocument on the API side.
		$html = $this->baseLayout($request, $state, [
			'iikiti_use_fragment_composer' => false,
			'iikiti_custom_css_placeholder' => true,
			'iikiti_page_body' => $manifest['html'],
			'iikiti_icon_font' => [] !== $fontPaths,
			'iikiti_icon_font_paths' => $fontPaths,
			'iikiti_page_fonts' => $pageFonts,
		], preCollected: $collected);
		if (null !== $state['render_context']->renderCacheTags) {
			$this->requestCacheTags?->merge($state['render_context']->renderCacheTags);
		}

		$result = [
			'html' => $html,
			'styles' => $state['custom_css']->fragments($state['editor_mode']),
			'editor_mode' => $state['editor_mode'],
			'revision' => $manifest['revision'],
			'fragments' => array_map(
				static fn (array $fragment): array => $fragment + [
					'kind' => (string) ($fragment['kind'] ?? ''),
					'id' => (string) ($fragment['id'] ?? ''),
					'role' => (string) ($fragment['role'] ?? ''),
					'slot' => (string) ($fragment['slot'] ?? ''),
				],
				$manifest['fragments']
			),
			'inline_asset_minification' => $this->inlineAssetOptions->resolve(
				$request,
				SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null,
			)->toArray(),
		];
		if ($inlineMain) {
			$inlined = $this->renderInlineMainFragment($state, $manifest, $manifest['revision'], previewMode: false);
			if (null !== $inlined) {
				$result['main_fragment'] = $inlined;
			}
		}

		return $result;
	}

	/**
	 * Renders `@main` inline using the already-prepared state when the manifest
	 * contains a `region` descriptor with role `main` (respecting widget-split
	 * `@main` where no `region` descriptor is emitted). Uses isolated CSS and
	 * edge-tag collectors so manifest styles are never duplicated.
	 *
	 * @param array<string,mixed>                                                    $state
	 * @param array{html:string,revision:string,fragments:list<array<string,mixed>>} $manifest
	 *
	 * @return array<string,mixed>|null
	 */
	private function renderInlineMainFragment(array $state, array $manifest, string $revision, bool $previewMode): ?array
	{
		$hasMainRegion = false;
		foreach ($manifest['fragments'] as $fragment) {
			if (($fragment['kind'] ?? null) === 'region' && ($fragment['role'] ?? null) === 'main') {
				$hasMainRegion = true;
				break;
			}
		}
		if (!$hasMainRegion) {
			return null;
		}

		/** @var BlockRenderContext $baseContext */
		$baseContext = $state['render_context'];
		$mainCss = new CustomCssCollector();
		$mainTags = new RenderCacheTagCollector();
		$mainContext = $baseContext->withCollectors($mainCss, $mainTags);

		$fragment = $this->templateRenderer->renderFragment(
			$state['template'],
			$mainContext,
			$state['region_trees'],
			'region',
			'@main',
			$state['resolution_context'],
			$revision,
		);
		if (null === $fragment || false === ($fragment->metadata['found'] ?? true)) {
			return null;
		}

		$edge = ($previewMode || $baseContext->editorMode) ?
			['cacheable' => false, 'tags' => [], 'maxAge' => null] :
			$mainTags->toEdgeMetadata()->toArray();
		if (!$previewMode && !$baseContext->editorMode) {
			$this->requestCacheTags?->merge($mainTags);
		}

		return [
			'found' => true,
			'id' => $fragment->metadata['id'],
			'revision' => $fragment->metadata['revision'],
			'html' => $fragment->fragment->html,
			'styles' => $fragment->fragment->styles,
			'edge' => $edge,
		];
	}

	public function renderFragment(Request $request, ?DbObject $object, bool $home, string $kind, string $id, ?string $expectedRevision = null): ?PageFragmentResult
	{
		$state = $this->prepareRenderState($request, $object, $home, includePageStyles: false, forFragment: true);

		$result = $this->templateRenderer->renderFragment(
			$state['template'],
			$state['render_context'],
			$state['region_trees'],
			$kind,
			$id,
			$state['resolution_context'],
			$expectedRevision,
		);
		if (null !== $state['render_context']->renderCacheTags) {
			$this->requestCacheTags?->merge($state['render_context']->renderCacheTags);
		}

		return $result;
	}

	/**
	 * @return array{
	 *   template:Template,
	 *   resolution_context:TemplateResolutionContext,
	 *   render_context:BlockRenderContext,
	 *   region_trees:array<string,list<array<string,mixed>>>,
	 *   custom_css:CustomCssCollector,
	 *   editor_mode:bool,
	 *   can_edit:bool,
	 *   config:array<string,mixed>|null,
	 *   site:Site|null,
	 *   object:DbObject|null,
	 *   scope_classes:list<string>,
	 *   preview_context?:PreviewRenderContext|null,
	 * }
	 */
	private function prepareRenderState(Request $request, ?DbObject $object, bool $home, bool $includePageStyles = true, bool $forFragment = false, ?PreviewRenderContext $preview = null): array
	{
		$run = fn (): array => $this->doPrepareRenderState($request, $object, $home, $includePageStyles, $forFragment, $preview);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.render.prepare_state', $run, 'iikiti.render') :
			$run();
	}

	/**
	 * @return array{
	 *   template:Template,
	 *   resolution_context:TemplateResolutionContext,
	 *   render_context:BlockRenderContext,
	 *   region_trees:array<string,list<array<string,mixed>>>,
	 *   custom_css:CustomCssCollector,
	 *   editor_mode:bool,
	 *   can_edit:bool,
	 *   config:array<string,mixed>|null,
	 *   site:Site|null,
	 *   object:DbObject|null,
	 *   scope_classes:list<string>,
	 *   preview_context?:PreviewRenderContext|null,
	 * }
	 */
	private function doPrepareRenderState(Request $request, ?DbObject $object, bool $home, bool $includePageStyles = true, bool $forFragment = false, ?PreviewRenderContext $preview = null): array
	{
		$site = null !== $preview ? $preview->site : (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		$resolutionContext = new TemplateResolutionContext(
			site: $site,
			object: $object,
			objectType: null === $object ? null : $object::class,
			home: $home,
		);
		$template = ('template' === $preview?->objectType && $preview->targetObject instanceof Template) ?
			$preview->targetObject :
			($this->resolver->resolve($resolutionContext) ?? $this->defaultTemplate());
		if (true === $request->attributes->get(ProfilerQueryDiagnostics::RENDER_CONTEXT_ENABLED_ATTRIBUTE)) {
			$request->attributes->set(
				ProfilerQueryDiagnostics::RENDER_CONTEXT_ATTRIBUTE,
				$this->pageTemplateProfilerContext($request, $template),
			);
		}
		$releaseOverlay = (null === $preview && true === $this->releasePreview?->isActive()) ?
			$this->releasePreview->getOverlay() :
			null;
		$releaseLink = null !== $releaseOverlay ? $this->releasePreview->getLink() : null;
		if (null !== $releaseOverlay && null !== $releaseLink && null !== $site) {
			$templateId = null !== $template->getId() ? (int) $template->getId() : 0;
			$templateSnap = $templateId > 0 ? $releaseOverlay->getObjectSnapshot('template', $templateId) : null;
			$homeSnap = $home && null !== $site->getId() ? $releaseOverlay->getObjectSnapshot('site_home', (int) $site->getId()) : null;
			$objectSnap = null;
			if (null !== $object && null !== $object->getId()) {
				$objId = (int) $object->getId();
				$shortType = strtolower(new \ReflectionClass($object)->getShortName());
				$objectSnap = $releaseOverlay->getObjectSnapshot($shortType, $objId) ??
					(null !== $object->getType() ? $releaseOverlay->getObjectSnapshot($object->getType(), $objId) : null);
			}
			$preview = new PreviewRenderContext(
				link: new \iikiti\CMS\Entity\Content\ContentPreviewLink(
					tokenId: $releaseLink->getTokenId(),
					siteId: (int) ($site->getId() ?? 0),
					objectType: $home ? 'site_home' : (null !== $object ? strtolower(new \ReflectionClass($object)->getShortName()) : 'page'),
					objectId: null !== $object && null !== $object->getId() ? (int) $object->getId() : (int) ($site->getId() ?? 0),
					mode: 'draft',
					expiresAt: $releaseLink->getExpiresAt(),
					stateSalt: $releaseLink->getStateSalt(),
					label: $releaseLink->getLabel(),
				),
				objectType: $home ? 'site_home' : (null !== $object ? strtolower(new \ReflectionClass($object)->getShortName()) : 'page'),
				objectId: null !== $object && null !== $object->getId() ? (int) $object->getId() : (int) ($site->getId() ?? 0),
				targetObject: $object,
				site: $site,
				templateBlocksOverride: $templateSnap?->blocks,
				templateSettingsOverride: $templateSnap?->settings,
				objectBlocksOverride: $objectSnap?->blocks,
				objectSettingsOverride: $objectSnap?->settings,
				homeSettingsOverride: $homeSnap?->settings,
			);
		}
		$user = null !== $preview ? null : $this->security->getUser();
		$canEdit = null === $preview && $user instanceof User && $this->configProvider->canEdit($user);
		$editorMode = null === $preview && $canEdit && $request->query->has('edit');
		$rawContentLocale = $editorMode ? $request->query->get('contentLocale') : $request->getLocale();
		$contentLocale = null;
		if (is_string($rawContentLocale) && '' !== trim($rawContentLocale)) {
			try {
				$parsedLocale = LocaleTag::tryFromString(trim($rawContentLocale));
			} catch (\InvalidArgumentException) {
				$parsedLocale = null;
			}
			$contentLocale = $parsedLocale?->getTag();
		}
		$settingsContext = null === $preview && !$forFragment && $canEdit ?
			$this->settingsContext($object, $template, $user, $home, $site, $request) :
			null;
		if (is_array($settingsContext)) {
			$settingsContext['contentLocale'] = $editorMode ? $contentLocale : null;
			$settingsContext['supportedLocales'] = array_map(
				static fn (LocaleTag $t): string => (string) $t,
				$site instanceof Site ? ($site->getSupportedContentLocales() ?? []) : [],
			);
		}
		$isLocalizedPageEdit = $editorMode && $object instanceof Page && null !== $contentLocale;
		$editorTargetContextType = $isLocalizedPageEdit ? 'object' : 'template';
		$editorTargetContextId = $isLocalizedPageEdit ? (int) ($object->getId() ?? 0) : (int) ($template->getId() ?? 0);
		$editorTargetVersion = $isLocalizedPageEdit ? $object->getDynamicVersion() : $template->getDraftVersion();
		$editorTargetEpochSource = $isLocalizedPageEdit ? $object : $template;
		if (is_array($settingsContext) && null !== $this->editingModeResolver) {
			$settingsContext['editingMode'] = $this->editingModeResolver->resolveForTarget($editorTargetEpochSource, $site)->toArray();
		}
		$config = null === $preview && !$forFragment && $canEdit ?
			$this->configProvider->build(
				contextId: $editorTargetContextId,
				contextType: $editorTargetContextType,
				user: $user,
				// The current draft version — the editor echoes it back as
				// `If-Match` on save; a missing version would 409 every save.
				version: $editorTargetVersion,
				settingsContext: $settingsContext ?? [],
				epoch: (int) (is_numeric($rawEpoch = $editorTargetEpochSource->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue()) ? $rawEpoch : 0),
			) :
			null;
		$blocksDraft = $template->getBlocksDraft();
		$blocks = $template->getBlocks();
		$regionTrees = (null !== $preview && null !== $preview->templateBlocksOverride) ?
			$preview->templateBlocksOverride :
			($editorMode && null !== $blocksDraft && [] !== $blocksDraft ? $blocksDraft : (null !== $blocks && [] !== $blocks ? $blocks : []));
		if (null === $preview && $object instanceof Page && null !== $contentLocale) {
			$localizedTree = $object->getDynamicBlocksForLocale($contentLocale, $editorMode);
			if (is_array($localizedTree) && [] !== $localizedTree) {
				$regionIds = [];
				foreach ($template->getRegions() as $region) {
					if (is_string($region['id'] ?? null) && '' !== $region['id']) {
						$regionIds[$region['id']] = true;
					}
				}
				if ([] === $regionIds) {
					$regionIds['main'] = true;
				}
				foreach ($localizedTree as $regionKey => $regionNodes) {
					if (isset($regionIds[$regionKey])) {
						$regionTrees[$regionKey] = $regionNodes;
					}
				}
			}
		}
		$customCss = new CustomCssCollector();
		$pageSettings = null !== $preview && $object instanceof Page ?
			($preview->objectSettingsOverride ?? $this->settingsManager->publishedSettings($object)) :
			(!$forFragment && $object instanceof Page ?
				($editorMode && 'page' === ($settingsContext['type'] ?? null) ?
					$settingsContext['values'] :
					$this->settingsManager->publishedSettings($object)) :
				[]);
		$publishedPageSettings = !$forFragment && $object instanceof Page && !$editorMode ? $pageSettings : [];
		$publishedHomeSettings = null !== $preview && $home && null === $object ?
			($preview->homeSettingsOverride ?? $this->settingsManager->publishedSettings($site)) :
			(!$forFragment && $home && null === $object && null !== $site && !$editorMode ?
				$this->settingsManager->publishedSettings($site) :
				[]);
		if ($includePageStyles) {
			$templateSettings = (null !== $preview && null !== $preview->templateSettingsOverride) ?
				$preview->templateSettingsOverride :
				($editorMode && 'template' === ($settingsContext['type'] ?? null) ?
					$settingsContext['values'] :
					$this->settingsManager->publishedSettings($template));
			$templateId = null !== $template->getId() ? (int) $template->getId() : null;
			$this->appendCustomCss(
				$customCss,
				$templateSettings,
				$this->scopeClass('template', $templateId),
				$editorMode ? $this->customCssStyleId('template', $templateId) : null,
			);
			if ($object instanceof Page) {
				$pageId = null !== $object->getId() ? (int) $object->getId() : null;
				$this->appendCustomCss(
					$customCss,
					$pageSettings,
					$this->scopeClass('page', $pageId),
					$editorMode ? $this->customCssStyleId('page', $pageId) : null,
				);
			}
		}

		$renderCacheTags = new RenderCacheTagCollector();
		if (null !== $site && null !== $site->getId()) {
			$this->requestCacheTags?->addSite($site->getId());
		}
		if (null !== $object && null !== $object->getId()) {
			$this->requestCacheTags?->addObject($object->getId());
			$unpublishAt = $object->getUnpublishAt();
			if (null !== $unpublishAt) {
				$remaining = $unpublishAt->getTimestamp() - time();
				if ($remaining > 0) {
					$this->requestCacheTags?->capMaxAge(max(1, $remaining));
				}
			}
		}
		if (null !== $template->getId()) {
			$this->requestCacheTags?->addObject($template->getId());
		}

		$renderContext = new BlockRenderContext(
			editorMode: $editorMode,
			canEdit: $canEdit,
			site: $site,
			object: $object,
			request: $request,
			dynamicBlocks: (null !== $preview && null !== $preview->objectBlocksOverride) ?
				$preview->objectBlocksOverride :
				$this->dynamicBlocksFor($object, $editorMode, $contentLocale),
			customCssCollector: $customCss,
			renderCacheTags: $renderCacheTags,
			previewMode: null !== $preview,
			previewAt: $preview?->previewAt,
		);

		if (!$editorMode && !$forFragment && null !== $this->blockSchemas && null !== $this->blockStructuredData) {
			$this->blockStructuredData->reset();
			$this->blockSchemas->collectFromRegionTrees(
				$regionTrees,
				$site,
				$object,
				$this->blockStructuredData,
				$renderContext->dynamicBlocks,
			);
		}

		$routeKind = $home ? 'home' : ($object instanceof Page ? 'page' : ($object instanceof CustomContentEntry ? 'custom_content' : 'page'));
		$routeMeta = [];
		if ($object instanceof CustomContentEntry) {
			$routeMeta['contentTypeSlug'] = $object->getContentTypeSlug();
		}

		$this->twig->addGlobal('iikiti_can_edit', $canEdit);
		$this->twig->addGlobal('iikiti_editor_mode', $editorMode);
		$this->twig->addGlobal('iikiti_config', $forFragment ? null : $config);

		return [
			'template' => $template,
			'resolution_context' => $resolutionContext,
			'render_context' => $renderContext,
			'region_trees' => $regionTrees,
			'custom_css' => $customCss,
			'editor_mode' => $editorMode,
			'preview_context' => $preview,
			'can_edit' => $canEdit,
			'config' => $config,
			'site' => $site,
			'object' => $object,
			'home' => $home,
			'route_kind' => $routeKind,
			'route_meta' => $routeMeta,
			'block_structured_data' => (!$editorMode && !$forFragment) ? ($this->blockStructuredData?->all() ?? []) : [],
			'published_page_settings' => $publishedPageSettings,
			'published_home_settings' => $publishedHomeSettings,
			'scope_classes' => array_values(array_filter([
				$this->scopeClass('template', null !== $template->getId() ? (int) $template->getId() : null),
				$object instanceof Page ? $this->scopeClass('page', null !== $object->getId() ? (int) $object->getId() : null) : null,
			], static fn (?string $class): bool => null !== $class && '' !== $class)),
		];
	}

	private function pageTemplateProfilerContext(Request $request, Template $template): string
	{
		$title = trim((string) $template->getTitle());
		if ('' === $title) {
			$title = null !== $template->getId() ? sprintf('template #%d', $template->getId()) : 'default template';
		}

		return sprintf('Page "%s" | Template "%s" | Twig "%s"', $request->getPathInfo(), $title, $template->getLayout());
	}

	/**
	 * @param array<string,mixed>      $state
	 * @param array<string,mixed>      $overrides
	 * @param array<string,mixed>|null $preCollected
	 */
	private function baseLayout(Request $request, array $state, array $overrides = [], ?array $preCollected = null): string
	{
		$run = fn (): string => $this->doBaseLayout($request, $state, $overrides, $preCollected);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.render.base_layout', $run, 'iikiti.render') :
			$run();
	}

	/**
	 * @param array<string,mixed>      $state
	 * @param array<string,mixed>      $overrides
	 * @param array<string,mixed>|null $preCollected
	 */
	private function doBaseLayout(Request $request, array $state, array $overrides = [], ?array $preCollected = null): string
	{
		$collected = $preCollected ?? $this->collectRenderContributions($request, $state);
		$config = $state['config'];
		$previewContext = $state['preview_context'] ?? null;
		$pageLocale = $this->publicLocale($request);
		$context = [
			'doc' => ['title' => $collected['title'] ?? ($state['template']->getTitle() ?? 'iikiti')],
			'iikiti_page_locale' => $pageLocale,
			'iikiti_page_dir' => LocaleTag::tryFromString(str_replace('_', '-', $pageLocale))?->getTextDirection() ?? 'ltr',
			'iikiti_page_body' => '',
			'iikiti_editor_noindex' => (bool) $state['editor_mode'] || null !== $previewContext,
			'iikiti_use_fragment_composer' => true,
			'iikiti_editor_mode' => $state['editor_mode'],
			'iikiti_can_edit' => $state['can_edit'],
			'iikiti_config' => $config,
			'iikiti_config_json' => null !== $config && [] !== $config ? json_encode(
				$config,
				JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
			) : null,
			'iikiti_icon_font' => false,
			'iikiti_icon_font_paths' => [],
			'iikiti_scope_classes' => $state['scope_classes'],
			'iikiti_custom_css' => '',
			'iikiti_page_fonts' => '',
			'iikiti_head_html' => $collected['headHtml'],
			'iikiti_body_classes' => array_values(array_unique($collected['bodyClasses'])),
			'iikiti_body_before' => $collected['bodyBefore'],
			'iikiti_body_after' => $collected['bodyAfter'],
			'iikiti_json_blocks' => $collected['jsonBlocks'],
		];

		return $this->twig->render('base/layout.twig', array_replace($context, $collected['extraTemplateVars'], $overrides));
	}

	/**
	 * Collects `PageRenderContributorInterface` contributions once per render
	 * and merges their `templateVars` into the returned `state` so post-render
	 * contributors (e.g. `PageFontUsageAnalyzer`) see `design_token_fonts`.
	 *
	 * @param array<string,mixed> $state
	 *
	 * @return array{
	 *   state: array<string,mixed>,
	 *   title: ?string,
	 *   headHtml: list<string>,
	 *   bodyClasses: list<string>,
	 *   bodyBefore: list<string>,
	 *   bodyAfter: list<string>,
	 *   jsonBlocks: array<string,string>,
	 *   extraTemplateVars: array<string,mixed>
	 * }
	 */
	private function collectRenderContributions(Request $request, array $state): array
	{
		$previewContext = $state['preview_context'] ?? null;
		$title = null;
		$headHtml = [];
		$bodyClasses = [];
		$bodyBefore = [];
		if ($previewContext instanceof PreviewRenderContext) {
			$bodyBefore[] = $this->renderPreviewBanner($previewContext);
		}
		$bodyAfter = [];
		$jsonBlocks = [];
		$extraTemplateVars = [];
		$contributorState = $state;
		$runContributors = function () use ($request, $state, &$contributorState, &$title, &$headHtml, &$bodyClasses, &$bodyBefore, &$bodyAfter, &$jsonBlocks, &$extraTemplateVars): void {
			foreach ($this->renderContributors as $contributor) {
				$contribution = $contributor->contribute(
					$request,
					$state['site'],
					$state['object'],
					$state['template'],
					(bool) $state['editor_mode'],
					$contributorState,
				);
				if (null === $contribution) {
					continue;
				}
				if (null !== $contribution->title && '' !== trim($contribution->title)) {
					$title = $contribution->title;
				}
				array_push($headHtml, ...$contribution->headHtml);
				array_push($bodyClasses, ...$contribution->bodyClasses);
				array_push($bodyBefore, ...$contribution->bodyBefore);
				array_push($bodyAfter, ...$contribution->bodyAfter);
				foreach ($contribution->jsonBlocks as $blockId => $payload) {
					if (is_string($payload)) {
						$jsonBlocks[$blockId] = $payload;
					} else {
						$jsonBlocks[$blockId] = json_encode(
							$payload,
							JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
						);
					}
				}
				foreach ($contribution->templateVars as $key => $value) {
					$extraTemplateVars[$key] = $value;
					$contributorState[$key] = $value;
				}
				$contributorState['body_before'] = $bodyBefore;
			}
		};
		if (null !== $this->timer) {
			$this->timer->measure('iikiti.render.contributors', $runContributors, 'iikiti.render');
		} else {
			$runContributors();
		}

		return [
			'state' => $contributorState,
			'title' => $title,
			'headHtml' => $headHtml,
			'bodyClasses' => $bodyClasses,
			'bodyBefore' => $bodyBefore,
			'bodyAfter' => $bodyAfter,
			'jsonBlocks' => $jsonBlocks,
			'extraTemplateVars' => $extraTemplateVars,
		];
	}

	private function publicLocale(Request $request): string
	{
		try {
			return LocaleTag::tryFromString(str_replace('_', '-', $request->getLocale()))?->getTag() ?? 'en';
		} catch (\InvalidArgumentException) {
			return 'en';
		}
	}

	private function customCssHtml(CustomCssCollector $customCss, bool $editorMode): string
	{
		$customCssHtml = $editorMode ? $customCss->stylesheets() : $customCss->stylesheet();
		if (!$editorMode && '' !== $customCssHtml) {
			$customCssHtml = '<style id="iikiti-custom-css">'.$customCssHtml.'</style>';
		}

		return $customCssHtml;
	}

	/**
	 * @return array<string,list<array<string,mixed>>>
	 */
	private function dynamicBlocksFor(?DbObject $object, bool $draft, ?string $contentLocale = null): array
	{
		if (null === $object) {
			return [];
		}

		if ($object instanceof Page && null !== $contentLocale && '' !== $contentLocale) {
			return $object->getDynamicBlocksForLocale($contentLocale, $draft) ?? [];
		}

		$key = $draft ? 'dynamic_blocks_draft' : 'dynamic_blocks';
		$value = $object->getProperties()->get($key)?->getValue();

		return is_array($value) ? $value : [];
	}

	private function defaultTemplate(): Template
	{
		$template = new Template();
		$prop = new \ReflectionClass(DbObject::class)->getProperty('properties');
		$prop->setValue($template, new ArrayCollection());
		$template->setLayout(Template::DEFAULT_LAYOUT);
		// Only `main` is a fixed region; header, footer, sidebars and dialogs are shells.
		$template->setRegions([
			['id' => 'main', 'name' => 'Main content', 'role' => 'main', 'allowed_types' => []],
		]);

		return $template;
	}

	/**
	 * @return array{type:string,id:int,label:string,values:array<string,mixed>,version:int,hasDraft:bool,options:list<array<string,mixed>>,seoPreviewDefaults:array<string,mixed>}
	 */
	private function settingsContext(
		?DbObject $object,
		Template $template,
		?User $user,
		bool $home,
		?Site $site,
		Request $request,
	): array {
		$target = $object instanceof Page && $this->configProvider->canAccess($user, 'Page', 'write', $object) ? $object : $template;
		$targetType = $target instanceof Page ? 'page' : 'template';
		$state = $this->settingsManager->state($target);

		$context = [
			'type' => $targetType,
			'id' => (int) ($target->getId() ?? 0),
			'label' => 'page' === $targetType ? 'Page Settings' : 'Template Settings',
			'values' => $state['values'],
			'version' => $state['version'],
			'hasDraft' => $state['hasDraft'],
			'options' => [],
			'seoPreviewDefaults' => [],
		];

		foreach ($this->settingsContributors as $contributor) {
			$contributed = $contributor->contributeSettingsContext(
				$context,
				$object,
				$template,
				$user,
				$home,
				$site,
				$request,
				['target' => $target, 'state' => $state],
			);
			$context = [
				'type' => is_string($contributed['type'] ?? null) ? $contributed['type'] : $context['type'],
				'id' => is_int($contributed['id'] ?? null) ? $contributed['id'] : $context['id'],
				'label' => is_string($contributed['label'] ?? null) ? $contributed['label'] : $context['label'],
				'values' => is_array($contributed['values'] ?? null) ? $contributed['values'] : $context['values'],
				'version' => is_int($contributed['version'] ?? null) ? $contributed['version'] : $context['version'],
				'hasDraft' => is_bool($contributed['hasDraft'] ?? null) ? $contributed['hasDraft'] : $context['hasDraft'],
				'options' => is_array($contributed['options'] ?? null) ? array_values(array_filter($contributed['options'], 'is_array')) : $context['options'],
				'seoPreviewDefaults' => is_array($contributed['seoPreviewDefaults'] ?? null) ? $contributed['seoPreviewDefaults'] : $context['seoPreviewDefaults'],
			];
		}

		return $context;
	}

	/** @param array<string,mixed> $settings */
	private function appendCustomCss(CustomCssCollector $collector, array $settings, ?string $scopeClass, ?string $styleId = null): void
	{
		$source = $settings['customCss'] ?? null;
		if (null === $scopeClass || !is_string($source) || '' === trim($source)) {
			return;
		}

		try {
			$collector->append($this->customCssCompiler->compileScoped($source, 'body.'.$scopeClass), $styleId);
		} catch (\InvalidArgumentException) {
			// Invalid custom CSS remains editable but is omitted from the public stylesheet.
		}
	}

	private function scopeClass(string $type, ?int $id): ?string
	{
		return null !== $id && $id > 0 ? 'iikiti-'.$type.'-id--'.$id : null;
	}

	private function customCssStyleId(string $type, ?int $id): ?string
	{
		return null !== $id && $id > 0 ? 'iikiti-custom-css-preview-'.$type.'-'.$id : null;
	}

	/**
	 * Runs post-render contributors (e.g. dynamic font stylesheets/preloads).
	 * Serializes `$htmlProvider` lazily so pages with zero contributors pay no cost.
	 *
	 * @param array<string,mixed>      $state
	 * @param (\Closure():string)|null $htmlProvider
	 */
	private function runPostRenderContributors(Request $request, array $state, ?\Closure $htmlProvider): string
	{
		$contributors = [];
		foreach ($this->postRenderContributors as $contributor) {
			$contributors[] = $contributor;
		}
		if ([] === $contributors) {
			return '';
		}

		$run = static function () use ($contributors, $request, $state, $htmlProvider): string {
			$chunks = [];
			foreach ($contributors as $contributor) {
				$chunk = $contributor->contributeAfterRender(
					$request,
					$state['site'],
					$state['object'],
					$state['template'],
					(bool) $state['editor_mode'],
					$state,
					$htmlProvider,
				);
				if (null !== $chunk && '' !== trim($chunk)) {
					$chunks[] = $chunk;
				}
			}

			return implode("\n", $chunks);
		};

		return null !== $this->timer ?
			$this->timer->measure('iikiti.render.post_contributors', $run, 'iikiti.render') :
			$run();
	}

	private function renderPreviewBanner(PreviewRenderContext $preview): string
	{
		$link = $preview->link;
		$modeLabel = match ($link->getMode()) {
			'revision' => sprintf('Revision #%d', (int) $link->getRevisionNumber()),
			'scheduled' => sprintf('Scheduled (%s)', $link->getPreviewAt()?->format('Y-m-d H:i T') ?? ''),
			default => 'Draft Preview',
		};
		$label = '' !== $link->getLabel() ? ' — '.htmlspecialchars($link->getLabel(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
		$notice = null !== $preview->statusNotice ? ' · '.htmlspecialchars($preview->statusNotice, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
		$expires = htmlspecialchars($link->getExpiresAt()->format('Y-m-d H:i T'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		return sprintf(
			'<aside role="region" aria-label="Content preview banner" class="iikiti-preview-banner" style="position:sticky;top:0;z-index:2147483640;display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;padding:8px 16px;background:#0f172a;color:#f8fafc;font:500 13px/1.4 system-ui,-apple-system,sans-serif;border-bottom:1px solid #334155">'.
			'<span><strong>%s</strong> (%s #%d)%s%s</span>'.
			'<span style="color:#cbd5e1;font-size:12px">Expires %s</span>'.
			'</aside><style>@media print{.iikiti-preview-banner{display:none!important}}</style>',
			htmlspecialchars($modeLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			htmlspecialchars($preview->objectType, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			$preview->objectId,
			$label,
			$notice,
			$expires,
		);
	}
}
