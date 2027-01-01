<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\BrandPortal\Entity\BrandPortal;
use iikiti\Extension\BrandPortal\Entity\BrandShareLink;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Security boundary for Brand Portal share tokens, atomic view/download limits,
 * and Argon2id passcode unlock cookies with server-side expiry bound inside the
 * HMAC payload alongside the passcode hash fingerprint.
 */
final readonly class ShareLinkAccessService
{
	public const UNLOCK_TTL_SECONDS = 14_400; // 4 hours

	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		#[Autowire('%kernel.secret%')]
		private string $appSecret,
	) {
	}

	public static function generateToken(): string
	{
		return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
	}

	public static function hashToken(string $rawToken): string
	{
		return hash('sha256', trim($rawToken));
	}

	public static function hashPasscode(string $plainPasscode): string
	{
		return password_hash($plainPasscode, \PASSWORD_ARGON2ID);
	}

	public function verifyPasscode(string $plainPasscode, ?string $hash): bool
	{
		if (null === $hash || '' === $hash || '' === $plainPasscode) {
			return false;
		}

		return password_verify($plainPasscode, $hash);
	}

	public function findValidShareLink(string $rawToken, Site $site, ?Request $request = null, bool $allowViewGrant = false): ?BrandShareLink
	{
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0 || '' === trim($rawToken)) {
			return null;
		}

		$hash = self::hashToken($rawToken);
		$link = $this->entityManager->getRepository(BrandShareLink::class)->findOneBy([
			'tokenHash' => $hash,
			'siteId' => $siteId,
		]);

		if (!$link instanceof BrandShareLink) {
			return null;
		}

		if ($link->isRevoked() || $link->isExpired()) {
			return null;
		}

		$maxViews = $link->getMaxViews();
		if (null !== $maxViews && $link->getViewCount() >= $maxViews) {
			$hasGrant = $allowViewGrant && null !== $request && $this->hasValidViewGrant($request, $siteId, $link->getId() ?? 0);
			if (!$hasGrant) {
				return null;
			}
		}

		return $link;
	}

	public function createViewGrantCookie(int $siteId, int $shareLinkId, bool $secure = true): Cookie
	{
		$expiresAt = time() + self::UNLOCK_TTL_SECONDS;
		$mac = $this->computeViewGrantMac($siteId, $shareLinkId, $expiresAt);

		return Cookie::create($this->viewGrantCookieName($shareLinkId))->
			withValue($expiresAt.'.'.$mac)->
			withPath('/api/public/brand-portal')->
			withHttpOnly(true)->
			withSecure($secure)->
			withSameSite(Cookie::SAMESITE_LAX)->
			withExpires(0);
	}

	public function hasValidViewGrant(Request $request, int $siteId, int $shareLinkId): bool
	{
		$cookieVal = $request->cookies->get($this->viewGrantCookieName($shareLinkId), '');
		if ('' === $cookieVal || !str_contains($cookieVal, '.')) {
			return false;
		}

		[$expiresRaw, $providedMac] = explode('.', $cookieVal, 2);
		if (!ctype_digit($expiresRaw)) {
			return false;
		}
		$expiresAt = (int) $expiresRaw;
		if ($expiresAt <= time()) {
			return false;
		}

		return hash_equals($this->computeViewGrantMac($siteId, $shareLinkId, $expiresAt), $providedMac);
	}

	public function consumeView(BrandShareLink $link): bool
	{
		$id = $link->getId();
		if (null === $id) {
			return false;
		}

		$table = $this->tableNames->resolve('brand_portal_share_links');
		$affected = $this->connection->executeStatement(
			sprintf('UPDATE %s SET view_count = view_count + 1 WHERE id = :id AND (max_views IS NULL OR view_count < max_views)', $table),
			['id' => $id],
		);

		return $affected > 0;
	}

	public function consumeDownload(BrandShareLink $link): bool
	{
		$id = $link->getId();
		if (null === $id || !$link->isAllowDownloads()) {
			return false;
		}

		$table = $this->tableNames->resolve('brand_portal_share_links');
		$affected = $this->connection->executeStatement(
			sprintf('UPDATE %s SET download_count = download_count + 1 WHERE id = :id AND (max_downloads IS NULL OR download_count < max_downloads)', $table),
			['id' => $id],
		);

		return $affected > 0;
	}

	public function isUnlocked(Request $request, int $siteId, string $resourceType, int $resourceId, ?string $passcodeHash): bool
	{
		if (null === $passcodeHash || '' === $passcodeHash) {
			return true;
		}

		$cookieName = $this->unlockCookieName($resourceType, $resourceId);
		$cookieVal = $request->cookies->get($cookieName, '');
		if ('' === $cookieVal || !str_contains($cookieVal, '.')) {
			return false;
		}

		[$expiresRaw, $providedMac] = explode('.', $cookieVal, 2);
		if (!ctype_digit($expiresRaw)) {
			return false;
		}
		$expiresAt = (int) $expiresRaw;
		if ($expiresAt <= time()) {
			return false;
		}

		$expectedMac = $this->computeUnlockMac($siteId, $resourceType, $resourceId, $passcodeHash, $expiresAt);

		return hash_equals($expectedMac, $providedMac);
	}

	public function createUnlockCookie(int $siteId, string $resourceType, int $resourceId, string $passcodeHash, bool $secure = true): Cookie
	{
		$expiresAt = time() + self::UNLOCK_TTL_SECONDS;
		$mac = $this->computeUnlockMac($siteId, $resourceType, $resourceId, $passcodeHash, $expiresAt);

		return Cookie::create($this->unlockCookieName($resourceType, $resourceId))->
			withValue($expiresAt.'.'.$mac)->
			withPath('/api/public/brand-portal')->
			withHttpOnly(true)->
			withSecure($secure)->
			withSameSite(Cookie::SAMESITE_LAX)->
			withExpires(0);
	}

	public function findEnabledPortal(string $slug, Site $site): ?BrandPortal
	{
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return null;
		}

		$portal = $this->entityManager->getRepository(BrandPortal::class)->findOneBy([
			'siteId' => $siteId,
			'slug' => BrandPortal::normalizeSlug($slug),
			'enabled' => true,
		]);

		return $portal instanceof BrandPortal ? $portal : null;
	}

	private function unlockCookieName(string $resourceType, int $resourceId): string
	{
		return sprintf('iikiti_bp_unlock_%s_%d', $resourceType, $resourceId);
	}

	private function viewGrantCookieName(int $shareLinkId): string
	{
		return sprintf('iikiti_bp_view_%d', $shareLinkId);
	}

	private function computeUnlockMac(int $siteId, string $resourceType, int $resourceId, string $passcodeHash, int $expiresAt): string
	{
		$fingerprint = hash('sha256', $passcodeHash);

		return hash_hmac('sha256', sprintf('%d|%s|%d|%s|%d', $siteId, $resourceType, $resourceId, $fingerprint, $expiresAt), $this->appSecret);
	}

	private function computeViewGrantMac(int $siteId, int $shareLinkId, int $expiresAt): string
	{
		return hash_hmac('sha256', sprintf('view|%d|%d|%d', $siteId, $shareLinkId, $expiresAt), $this->appSecret);
	}
}
