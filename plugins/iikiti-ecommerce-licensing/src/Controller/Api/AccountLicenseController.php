<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use iikiti\Extension\EcommerceLicensing\Entity\LicenseActivation;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;
use iikiti\Extension\EcommerceLicensing\Service\CustomerLicensePortalProvider;
use iikiti\Extension\EcommerceLicensing\Service\LicenseActivationService;
use iikiti\Extension\EcommerceLicensing\Service\LicenseKeyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceLicensingBundle::PLUGIN_SLUG)]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/ecommerce/v1/account/licenses')]
final class AccountLicenseController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly CustomerLicensePortalProvider $portalProvider,
		private readonly LicenseKeyService $keyService,
		private readonly LicenseActivationService $activationService,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.ecommerce_license_reveal')]
		private readonly RateLimiterFactory $revealLimiter,
	) {
	}

	#[Route('', name: 'api_ecommerce_v1_account_licenses_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();

		$response = $this->json([
			'licenses' => $this->portalProvider->listCustomerLicenses($siteId, $userId),
		]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/{id<\d+>}/reveal', name: 'api_ecommerce_v1_account_licenses_reveal', methods: ['POST'])]
	public function reveal(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();

		if (!$this->revealLimiter->create(sprintf('rev:%d:%d', $siteId, $userId))->consume(1)->isAccepted()) {
			return $this->noStoreJson([
				'error' => 'rate_limit_exceeded',
				'message' => 'Too many license key reveal attempts. Please wait a moment and try again.',
			], 429);
		}

		$license = $this->requireOwnedLicense($siteId, $userId, $id);
		$rawKey = $this->keyService->decryptLicenseKey(
			$siteId,
			$license->getPolicyId(),
			$license->getEncryptionKeyId(),
			$license->getKeyCiphertext(),
		);

		$this->auditRecorder->record(
			summary: sprintf('Customer revealed software license #%d', $id),
			action: 'ecom_lic_revealed',
			objectType: 'ecommerce_license',
			objectId: $id,
			siteId: $siteId,
			actorType: 'user',
		);

		return $this->noStoreJson([
			'id' => $license->getId(),
			'licenseKey' => $rawKey,
		], 200);
	}

	#[Route('/{id<\d+>}/activations/{activationId<\d+>}/deactivate', name: 'api_ecommerce_v1_account_licenses_deactivate', methods: ['POST'])]
	public function deactivate(int $id, int $activationId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();

		$license = $this->requireOwnedLicense($siteId, $userId, $id);
		$policy = $this->entityManager->find(LicensePolicy::class, $license->getPolicyId());
		if (!$policy instanceof LicensePolicy || !$policy->isAllowCustomerDeactivation()) {
			return $this->noStoreJson([
				'error' => 'customer_deactivation_disabled',
				'message' => 'Self-service device deactivation is not enabled for this license.',
			], 403);
		}

		try {
			$activation = $this->activationService->deactivateByActivationId(
				$siteId,
				$id,
				$activationId,
				LicenseActivation::ACTOR_CUSTOMER,
			);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], 404);
		}

		return $this->noStoreJson(['deactivated' => true, 'activation' => $activation], 200);
	}

	private function requireOwnedLicense(int $siteId, int $userId, int $licenseId): License
	{
		$license = $this->entityManager->getRepository(License::class)->findOneBy([
			'id' => $licenseId,
			'siteId' => $siteId,
			'userId' => $userId,
		]);
		if (!$license instanceof License) {
			throw $this->createNotFoundException('License not found.');
		}

		return $license;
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

	private function requireUserId(): int
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId() || (int) $user->getId() <= 0) {
			throw $this->createAccessDeniedException('Authentication is required.');
		}

		return (int) $user->getId();
	}
}
