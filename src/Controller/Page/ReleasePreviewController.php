<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Page;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewSigner;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Content\ContentReleasePreviewLink;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Content\ContentReleasePreviewLinkRepository;
use iikiti\CMS\Repository\Object\ContentReleaseRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Bootstraps and exits site-wide shareable Coordinated Content Release preview sessions.
 */
#[AsController]
final readonly class ReleasePreviewController
{
	private const MAX_COOKIE_TTL_SECONDS = 86400;

	public function __construct(
		private ContentReleasePreviewLinkRepository $links,
		private ContentReleaseRepository $releases,
		private ReleasePreviewSigner $signer,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		#[Autowire(service: 'limiter.content_preview')]
		private ?RateLimiterFactoryInterface $rateLimiter = null,
	) {
	}

	#[Route('/_release-preview/{tokenId}', name: 'content_release_preview_bootstrap', requirements: ['tokenId' => '[a-f0-9]{32}'], methods: ['GET'], priority: 50)]
	public function bootstrap(Request $request, string $tokenId): Response
	{
		if (null !== $this->rateLimiter) {
			$limit = $this->rateLimiter->create('release_preview:'.($request->getClientIp() ?? 'unknown'))->consume(1);
			if (!$limit->isAccepted()) {
				throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time());
			}
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site || null === $site->getId()) {
			throw new NotFoundHttpException('Release preview link not found.');
		}

		$expParam = $request->query->get('_expiration');
		$hashParam = $request->query->get('_hash');
		if (!is_string($expParam) || !ctype_digit($expParam) || !is_string($hashParam) || '' === $hashParam) {
			throw new NotFoundHttpException('Release preview link not found.');
		}

		$link = $this->links->findByTokenId($tokenId);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if (
			!$link instanceof ContentReleasePreviewLink ||
			$link->getSiteId() !== (int) $site->getId() ||
			$link->isRevoked() ||
			$link->getExpiresAt() <= $now ||
			!$this->signer->verifyUrlParams($link, (int) $expParam, $hashParam, $now->getTimestamp())
		) {
			throw new NotFoundHttpException('Release preview link not found.');
		}

		$release = $this->releases->findByIdForSite($link->getReleaseId(), (int) $site->getId());
		if (!$release instanceof ContentRelease || !$release->isPreviewable()) {
			throw new NotFoundHttpException('Release preview link not found.');
		}

		$updated = $this->entityManager->getConnection()->executeStatement(
			sprintf(
				'UPDATE %s SET access_count = access_count + 1, last_accessed_at = :now '.
				'WHERE id = :id AND revoked_at IS NULL AND expires_at > :now AND (max_views IS NULL OR access_count < max_views)',
				$this->tableNames->resolve('content_release_preview_links'),
			),
			['id' => $link->getId(), 'now' => $now->format('Y-m-d H:i:sP')],
		);
		if (1 !== $updated) {
			throw new NotFoundHttpException('Release preview link not found.');
		}

		$cookieExpTs = min($link->getExpiresAt()->getTimestamp(), $now->getTimestamp() + self::MAX_COOKIE_TTL_SECONDS);
		$cookieVal = $this->signer->buildCookieValue($link, $cookieExpTs);
		$targetPath = $this->signer->sanitizeRelativePath(
			is_string($request->query->get('path')) ? $request->query->get('path') : $link->getEntryPath(),
			'/',
		);

		$response = new RedirectResponse($targetPath, Response::HTTP_FOUND);
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
		$response->headers->set('CDN-Cache-Control', 'no-store');
		$response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
		$response->headers->setCookie(Cookie::create(
			name: ReleasePreviewSigner::COOKIE_NAME,
			value: $cookieVal,
			expire: $cookieExpTs,
			path: '/',
			secure: $request->isSecure(),
			httpOnly: true,
			sameSite: Cookie::SAMESITE_LAX,
		));

		return $response;
	}

	#[Route('/_release-preview/exit', name: 'content_release_preview_exit', methods: ['POST'], priority: 55)]
	public function exitPreview(Request $request): Response
	{
		$rawCookie = $request->cookies->get(ReleasePreviewSigner::COOKIE_NAME);
		$exitToken = $request->request->get('_exit_token');
		if (is_string($rawCookie) && '' !== $rawCookie) {
			if (!is_string($exitToken) || !$this->signer->verifyExitToken($rawCookie, $exitToken)) {
				throw new AccessDeniedHttpException('Invalid preview exit token.');
			}
		}

		$returnPath = $this->signer->sanitizeRelativePath(
			is_string($request->request->get('return_path')) ? $request->request->get('return_path') : '/',
			'/',
		);

		$response = new RedirectResponse($returnPath, Response::HTTP_SEE_OTHER);
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
		$response->headers->set('CDN-Cache-Control', 'no-store');
		$response->headers->setCookie(Cookie::create(
			name: ReleasePreviewSigner::COOKIE_NAME,
			value: '',
			expire: 1,
			path: '/',
			secure: $request->isSecure(),
			httpOnly: true,
			sameSite: Cookie::SAMESITE_LAX,
		));

		return $response;
	}
}
