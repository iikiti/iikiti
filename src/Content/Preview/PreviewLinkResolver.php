<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Preview;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Content\ContentPreviewLink;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Content\ContentPreviewLinkRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class PreviewLinkResolver
{
	public function __construct(
		private ContentPreviewLinkRepository $links,
		private PreviewLinkSigner $signer,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	/**
	 * Verifies a preview link request and optionally increments `access_count` atomically.
	 * Pass `$countView = false` on split-mode fragment sub-requests (`/fragments/{kind}`)
	 * so `max_views = 1` links do not fail on parallel fragment fetches.
	 */
	/**
	 * Verifies a preview link encoded in the canonical header format
	 * `prv_<tokenId>.<expiration>.<hash>` (used by headless preview delivery).
	 */
	public function resolveFromEncodedToken(string $encoded, Site $currentSite, bool $countView = false): ContentPreviewLink
	{
		$trimmed = trim($encoded);
		if (!str_starts_with($trimmed, 'prv_')) {
			throw new NotFoundHttpException('Preview link not found.');
		}
		$parts = explode('.', substr($trimmed, 4));
		if (3 !== count($parts)) {
			throw new NotFoundHttpException('Preview link not found.');
		}
		[$tokenId, $expParam, $hashParam] = $parts;

		return $this->resolveVerified($tokenId, $expParam, $hashParam, $currentSite, $countView);
	}

	public function resolveFromRequest(Request $request, string $tokenId, Site $currentSite, bool $countView = true): ContentPreviewLink
	{
		$expParam = $request->query->get('_expiration');
		$hashParam = $request->query->get('_hash');
		if (!is_string($expParam) || !is_string($hashParam)) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		return $this->resolveVerified($tokenId, $expParam, $hashParam, $currentSite, $countView);
	}

	private function resolveVerified(string $tokenId, string $expParam, string $hashParam, Site $currentSite, bool $countView): ContentPreviewLink
	{
		if (1 !== preg_match('/^[a-f0-9]{32}$/', $tokenId)) {
			throw new NotFoundHttpException('Preview link not found.');
		}
		if (!ctype_digit($expParam) || '' === $hashParam) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		$link = $this->links->findByTokenId($tokenId);
		if (!$link instanceof ContentPreviewLink) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		$siteId = $currentSite->getId();
		if (null === $siteId || $link->getSiteId() !== (int) $siteId) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if ($link->isRevoked() || $link->getExpiresAt() <= $now) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		if (!$this->signer->verify($link, (int) $expParam, $hashParam, $now->getTimestamp())) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		// Always enforce max_views even when $countView is false so exhausted links cannot be replayed.
		if (null !== $link->getMaxViews() && $link->getAccessCount() >= $link->getMaxViews()) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		if ($countView) {
			$updated = $this->entityManager->getConnection()->executeStatement(
				sprintf(
					'UPDATE %s SET access_count = access_count + 1, last_accessed_at = :now '.
					'WHERE id = :id AND revoked_at IS NULL AND expires_at > :now AND (max_views IS NULL OR access_count < max_views)',
					$this->tableNames->resolve('content_preview_links'),
				),
				['id' => $link->getId(), 'now' => $now->format('Y-m-d H:i:sP')],
			);
			if (1 !== $updated) {
				throw new NotFoundHttpException('Preview link not found.');
			}
		}

		return $link;
	}
}
