<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Preview\PreviewContextBuilder;
use iikiti\CMS\Content\Preview\PreviewLinkResolver;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Profiler\ProfilerQueryDiagnostics;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Security\GuestApiUser;
use iikiti\CMS\Security\IntranetLoginRedirectResolver;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Web\BlockEditor\PageRendering;
use iikiti\CMS\Web\Fragment\FragmentContext;
use iikiti\CMS\Web\Fragment\FragmentRuntime;
use iikiti\CMS\Web\Routing\PublicContentRouteResolver;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class PublicPageRenderController
{
	public function __construct(
		private PageRendering $pageRendering,
		private PageRepository $pages,
		private Security $security,
		private MfaAuthenticationGate $mfaGate,
		private ?LoggerInterface $logger = null,
		private ?ProfilerQueryDiagnostics $queryDiagnostics = null,
		private ?ContentObjectAccessGuard $accessGuard = null,
		private ?PreviewLinkResolver $previewResolver = null,
		private ?PreviewContextBuilder $previewContextBuilder = null,
		private ?PublishedContentContext $publishedContext = null,
		private ?PublicContentRouteResolver $routeResolver = null,
		private ?SectionAccessEvaluator $sectionAccessEvaluator = null,
		private ?IntranetLoginRedirectResolver $loginRedirectResolver = null,
		private ?RequestCacheTagCollector $requestCacheTags = null,
	) {
	}

	#[Route('/api/public/render/home', name: 'api_public_render_home', methods: ['GET', 'HEAD'])]
	public function home(Request $request): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		if (null !== ($denied = $this->checkSiteDefaultAccess())) {
			return $denied;
		}
		$renderRequest = $this->renderRequest($request, '/');

		return $this->response($this->pageRendering->render($renderRequest, home: true), $this->isCurrentSiteIntranet());
	}

	#[Route('/api/public/render/pages/{slug}', name: 'api_public_render_page', requirements: ['slug' => '[\w\d_-]+'], methods: ['GET', 'HEAD'])]
	public function page(Request $request, string $slug): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		$page = $this->loadAuthorizedPage($slug);
		if ($page instanceof JsonResponse) {
			return $page;
		}

		$renderRequest = $this->renderRequest($request, '/'.$slug);

		return $this->response($this->pageRendering->render($renderRequest, $page), $this->isRestrictedPage($page));
	}

	#[Route('/api/public/render/by-path', name: 'api_public_render_by_path', methods: ['GET', 'HEAD'])]
	public function byPath(Request $request): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		$resolved = $this->loadAuthorizedByPath($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		[$rawPath, $object] = $resolved;

		return $this->response(
			$this->pageRendering->render($this->renderRequest($request, '/'.$rawPath, stripByPathParam: true), $object),
			$this->isRestrictedPage($object),
		);
	}

	#[Route('/api/public/render/by-path/manifest', name: 'api_public_render_by_path_manifest', methods: ['GET', 'HEAD'])]
	public function byPathManifest(Request $request): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		$resolved = $this->loadAuthorizedByPath($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		[$rawPath, $object] = $resolved;

		return $this->manifest($request, '/'.$rawPath, $object, stripByPathParam: true);
	}

	#[Route('/api/public/render/by-path/fragments/{kind}', name: 'api_public_render_by_path_fragment', requirements: ['kind' => 'region|shell|widget'], methods: ['GET', 'HEAD'])]
	public function byPathFragment(Request $request, string $kind): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		$resolved = $this->loadAuthorizedByPath($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		[$rawPath, $object] = $resolved;

		return $this->fragment($request, '/'.$rawPath, $kind, $object, stripByPathParam: true);
	}

	#[Route('/api/public/render/home/manifest', name: 'api_public_render_home_manifest', methods: ['GET', 'HEAD'])]
	public function homeManifest(Request $request): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		if (null !== ($denied = $this->checkSiteDefaultAccess())) {
			return $denied;
		}

		return $this->manifest($request, '/', home: true);
	}

	#[Route('/api/public/render/pages/{slug}/manifest', name: 'api_public_render_page_manifest', requirements: ['slug' => '[\w\d_-]+'], methods: ['GET', 'HEAD'])]
	public function pageManifest(Request $request, string $slug): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		$page = $this->loadAuthorizedPage($slug);
		if ($page instanceof JsonResponse) {
			return $page;
		}

		return $this->manifest($request, '/'.$slug, $page);
	}

	#[Route('/api/public/render/home/fragments/{kind}', name: 'api_public_render_home_fragment', requirements: ['kind' => 'region|shell|widget'], methods: ['GET', 'HEAD'])]
	public function homeFragment(Request $request, string $kind): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		if (null !== ($denied = $this->checkSiteDefaultAccess())) {
			return $denied;
		}

		return $this->fragment($request, '/', $kind, home: true);
	}

	#[Route('/api/public/render/pages/{slug}/fragments/{kind}', name: 'api_public_render_page_fragment', requirements: ['slug' => '[\w\d_-]+', 'kind' => 'region|shell|widget'], methods: ['GET', 'HEAD'])]
	public function pageFragment(Request $request, string $slug, string $kind): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		$page = $this->loadAuthorizedPage($slug);
		if ($page instanceof JsonResponse) {
			return $page;
		}

		return $this->fragment($request, '/'.$slug, $kind, $page);
	}

	#[Route('/api/public/render/preview/{tokenId}/manifest', name: 'api_public_render_preview_manifest', requirements: ['tokenId' => '[a-f0-9]{32}'], methods: ['GET', 'HEAD'])]
	public function previewManifest(Request $request, string $tokenId): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		$preview = $this->resolvePreviewContext($request, $tokenId, countView: true);
		$inlineMain = '1' === (string) $request->query->get('_iikiti_inline_main');
		$renderRequest = $this->renderRequest($request, '/_preview/'.$tokenId);
		$runner = fn (): array => $this->pageRendering->renderPreviewManifest($renderRequest, $preview, inlineMain: $inlineMain);
		$manifest = null !== $preview->previewAt && null !== $this->publishedContext ?
			$this->publishedContext->runAsOf($preview->previewAt, $runner) :
			$runner();

		return new JsonResponse($manifest, Response::HTTP_OK, [
			'Cache-Control' => 'private, no-store, max-age=0',
			'X-Robots-Tag' => 'noindex, nofollow, noarchive',
		]);
	}

	#[Route('/api/public/render/preview/{tokenId}/fragments/{kind}', name: 'api_public_render_preview_fragment', requirements: ['tokenId' => '[a-f0-9]{32}', 'kind' => 'region|shell|widget'], methods: ['GET', 'HEAD'])]
	public function previewFragment(Request $request, string $tokenId, string $kind): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		$preview = $this->resolvePreviewContext($request, $tokenId, countView: false);
		$id = $request->query->get('_iikiti_fragment_id');
		$revision = $request->query->get('_iikiti_render_revision');
		if (!is_string($id) || '' === $id || strlen($id) > 128 ||
			(null !== $revision && 1 !== preg_match('/^[a-f0-9]{64}$/D', $revision))) {
			throw new BadRequestHttpException('A valid page fragment identifier is required.');
		}
		$renderRequest = $this->renderRequest($request, '/_preview/'.$tokenId, stripFragmentParameters: true);
		$runner = fn () => $this->pageRendering->renderPreviewFragment($renderRequest, $preview, $kind, $id, is_string($revision) ? $revision : null);
		$fragment = null !== $preview->previewAt && null !== $this->publishedContext ?
			$this->publishedContext->runAsOf($preview->previewAt, $runner) :
			$runner();
		if (null === $fragment) {
			if ('region' === $kind && '@main' === $id && null === $revision) {
				return new JsonResponse(['found' => false], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
			}
			throw new NotFoundHttpException('The requested page fragment does not exist.');
		}
		$metadata = $fragment->metadata;
		if (is_string($revision) && !hash_equals($metadata['revision'], $revision)) {
			return new JsonResponse(['message' => 'The page changed while its fragments were being rendered.'], Response::HTTP_CONFLICT, ['Cache-Control' => 'private, no-store']);
		}

		return new JsonResponse(
			['found' => true, 'id' => $metadata['id'], 'revision' => $metadata['revision'], 'html' => $fragment->fragment->html, 'styles' => $fragment->fragment->styles],
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store, max-age=0'],
		);
	}

	private function resolvePreviewContext(Request $request, string $tokenId, bool $countView): \iikiti\CMS\Content\Preview\PreviewRenderContext
	{
		if (null === $this->previewResolver || null === $this->previewContextBuilder || !SiteRegistry::hasCurrent()) {
			throw new NotFoundHttpException('Preview link not found.');
		}
		$site = SiteRegistry::getCurrent();
		$link = $this->previewResolver->resolveFromRequest($request, $tokenId, $site, $countView);

		return $this->previewContextBuilder->build($link, $site);
	}

	#[Route('/api/public/render/providers/{provider}', name: 'api_public_render_provider', requirements: ['provider' => '[a-z0-9][a-z0-9-]{0,62}\\.[a-z][a-z0-9_.-]{0,63}'], methods: ['GET', 'HEAD'])]
	public function provider(Request $request, string $provider, FragmentRuntime $fragments): JsonResponse
	{
		$this->assertPublicRenderAccess($request);
		if (null !== ($denied = $this->checkSiteDefaultAccess())) {
			return $denied;
		}
		if (true === $this->queryDiagnostics?->isTrustedRequest($request)) {
			$request->attributes->set(ProfilerQueryDiagnostics::RENDER_CONTEXT_ATTRIBUTE, sprintf('Fragment provider "%s"', $provider));
		}
		$paramsJson = $request->query->get('params', '{}');
		if (strlen($paramsJson) > 16_384) {
			throw new BadRequestHttpException('Fragment parameters are invalid or too large.');
		}
		try {
			$params = json_decode($paramsJson, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new BadRequestHttpException('Fragment parameters must be a JSON object.');
		}
		if (!is_array($params) || (array_is_list($params) && [] !== $params)) {
			throw new BadRequestHttpException('Fragment parameters must be a JSON object.');
		}

		try {
			$result = $fragments->render($provider, new FragmentContext(
				SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null,
				$request->headers->get('X-SITE-LOCALE', $request->getLocale()),
				$params,
			));
		} catch (NotFoundHttpException $exception) {
			throw $exception;
		} catch (\Throwable $exception) {
			$this->logger?->error('Public fragment provider failed.', ['provider' => $provider, 'exception' => $exception]);

			return new JsonResponse(['message' => 'The requested fragment could not be rendered.'], Response::HTTP_INTERNAL_SERVER_ERROR, ['Cache-Control' => 'private, no-store']);
		}

		$payload = $result->toArray();
		$payload['edge'] = $this->requestCacheTags?->snapshot()->toArray() ?? [
			'cacheable' => false,
			'tags' => [],
			'maxAge' => null,
		];

		return new JsonResponse($payload, Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
	}

	private function assertPublicRenderAccess(Request $request): void
	{
		$user = $this->security->getUser();
		if (!$user instanceof User && !$user instanceof GuestApiUser) {
			throw new AccessDeniedHttpException('A site-scoped API credential is required.');
		}
		if ($user instanceof User && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			throw new AccessDeniedHttpException('Complete the MFA challenge before rendering authenticated content.');
		}
		if ($user instanceof GuestApiUser &&
			0 !== strcasecmp($user->getSiteHost(), (string) $request->headers->get('X-SITE-HOST'))) {
			throw new AccessDeniedHttpException('Guest API credential is scoped to another site.');
		}
		if ($user instanceof User) {
			$user->setCurrentSite(SiteRegistry::getCurrent());
		}
	}

	private function renderRequest(Request $request, string $path, bool $stripFragmentParameters = false, bool $stripByPathParam = false): Request
	{
		$host = $request->headers->get('X-SITE-HOST', $request->getHost());
		$scheme = $request->headers->get('X-SITE-SCHEME', 'https');
		if (!in_array($scheme, ['http', 'https'], true)) {
			$scheme = 'https';
		}
		$uri = $scheme.'://'.$host.$path;
		$query = $request->query->all();
		unset($query['_iikiti_inline_main']);
		if ($stripFragmentParameters) {
			unset($query['_iikiti_fragment_id'], $query['_iikiti_render_revision']);
		}
		if ($stripByPathParam) {
			unset($query['path']);
		}
		if ([] !== $query) {
			$uri .= '?'.http_build_query($query);
		}

		$renderRequest = Request::create($uri, 'GET', [], $request->cookies->all());
		if (true === $this->queryDiagnostics?->isTrustedRequest($request)) {
			$renderRequest->attributes->set(ProfilerQueryDiagnostics::RENDER_CONTEXT_ENABLED_ATTRIBUTE, true);
		}
		$locale = $request->headers->get('X-SITE-LOCALE');
		if (is_string($locale) && '' !== $locale && strlen($locale) <= 64 && 1 !== preg_match('/[\x00-\x1F\x7F]/', $locale)) {
			$renderRequest->setLocale($locale);
		}

		return $renderRequest;
	}

	private function manifest(Request $request, string $path, ?DbObject $page = null, bool $home = false, bool $stripByPathParam = false): JsonResponse
	{
		$inlineMain = '1' === (string) $request->query->get('_iikiti_inline_main');
		$renderRequest = $this->renderRequest($request, $path, stripByPathParam: $stripByPathParam);
		$manifest = $this->pageRendering->renderManifest($renderRequest, $page, $home, inlineMain: $inlineMain);
		$restricted = null !== $page ? $this->isRestrictedPage($page) : $this->isCurrentSiteIntranet();
		$manifest['restricted'] = $restricted;
		$snapshot = $this->requestCacheTags?->snapshot();
		$manifestCacheable = null !== $snapshot &&
			$snapshot->cacheable &&
			!$restricted &&
			!$manifest['editor_mode'] &&
			(null === $this->publishedContext || $this->publishedContext->isLive());
		$manifest['edge'] = [
			'cacheable' => $manifestCacheable,
			'tags' => null !== $snapshot ? $snapshot->tags : [],
			'maxAge' => $snapshot?->maxAge,
		];
		$this->copyRenderProfilerContext($renderRequest, $request);
		$headers = ['Cache-Control' => 'private, no-store'];
		if ($restricted) {
			$headers['Vary'] = 'Cookie, Authorization, X-AUTH-TOKEN';
			$headers['X-Robots-Tag'] = 'noindex, nofollow';
		}

		return new JsonResponse(
			$manifest,
			Response::HTTP_OK,
			$headers,
		);
	}

	private function fragment(Request $request, string $path, string $kind, ?DbObject $page = null, bool $home = false, bool $stripByPathParam = false): JsonResponse
	{
		$id = $request->query->get('_iikiti_fragment_id');
		$revision = $request->query->get('_iikiti_render_revision');
		if (!is_string($id) || '' === $id || strlen($id) > 128 ||
			(null !== $revision && 1 !== preg_match('/^[a-f0-9]{64}$/D', $revision))) {
			throw new BadRequestHttpException('A valid page fragment identifier is required.');
		}

		$renderRequest = $this->renderRequest($request, $path, stripFragmentParameters: true, stripByPathParam: $stripByPathParam);
		$fragment = $this->pageRendering->renderFragment(
			$renderRequest,
			$page,
			$home,
			$kind,
			$id,
			is_string($revision) ? $revision : null,
		);
		$this->copyRenderProfilerContext($renderRequest, $request);
		if (null === $fragment) {
			if ('region' === $kind && '@main' === $id && null === $revision) {
				return new JsonResponse(['found' => false], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
			}
			throw new NotFoundHttpException('The requested page fragment does not exist.');
		}
		$metadata = $fragment->metadata;
		if (is_string($revision) && !hash_equals($metadata['revision'], $revision)) {
			return new JsonResponse(
				['message' => 'The page changed while its fragments were being rendered.'],
				Response::HTTP_CONFLICT,
				['Cache-Control' => 'private, no-store'],
			);
		}
		if (false === ($metadata['found'] ?? true)) {
			throw new NotFoundHttpException('The requested page fragment does not exist.');
		}

		$edge = $this->requestCacheTags?->snapshot()->toArray() ?? [
			'cacheable' => false,
			'tags' => [],
			'maxAge' => null,
		];

		return new JsonResponse(
			['found' => true, 'id' => $metadata['id'], 'revision' => $metadata['revision'], 'html' => $fragment->fragment->html, 'styles' => $fragment->fragment->styles, 'edge' => $edge],
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store'],
		);
	}

	private function response(Response $response, bool $restricted = false): JsonResponse
	{
		$headers = ['Cache-Control' => 'private, no-store'];
		if ($restricted) {
			$headers['Vary'] = 'Cookie, Authorization, X-AUTH-TOKEN';
			$headers['X-Robots-Tag'] = 'noindex, nofollow';
		}

		$content = $response->getContent();

		return new JsonResponse(
			['html' => false !== $content ? $content : ''],
			$response->getStatusCode(),
			$headers,
		);
	}

	private function loadAuthorizedPage(string $slug): DbObject|JsonResponse
	{
		$page = null !== $this->routeResolver ?
			$this->routeResolver->resolve($slug) :
			$this->pages->findOneByProperty('slug', $slug);
		if (!$page instanceof DbObject) {
			if (null !== ($loginDenied = $this->checkIntranetUnauthenticatedMiss())) {
				return $loginDenied;
			}
			throw new NotFoundHttpException(sprintf('Page "%s" not found.', $slug));
		}
		if (null !== ($denied = $this->checkObjectAccess($page))) {
			return $denied;
		}

		return $page;
	}

	/**
	 * @return array{0:string,1:DbObject}|JsonResponse
	 */
	private function loadAuthorizedByPath(Request $request): array|JsonResponse
	{
		$rawPath = trim($request->query->get('path', ''), '/');
		$object = '' !== $rawPath ? $this->routeResolver?->resolve($rawPath) : null;
		if (!$object instanceof DbObject) {
			if (null !== ($loginDenied = $this->checkIntranetUnauthenticatedMiss())) {
				return $loginDenied;
			}
			throw new NotFoundHttpException(sprintf('Content at "%s" not found.', $rawPath));
		}
		if (null !== ($denied = $this->checkObjectAccess($object))) {
			return $denied;
		}

		return [$rawPath, $object];
	}

	private function checkObjectAccess(DbObject $object): ?JsonResponse
	{
		$user = $this->security->getUser();
		$authenticatedUser = $user instanceof User ? $user : null;
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;

		if (null !== $this->accessGuard) {
			if ($this->accessGuard->isPublishedAt($object)) {
				$decision = $this->accessGuard->evaluateSectionAccess($authenticatedUser, $object, $site);
				if (SectionAccessDecision::REQUIRE_LOGIN === $decision) {
					return $this->buildLoginRequiredResponse($site);
				}
				if (SectionAccessDecision::DENY_FORBIDDEN === $decision) {
					return new JsonResponse(
						['message' => 'You do not have access to this section.'],
						Response::HTTP_FORBIDDEN,
						['Cache-Control' => 'private, no-store', 'Vary' => 'Cookie, Authorization, X-AUTH-TOKEN'],
					);
				}

				return null;
			}

			if (null !== ($loginDenied = $this->checkIntranetUnauthenticatedMiss())) {
				return $loginDenied;
			}
			$this->accessGuard->assertCanViewOrNotFound($authenticatedUser, $object, $site);
		}

		return null;
	}

	private function checkIntranetUnauthenticatedMiss(): ?JsonResponse
	{
		$user = $this->security->getUser();
		if ($user instanceof User) {
			return null;
		}
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$config = \iikiti\CMS\Value\IntranetSiteConfig::fromSite($site);
		if ($config->isIntranetMode() && $config->requireLoginRedirect) {
			return $this->buildLoginRequiredResponse($site);
		}

		return null;
	}

	private function buildLoginRequiredResponse(?\iikiti\CMS\Entity\Object\Site $site): JsonResponse
	{
		$loginUrl = $this->loginRedirectResolver?->resolveLoginUrl($site) ?? '/login';

		return new JsonResponse(
			['message' => 'Authentication required.', 'loginUrl' => $loginUrl],
			Response::HTTP_UNAUTHORIZED,
			[
				'Cache-Control' => 'private, no-store',
				'Vary' => 'Cookie, Authorization, X-AUTH-TOKEN',
				'X-Iikiti-Login-Url' => $loginUrl,
			],
		);
	}

	private function isCurrentSiteIntranet(): bool
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;

		return \iikiti\CMS\Value\IntranetSiteConfig::fromSite($site)->isIntranetMode();
	}

	private function checkSiteDefaultAccess(): ?JsonResponse
	{
		if (null === $this->sectionAccessEvaluator) {
			return null;
		}
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$user = $this->security->getUser();
		$authenticatedUser = $user instanceof User ? $user : null;
		$decision = $this->sectionAccessEvaluator->evaluateSiteDefault($authenticatedUser, $site);

		if (SectionAccessDecision::REQUIRE_LOGIN === $decision) {
			return $this->buildLoginRequiredResponse($site);
		}
		if (SectionAccessDecision::DENY_FORBIDDEN === $decision) {
			return new JsonResponse(
				['message' => 'You do not have access to this site.'],
				Response::HTTP_FORBIDDEN,
				['Cache-Control' => 'private, no-store', 'Vary' => 'Cookie, Authorization, X-AUTH-TOKEN'],
			);
		}

		return null;
	}

	private function isRestrictedPage(DbObject $page): bool
	{
		return null !== $this->accessGuard && !$this->accessGuard->isPubliclyLive($page);
	}

	private function copyRenderProfilerContext(Request $source, Request $target): void
	{
		$context = $source->attributes->get(ProfilerQueryDiagnostics::RENDER_CONTEXT_ATTRIBUTE);
		if (is_string($context)) {
			$target->attributes->set(ProfilerQueryDiagnostics::RENDER_CONTEXT_ATTRIBUTE, $context);
		}
	}
}
