<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\ConsentManagement\Entity\ConsentLeakFinding;
use iikiti\Extension\ConsentManagement\Service\ConsentGroupSyncService;
use iikiti\Extension\ConsentManagement\Service\ConsentService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Stateful `main`-firewall consent endpoints for web browsers.
 * All responses emit `Cache-Control: private, no-store`.
 */
#[AsController]
#[RequiresPlugin('consent-management')]
final class PrivacyWebController extends AbstractController
{
	private const MAX_RUNTIME_FINDINGS_PER_SITE = 500;
	/** @var list<string> */
	private const ALLOWED_LAYERS = ['runtime_network', 'runtime_cookie', 'runtime_storage'];
	/** @var list<string> */
	private const ALLOWED_RESOURCE_TYPES = ['script', 'iframe', 'img', 'fetch', 'xmlhttprequest', 'beacon', 'cookie', 'storage', 'resource', 'link'];

	public function __construct(
		private readonly ConsentService $consentService,
		private readonly ConsentGroupSyncService $syncService,
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	#[Route('/_privacy/bootstrap', name: 'privacy_web_bootstrap', methods: ['GET'])]
	public function bootstrap(Request $request): JsonResponse
	{
		return $this->noStoreJson($this->consentService->getBootstrapPayload($request, $this->site()));
	}

	#[Route('/_privacy/consent', name: 'privacy_web_consent_get', methods: ['GET'])]
	public function getConsent(Request $request): JsonResponse
	{
		return $this->noStoreJson($this->consentService->getState($request, $this->site()));
	}

	#[Route('/_privacy/consent', name: 'privacy_web_consent_post', methods: ['POST'])]
	public function recordConsent(Request $request): JsonResponse
	{
		if (!$this->isSameOriginRequest($request) || !$this->isJsonContentType($request)) {
			return $this->noStoreJson(['error' => 'Cross-origin or non-JSON consent write rejected.'], JsonResponse::HTTP_FORBIDDEN);
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		$site = $this->site();
		$result = $this->consentService->record($data, $request, $site);
		$response = $this->noStoreJson($result);
		$this->attachSubjectCookie($response, $request, $result, (int) ($site->getId() ?? 0));

		return $response;
	}

	#[Route('/_privacy/consent', name: 'privacy_web_consent_delete', methods: ['DELETE'])]
	public function withdrawConsent(Request $request): JsonResponse
	{
		if (!$this->isSameOriginRequest($request)) {
			return $this->noStoreJson(['error' => 'Cross-origin consent withdrawal rejected.'], JsonResponse::HTTP_FORBIDDEN);
		}

		$site = $this->site();
		$result = $this->consentService->withdraw($request, $site);
		$response = $this->noStoreJson($result);
		$this->attachSubjectCookie($response, $request, $result, (int) ($site->getId() ?? 0));

		return $response;
	}

	#[Route('/_privacy/receipt/{proofToken}', name: 'privacy_web_receipt', methods: ['GET'])]
	public function getReceipt(string $proofToken, Request $request): JsonResponse
	{
		$receipt = $this->consentService->findReceiptForRequest($proofToken, $request, $this->site());
		if (null === $receipt) {
			return $this->noStoreJson(['error' => 'Receipt not found.'], JsonResponse::HTTP_NOT_FOUND);
		}

		return $this->noStoreJson($receipt->toReceiptArray());
	}

	#[Route('/_privacy/sync-token', name: 'privacy_web_sync_token', methods: ['POST'])]
	public function mintSyncToken(Request $request): JsonResponse
	{
		if (!$this->isSameOriginRequest($request)) {
			return $this->noStoreJson(['error' => 'Cross-origin sync request rejected.'], JsonResponse::HTTP_FORBIDDEN);
		}
		$data = json_decode($request->getContent(), true);
		$targetSiteId = is_array($data) ? (int) ($data['targetSiteId'] ?? 0) : 0;
		if ($targetSiteId <= 0) {
			return $this->noStoreJson(['error' => 'targetSiteId is required.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		try {
			$token = $this->syncService->mintToken($request, $this->site(), $targetSiteId);
		} catch (AccessDeniedHttpException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], JsonResponse::HTTP_FORBIDDEN);
		}

		return $this->noStoreJson(['token' => $token, 'expiresIn' => 60]);
	}

	#[Route('/_privacy/sync-redeem', name: 'privacy_web_sync_redeem', methods: ['POST'])]
	public function redeemSyncToken(Request $request): JsonResponse
	{
		if (!$this->isSameOriginRequest($request)) {
			return $this->noStoreJson(['error' => 'Cross-origin sync redemption rejected.'], JsonResponse::HTTP_FORBIDDEN);
		}
		$data = json_decode($request->getContent(), true);
		$rawToken = is_array($data) && is_string($data['token'] ?? null) ? trim($data['token']) : '';
		if ('' === $rawToken) {
			return $this->noStoreJson(['error' => 'token is required.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		$site = $this->site();
		$redeemed = $this->syncService->redeemToken($rawToken, $request, $site);
		if (null === $redeemed) {
			return $this->noStoreJson(['redeemed' => false]);
		}

		$response = $this->noStoreJson(['redeemed' => true]);
		$this->attachSubjectCookie($response, $request, $redeemed, (int) ($site->getId() ?? 0));

		return $response;
	}

	#[Route('/_privacy/leak-report', name: 'privacy_web_leak_report', methods: ['POST'])]
	public function reportRuntimeLeak(Request $request): JsonResponse
	{
		if (!$this->isSameOriginRequest($request)) {
			return $this->noStoreJson(['error' => 'Invalid origin.'], JsonResponse::HTTP_FORBIDDEN);
		}

		$site = $this->site();
		$siteId = (int) ($site->getId() ?? 0);
		$ctx = $this->consentService->resolveGroupContext($site);
		if (true !== ($ctx['config']['leak_monitor_enabled'] ?? false)) {
			return $this->noStoreJson(['accepted' => false], JsonResponse::HTTP_FORBIDDEN);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['token'] ?? null) || !$this->consentService->verifyLeakMonitorToken($data['token'], $siteId)) {
			return $this->noStoreJson(['error' => 'Invalid or expired audit token.'], JsonResponse::HTTP_FORBIDDEN);
		}

		$findings = is_array($data['findings'] ?? null) ? array_slice($data['findings'], 0, 20) : [];
		$repo = $this->entityManager->getRepository(ConsentLeakFinding::class);
		$existingCount = $repo->count(['siteId' => $siteId]);
		$recorded = 0;

		foreach ($findings as $item) {
			if (!is_array($item) || $existingCount >= self::MAX_RUNTIME_FINDINGS_PER_SITE) {
				break;
			}
			$rawLayer = is_string($item['layer'] ?? null) ? $item['layer'] : 'runtime_network';
			$layer = in_array($rawLayer, self::ALLOWED_LAYERS, true) ? $rawLayer : 'runtime_network';
			$rawResType = is_string($item['resourceType'] ?? null) ? strtolower($item['resourceType']) : 'resource';
			$resourceType = in_array($rawResType, self::ALLOWED_RESOURCE_TYPES, true) ? $rawResType : 'resource';
			$identifier = is_string($item['identifier'] ?? null) ? substr($item['identifier'], 0, 512) : '';
			$url = is_string($item['url'] ?? null) ? substr($item['url'], 0, 512) : '/';
			if ('' === $identifier) {
				continue;
			}

			$fp = hash('sha256', implode('|', [$siteId, $layer, $resourceType, $identifier]));
			$existing = $repo->findOneBy(['siteId' => $siteId, 'fingerprint' => $fp]);
			if ($existing instanceof ConsentLeakFinding) {
				$existing->recordOccurrence();
			} else {
				$finding = new ConsentLeakFinding(
					scanId: null,
					siteId: $siteId,
					url: $url,
					profile: 'runtime_visitor',
					layer: $layer,
					severity: 'high',
					resourceType: $resourceType,
					identifier: $identifier,
					offendingPlugin: null,
					message: sprintf('Runtime pre-consent %s detected: %s', $resourceType, $identifier),
					remediation: 'Register this service in Consent Management or gate it behind window.iikiti.consent.isAllowed().',
				);
				$this->entityManager->persist($finding);
				++$existingCount;
			}
			++$recorded;
		}

		if ($recorded > 0) {
			$this->entityManager->flush();
		}

		return $this->noStoreJson(['accepted' => true, 'recorded' => $recorded]);
	}

	/**
	 * @param array<string,mixed> $result
	 */
	private function attachSubjectCookie(JsonResponse $response, Request $request, array $result, int $siteId = 0): void
	{
		$subjectId = $result['subjectId'] ?? null;
		$groupId = (int) ($result['consentGroupId'] ?? 0);
		if (!is_string($subjectId) || '' === $subjectId) {
			return;
		}
		$signed = $this->consentService->signSubjectId($subjectId, $groupId, $siteId);
		if (null === $signed) {
			return;
		}
		$cookie = Cookie::create(ConsentService::SESSION_COOKIE_NAME)->
			withValue($signed)->
			withExpires(time() + 31_536_000)->
			withPath('/')->
			withSecure($request->isSecure())->
			withHttpOnly(true)->
			withSameSite(Cookie::SAMESITE_LAX);

		$domain = $result['cookieDomain'] ?? null;
		if (is_string($domain) && '' !== $domain) {
			$cookie = $cookie->withDomain($domain);
		}
		$response->headers->setCookie($cookie);
	}

	private function isJsonContentType(Request $request): bool
	{
		$ct = strtolower($request->headers->get('Content-Type') ?? '');

		return str_starts_with($ct, 'application/json');
	}

	private function isSameOriginRequest(Request $request): bool
	{
		$secFetchSite = strtolower($request->headers->get('Sec-Fetch-Site') ?? '');
		if ('cross-site' === $secFetchSite) {
			return false;
		}

		$expectedOrigin = strtolower($request->getSchemeAndHttpHost());
		$origin = $request->headers->get('Origin');
		if (is_string($origin) && '' !== $origin) {
			return strtolower(rtrim($origin, '/')) === $expectedOrigin;
		}

		$referer = $request->headers->get('Referer');
		if (is_string($referer) && '' !== $referer) {
			$parts = parse_url($referer);
			if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
				$refOrigin = strtolower($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));

				return $refOrigin === $expectedOrigin;
			}
		}

		// Fail closed on mutating requests when both Origin and Referer are missing.
		return false;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function noStoreJson(array $data, int $status = JsonResponse::HTTP_OK): JsonResponse
	{
		$response = new JsonResponse($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function site(): Site
	{
		if (!SiteRegistry::hasCurrent()) {
			throw new NotFoundHttpException('No site.');
		}

		return SiteRegistry::getCurrent();
	}
}
