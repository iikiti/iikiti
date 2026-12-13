<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Service;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\Experiments\Consent\ExperimentsConsentDeclarationProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Resolves cookieless vs. consented bucketing state via ConsentGateInterface.
 * Fails closed to cookieless mode whenever analytics consent is denied or Sec-GPC: 1 is present.
 * Uses a randomly generated, cache-stored daily secret (discarded after 48h) for ephemeral dedup
 * so dedup hashes are not deterministically recomputable from `%kernel.secret%`.
 */
final readonly class ExperimentConsentResolver
{
	private const string VISITOR_ID_PATTERN = '/^[a-f0-9-]{16,64}$/iD';

	public function __construct(
		private ConsentGateInterface $consentGate,
		#[Autowire('%kernel.secret%')]
		private string $appSecret,
		private ?CacheInterface $cache = null,
	) {
	}

	public function resolve(Request $request, Site $site, ?\DateTimeImmutable $now = null): ExperimentConsentState
	{
		$gpc = '1' === trim((string) $request->headers->get('Sec-GPC', ''));
		$consented = !$gpc && $this->consentGate->isCategoryAllowed($request, $site, ConsentCategory::ANALYTICS);

		$visitorId = null;
		if ($consented) {
			$rawCookie = $request->cookies->get(ExperimentsConsentDeclarationProvider::VISITOR_COOKIE_NAME);
			if (is_string($rawCookie) && 1 === preg_match(self::VISITOR_ID_PATTERN, $rawCookie)) {
				$visitorId = strtolower($rawCookie);
			}
		}

		$siteId = (int) ($site->getId() ?? 0);
		$utcDate = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
		$dailySecret = $this->dailySiteSecret($siteId, $utcDate);
		$ephemeralInput = ($request->getClientIp() ?? '0.0.0.0').'|'.substr((string) $request->headers->get('User-Agent', ''), 0, 128).'|'.$utcDate;
		$ephemeralSeed = hash_hmac('sha256', $ephemeralInput, $dailySecret);

		return new ExperimentConsentState(
			consented: $consented,
			visitorId: $visitorId,
			ephemeralSeed: $ephemeralSeed,
		);
	}

	public function isConsentEnforcedForSite(Site $site): bool
	{
		return $this->consentGate->isEnforcedForSite($site);
	}

	/**
	 * Randomly generated per-site daily key stored in cache with a 48h TTL and discarded on expiry.
	 */
	public function dailySiteSecret(int $siteId, string $utcDate): string
	{
		if (null !== $this->cache) {
			$key = sprintf('iikiti.exp.daily_secret.%d.%s', $siteId, $utcDate);

			return (string) $this->cache->get($key, static function (ItemInterface $item): string {
				$item->expiresAfter(48 * 3600);

				return bin2hex(random_bytes(32));
			});
		}

		return hash_hmac('sha256', sprintf('iikiti-exp:%d:%s', $siteId, $utcDate), $this->appSecret);
	}

	/**
	 * Non-rotating site-scoped secret for 30-day order deduplication so cross-midnight replays never double-count revenue.
	 */
	public function orderDedupSecret(int $siteId): string
	{
		return hash_hmac('sha256', sprintf('iikiti-exp-order:%d', $siteId), $this->appSecret);
	}
}
