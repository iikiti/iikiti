<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Controller\Api;

use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;
use iikiti\Extension\EcommerceLicensing\Service\LicenseActivationService;
use iikiti\Extension\EcommerceLicensing\Service\OfflineLeaseSigner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceLicensingBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/licenses')]
final class PublicLicenseApiController extends AbstractController
{
	public function __construct(
		private readonly LicenseActivationService $activationService,
		private readonly OfflineLeaseSigner $leaseSigner,
		#[Autowire(service: 'limiter.ecommerce_license_activate')]
		private readonly RateLimiterFactory $activateLimiter,
		#[Autowire(service: 'limiter.ecommerce_license_verify')]
		private readonly RateLimiterFactory $verifyLimiter,
	) {
	}

	#[Route('/activate', name: 'api_ecommerce_v1_licenses_activate', methods: ['POST'])]
	public function activate(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$ip = $request->getClientIp() ?? 'unknown';
		if (!$this->activateLimiter->create(sprintf('act:%d:%s', $siteId, $ip))->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'rate_limit_exceeded'], 429);
		}

		$data = $this->decodeJsonBody($request);
		$licenseKey = isset($data['licenseKey']) && is_string($data['licenseKey']) ? $data['licenseKey'] : '';
		$fingerprint = isset($data['fingerprint']) && is_string($data['fingerprint']) ? $data['fingerprint'] : '';
		$deviceLabel = isset($data['deviceLabel']) && is_string($data['deviceLabel']) ? $data['deviceLabel'] : '';

		if ('' === trim($licenseKey) || '' === trim($fingerprint)) {
			return $this->noStoreJson(['error' => 'licenseKey and fingerprint are required.'], 400);
		}

		try {
			$result = $this->activationService->activate(
				siteId: $siteId,
				rawKey: $licenseKey,
				fingerprint: $fingerprint,
				deviceLabel: $deviceLabel,
				clientIp: $request->getClientIp(),
				userAgent: $request->headers->get('User-Agent'),
			);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], 400);
		} catch (\DomainException $e) {
			$status = LicenseActivationService::ERROR_SEAT_LIMIT_REACHED === $e->getMessage() ? 409 : 403;

			return $this->noStoreJson(['error' => $e->getMessage()], $status);
		}

		return $this->noStoreJson($result, 200);
	}

	#[Route('/verify', name: 'api_ecommerce_v1_licenses_verify', methods: ['POST'])]
	public function verify(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$ip = $request->getClientIp() ?? 'unknown';
		if (!$this->verifyLimiter->create(sprintf('ver:%d:%s', $siteId, $ip))->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'rate_limit_exceeded'], 429);
		}

		$data = $this->decodeJsonBody($request);
		$licenseKey = isset($data['licenseKey']) && is_string($data['licenseKey']) ? $data['licenseKey'] : '';
		$fingerprint = isset($data['fingerprint']) && is_string($data['fingerprint']) ? $data['fingerprint'] : null;

		if ('' === trim($licenseKey)) {
			return $this->noStoreJson(['error' => 'licenseKey is required.'], 400);
		}

		try {
			$result = $this->activationService->verify($siteId, $licenseKey, $fingerprint);
		} catch (\DomainException $e) {
			return $this->noStoreJson(['valid' => false, 'error' => $e->getMessage()], 403);
		}

		return $this->noStoreJson($result, 200);
	}

	#[Route('/deactivate', name: 'api_ecommerce_v1_licenses_deactivate', methods: ['POST'])]
	public function deactivate(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$ip = $request->getClientIp() ?? 'unknown';
		if (!$this->activateLimiter->create(sprintf('deact:%d:%s', $siteId, $ip))->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'rate_limit_exceeded'], 429);
		}

		$data = $this->decodeJsonBody($request);
		$licenseKey = isset($data['licenseKey']) && is_string($data['licenseKey']) ? $data['licenseKey'] : '';
		$fingerprint = isset($data['fingerprint']) && is_string($data['fingerprint']) ? $data['fingerprint'] : '';

		if ('' === trim($licenseKey) || '' === trim($fingerprint)) {
			return $this->noStoreJson(['error' => 'licenseKey and fingerprint are required.'], 400);
		}

		try {
			$activation = $this->activationService->deactivate($siteId, $licenseKey, $fingerprint);
		} catch (\DomainException) {
			return $this->noStoreJson(['error' => LicenseActivationService::ERROR_INVALID_OR_INACTIVE], 403);
		}

		return $this->noStoreJson(['deactivated' => true, 'activation' => $activation], 200);
	}

	#[Route('/public-keys', name: 'api_ecommerce_v1_licenses_public_keys', methods: ['GET'])]
	public function publicKeys(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$keys = $this->leaseSigner->getPublicKeys($siteId);

		$response = $this->json(['keys' => $keys]);
		$response->headers->set('Cache-Control', 'public, max-age=300');

		return $response;
	}

	/** @return array<string, mixed> */
	private function decodeJsonBody(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}

	/** @param array<string, mixed> $payload */
	private function noStoreJson(array $payload, int $status): JsonResponse
	{
		$response = $this->json($payload, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}
}
