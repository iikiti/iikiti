<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Fragment;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\IntranetPrincipalResolver;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\Fragment\FragmentContext;
use iikiti\CMS\Web\Fragment\FragmentProviderInterface;
use iikiti\CMS\Web\Fragment\FragmentResult;
use iikiti\Extension\RelatedContent\Cache\RelatedCandidateCache;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use iikiti\Extension\RelatedContent\Service\RelatedContentService;
use iikiti\Extension\RelatedContent\Service\RelatedPresenterRegistry;
use Twig\Environment;

final readonly class RelatedContentFragmentProvider implements FragmentProviderInterface
{
	public const NAME = 'iikiti-related-content.block';

	/** @var list<string> */
	private const ALLOWED_LAYOUTS = ['grid', 'list', 'carousel'];

	/** @var list<string> */
	private const ALLOWED_KINDS = ['related', 'goes_with', 'both'];

	public function __construct(
		private RelatedContentService $relatedContentService,
		private RelatedPresenterRegistry $presenterRegistry,
		private RelatedCandidateCache $candidateCache,
		private PublishedContentContext $publishedContext,
		private IntranetPrincipalResolver $principalResolver,
		private RequestCacheTagCollector $requestCacheTags,
		private Environment $twig,
	) {
	}

	#[\Override]
	public function getName(): string
	{
		return self::NAME;
	}

	#[\Override]
	public function render(FragmentContext $context): FragmentResult
	{
		$site = $context->site ?? (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		$objectId = $context->params['objectId'] ?? null;
		if (null === $site || !is_numeric($objectId) || (int) $objectId <= 0) {
			return new FragmentResult('');
		}
		$sourceObjectId = (int) $objectId;

		$rawKind = is_string($context->params['kind'] ?? null) ? strtolower(trim($context->params['kind'])) : 'related';
		$kindParam = in_array($rawKind, self::ALLOWED_KINDS, true) ? $rawKind : 'related';

		$rawLayout = is_string($context->params['layout'] ?? null) ? strtolower(trim($context->params['layout'])) : 'grid';
		$layout = in_array($rawLayout, self::ALLOWED_LAYOUTS, true) ? $rawLayout : 'grid';

		$limit = isset($context->params['limit']) && is_numeric($context->params['limit']) ?
			max(1, min(RelatedContentService::MAX_LIMIT, (int) $context->params['limit'])) :
			6;

		$rawTitle = is_string($context->params['title'] ?? null) ? trim($context->params['title']) : 'Related content';
		$title = mb_substr($rawTitle, 0, 120);

		$showImages = !isset($context->params['showImages']) || (bool) $context->params['showImages'];

		$allowedTypes = null;
		if (isset($context->params['types']) && is_array($context->params['types'])) {
			$filtered = $this->presenterRegistry->getSupportedTypes($context->params['types']);
			$allowedTypes = [] !== $filtered ? $filtered : null;
		}

		// Use IntranetPrincipalResolver so MFA-pending sessions never get authenticated/restricted items.
		$viewer = $this->principalResolver->resolveAuthenticatedUser();

		$intranetConfig = IntranetSiteConfig::fromSite($site);
		$this->requestCacheTags->add('related_content.object.'.$sourceObjectId);
		if (null !== $viewer || $intranetConfig->isIntranetMode() || $this->publishedContext->isAsOf() || $this->publishedContext->isUserScoped()) {
			$this->requestCacheTags->markUncacheable('related_content_viewer_scoped');
		} else {
			$this->requestCacheTags->capMaxAge($this->candidateCache->getTtlSeconds());
		}

		$groups = [];
		if ('both' === $kindParam) {
			$related = $this->relatedContentService->resolve($sourceObjectId, RelationKind::Related, $limit, $allowedTypes, $viewer, $site);
			$goesWith = $this->relatedContentService->resolve($sourceObjectId, RelationKind::GoesWith, $limit, $allowedTypes, $viewer, $site);
			if ([] !== $related->items) {
				$groups[] = ['kind' => 'related', 'heading' => '' !== $title ? $title : 'Related content', 'items' => $related->items];
			}
			if ([] !== $goesWith->items) {
				$groups[] = ['kind' => 'goes_with', 'heading' => 'Goes well with', 'items' => $goesWith->items];
			}
		} else {
			$kind = RelationKind::tryFromInput($kindParam) ?? RelationKind::Related;
			$result = $this->relatedContentService->resolve($sourceObjectId, $kind, $limit, $allowedTypes, $viewer, $site);
			if ([] !== $result->items) {
				$groups[] = ['kind' => $kind->value, 'heading' => $title, 'items' => $result->items];
			}
		}

		if ([] === $groups) {
			return new FragmentResult('');
		}

		$html = $this->twig->render('@RelatedContent/fragments/related_content.twig', [
			'source_object_id' => $sourceObjectId,
			'layout' => $layout,
			'show_images' => $showImages,
			'groups' => $groups,
		]);

		return new FragmentResult($html);
	}
}
