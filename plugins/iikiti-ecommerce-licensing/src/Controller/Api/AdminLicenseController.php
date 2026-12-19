<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use iikiti\Extension\EcommerceLicensing\Entity\LicenseActivation;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;
use iikiti\Extension\EcommerceLicensing\Entity\LicenseSigningKey;
use iikiti\Extension\EcommerceLicensing\Service\LicenseActivationService;
use iikiti\Extension\EcommerceLicensing\Service\LicenseIssuanceService;
use iikiti\Extension\EcommerceLicensing\Service\LicenseLifecycleService;
use iikiti\Extension\EcommerceLicensing\Service\OfflineLeaseSigner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceLicensingBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::SUPPORT)]
#[Route('/api/admin/ecommerce/licenses')]
final class AdminLicenseController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly LicenseIssuanceService $issuanceService,
		private readonly LicenseLifecycleService $lifecycleService,
		private readonly LicenseActivationService $activationService,
		private readonly OfflineLeaseSigner $leaseSigner,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_licenses_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$criteria = ['siteId' => $siteId];

		$state = $request->query->get('state');
		if (is_string($state) && '' !== trim($state)) {
			$criteria['state'] = trim($state);
		}
		$email = $request->query->get('email');
		if (is_string($email) && '' !== trim($email)) {
			$criteria['customerEmail'] = strtolower(trim($email));
		}
		$orderId = $request->query->get('orderId');
		if (is_numeric($orderId) && (int) $orderId > 0) {
			$criteria['orderId'] = (int) $orderId;
		}

		/** @var list<License> $licenses */
		$licenses = $this->entityManager->getRepository(License::class)->findBy($criteria, ['issuedAt' => 'DESC'], 200);
		$policyIds = array_values(array_unique(array_map(static fn (License $l): int => $l->getPolicyId(), $licenses)));
		$policiesById = [];
		if ([] !== $policyIds) {
			/** @var list<LicensePolicy> $policies */
			$policies = $this->entityManager->getRepository(LicensePolicy::class)->findBy(['id' => $policyIds]);
			foreach ($policies as $policy) {
				if (null !== $policy->getId()) {
					$policiesById[$policy->getId()] = $policy;
				}
			}
		}

		$licenseIds = array_values(array_filter(array_map(static fn (License $l): ?int => $l->getId(), $licenses), static fn (?int $id): bool => null !== $id));
		$activationsByLicense = [];
		if ([] !== $licenseIds) {
			/** @var list<LicenseActivation> $activations */
			$activations = $this->entityManager->getRepository(LicenseActivation::class)->findBy(
				['siteId' => $siteId, 'licenseId' => $licenseIds, 'deactivatedAt' => null],
				['activatedAt' => 'DESC'],
			);
			foreach ($activations as $activation) {
				$activationsByLicense[$activation->getLicenseId()][] = $activation->toPublicArray();
			}
		}

		$items = [];
		foreach ($licenses as $license) {
			$policyObj = $policiesById[$license->getPolicyId()] ?? null;
			$prefix = null !== $policyObj ? $policyObj->getKeyPrefix() : 'LIC';
			$row = $license->toMaskedArray($prefix);
			$row['activations'] = $activationsByLicense[$license->getId() ?? 0] ?? [];
			$items[] = $row;
		}

		$response = $this->json(['licenses' => $items]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/issue', name: 'api_admin_ecommerce_licenses_issue', methods: ['POST'])]
	public function issue(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = $this->decodeJsonBody($request);

		$policyId = isset($data['policyId']) ? (int) $data['policyId'] : 0;
		$email = isset($data['customerEmail']) && is_string($data['customerEmail']) ? $data['customerEmail'] : '';
		$userId = isset($data['userId']) && is_numeric($data['userId']) && (int) $data['userId'] > 0 ? (int) $data['userId'] : null;
		$maxSeats = isset($data['maxSeats']) && is_numeric($data['maxSeats']) ? (int) $data['maxSeats'] : null;
		$expiresAt = null;
		if (isset($data['expiresAt']) && is_string($data['expiresAt']) && '' !== trim($data['expiresAt'])) {
			try {
				$expiresAt = new \DateTimeImmutable($data['expiresAt']);
			} catch (\Throwable) {
				return $this->json(['error' => 'Invalid expiresAt date format.'], 400);
			}
		}

		try {
			$issued = $this->issuanceService->issueManual(
				siteId: $siteId,
				policyId: $policyId,
				customerEmail: $email,
				userId: $userId,
				maxSeatsOverride: $maxSeats,
				expiresAtOverride: $expiresAt,
				actorType: 'user',
			);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 400);
		}

		$policy = $this->entityManager->find(LicensePolicy::class, $policyId);
		$prefix = $policy instanceof LicensePolicy ? $policy->getKeyPrefix() : 'LIC';

		$response = $this->json([
			'license' => $issued['license']->toMaskedArray($prefix),
			'licenseKey' => $issued['rawKey'],
		], 201);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/{id<\d+>}/suspend', name: 'api_admin_ecommerce_licenses_suspend', methods: ['POST'])]
	public function suspend(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = $this->decodeJsonBody($request);
		$reason = isset($data['reason']) && is_string($data['reason']) ? $data['reason'] : '';

		try {
			$license = $this->lifecycleService->suspend($siteId, $id, $reason, 'user');
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json($license->toMaskedArray());
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/{id<\d+>}/reactivate', name: 'api_admin_ecommerce_licenses_reactivate', methods: ['POST'])]
	public function reactivate(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = $this->decodeJsonBody($request);
		$newExpiresAt = null;
		if (isset($data['expiresAt']) && is_string($data['expiresAt']) && '' !== trim($data['expiresAt'])) {
			try {
				$newExpiresAt = new \DateTimeImmutable($data['expiresAt']);
			} catch (\Throwable) {
				return $this->json(['error' => 'Invalid expiresAt date format.'], 400);
			}
		}

		try {
			$license = $this->lifecycleService->reactivate($siteId, $id, $newExpiresAt, 'user');
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json($license->toMaskedArray());
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/{id<\d+>}/revoke', name: 'api_admin_ecommerce_licenses_revoke', methods: ['POST'])]
	public function revoke(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = $this->decodeJsonBody($request);
		$reason = isset($data['reason']) && is_string($data['reason']) && '' !== trim($data['reason']) ? $data['reason'] : 'admin_revoked';

		try {
			$license = $this->lifecycleService->revoke($siteId, $id, $reason, 'user');
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json($license->toMaskedArray());
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/{id<\d+>}/seats', name: 'api_admin_ecommerce_licenses_seats', methods: ['PATCH'])]
	public function updateSeats(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = $this->decodeJsonBody($request);
		$maxSeats = array_key_exists('maxSeats', $data) && null !== $data['maxSeats'] ? (int) $data['maxSeats'] : null;

		try {
			$license = $this->lifecycleService->updateMaxSeats($siteId, $id, $maxSeats, 'user');
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		}

		return $this->json($license->toMaskedArray());
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/{id<\d+>}/activations/{activationId<\d+>}/deactivate', name: 'api_admin_ecommerce_licenses_deactivate_seat', methods: ['POST'])]
	public function deactivateSeat(int $id, int $activationId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		try {
			$activation = $this->activationService->deactivateByActivationId($siteId, $id, $activationId, LicenseActivation::ACTOR_ADMIN);
		} catch (\InvalidArgumentException|\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		}

		return $this->json(['deactivated' => true, 'activation' => $activation]);
	}

	#[Route('/policies', name: 'api_admin_ecommerce_license_policies_list', methods: ['GET'])]
	public function listPolicies(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<LicensePolicy> $policies */
		$policies = $this->entityManager->getRepository(LicensePolicy::class)->findBy(
			['siteId' => $siteId],
			['id' => 'DESC'],
			200,
		);

		return $this->json([
			'policies' => array_map(static fn (LicensePolicy $p): array => $p->toPublicArray(), $policies),
		]);
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/policies', name: 'api_admin_ecommerce_license_policies_create', methods: ['POST'])]
	public function createPolicy(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = $this->decodeJsonBody($request);
		$productId = isset($data['productId']) ? (int) $data['productId'] : 0;
		if ($productId <= 0) {
			return $this->json(['error' => 'productId is required.'], 400);
		}

		$variantId = isset($data['variantId']) && is_numeric($data['variantId']) && (int) $data['variantId'] > 0 ? (int) $data['variantId'] : null;
		$subscriptionPlanId = isset($data['subscriptionPlanId']) && is_numeric($data['subscriptionPlanId']) && (int) $data['subscriptionPlanId'] > 0 ? (int) $data['subscriptionPlanId'] : null;
		$validationError = $this->validatePolicyReferences($siteId, $productId, $variantId, $subscriptionPlanId);
		if (null !== $validationError) {
			return $validationError;
		}

		$policy = new LicensePolicy(
			siteId: $siteId,
			productId: $productId,
			variantId: $variantId,
			keyPrefix: isset($data['keyPrefix']) && is_string($data['keyPrefix']) ? $data['keyPrefix'] : 'LIC',
			maxSeats: isset($data['maxSeats']) && is_numeric($data['maxSeats']) ? (int) $data['maxSeats'] : null,
			activationMode: isset($data['activationMode']) && is_string($data['activationMode']) ? $data['activationMode'] : LicensePolicy::MODE_DEVICE_FINGERPRINT,
			validityDays: isset($data['validityDays']) && is_numeric($data['validityDays']) ? (int) $data['validityDays'] : null,
			offlineLeaseTtlSeconds: isset($data['offlineLeaseTtlSeconds']) && is_numeric($data['offlineLeaseTtlSeconds']) ? (int) $data['offlineLeaseTtlSeconds'] : 604800,
			allowCustomerDeactivation: (bool) ($data['allowCustomerDeactivation'] ?? true),
			includeKeyInEmail: (bool) ($data['includeKeyInEmail'] ?? false),
			subscriptionPlanId: $subscriptionPlanId,
			entitlementsJson: isset($data['entitlements']) && is_array($data['entitlements']) ? $data['entitlements'] : [],
			enabled: (bool) ($data['enabled'] ?? true),
		);

		$this->entityManager->persist($policy);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created license policy #%d for product #%d', (int) $policy->getId(), $productId),
			action: 'ecom_lic_policy_saved',
			objectType: 'ecommerce_license_policy',
			objectId: $policy->getId(),
			afterState: $policy->toPublicArray(),
			siteId: $siteId,
			actorType: 'user',
		);

		return $this->json($policy->toPublicArray(), 201);
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/policies/{id<\d+>}', name: 'api_admin_ecommerce_license_policies_update', methods: ['PUT'])]
	public function updatePolicy(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$policy = $this->entityManager->getRepository(LicensePolicy::class)->findOneBy([
			'id' => $id,
			'siteId' => $siteId,
		]);
		if (!$policy instanceof LicensePolicy) {
			return $this->json(['error' => 'Policy not found.'], 404);
		}

		$data = $this->decodeJsonBody($request);
		if (isset($data['keyPrefix']) && is_string($data['keyPrefix'])) {
			$policy->setKeyPrefix($data['keyPrefix']);
		}
		if (array_key_exists('maxSeats', $data)) {
			$policy->setMaxSeats(is_numeric($data['maxSeats']) ? (int) $data['maxSeats'] : null);
		}
		if (isset($data['activationMode']) && is_string($data['activationMode'])) {
			$policy->setActivationMode($data['activationMode']);
		}
		if (array_key_exists('validityDays', $data)) {
			$policy->setValidityDays(is_numeric($data['validityDays']) ? (int) $data['validityDays'] : null);
		}
		if (isset($data['offlineLeaseTtlSeconds']) && is_numeric($data['offlineLeaseTtlSeconds'])) {
			$policy->setOfflineLeaseTtlSeconds((int) $data['offlineLeaseTtlSeconds']);
		}
		if (isset($data['allowCustomerDeactivation'])) {
			$policy->setAllowCustomerDeactivation((bool) $data['allowCustomerDeactivation']);
		}
		if (isset($data['includeKeyInEmail'])) {
			$policy->setIncludeKeyInEmail((bool) $data['includeKeyInEmail']);
		}
		$nextSubscriptionPlanId = array_key_exists('subscriptionPlanId', $data) ?
			(is_numeric($data['subscriptionPlanId']) && (int) $data['subscriptionPlanId'] > 0 ? (int) $data['subscriptionPlanId'] : null) :
			$policy->getSubscriptionPlanId();
		$validationError = $this->validatePolicyReferences($siteId, $policy->getProductId(), $policy->getVariantId(), $nextSubscriptionPlanId);
		if (null !== $validationError) {
			return $validationError;
		}
		if (array_key_exists('subscriptionPlanId', $data)) {
			$policy->setSubscriptionPlanId($nextSubscriptionPlanId);
		}
		if (isset($data['entitlements']) && is_array($data['entitlements'])) {
			$policy->setEntitlementsJson($data['entitlements']);
		}
		if (isset($data['enabled'])) {
			$policy->setEnabled((bool) $data['enabled']);
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated license policy #%d', $id),
			action: 'ecom_lic_policy_saved',
			objectType: 'ecommerce_license_policy',
			objectId: $id,
			afterState: $policy->toPublicArray(),
			siteId: $siteId,
			actorType: 'user',
		);

		return $this->json($policy->toPublicArray());
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/policies/{id<\d+>}', name: 'api_admin_ecommerce_license_policies_delete', methods: ['DELETE'])]
	public function deletePolicy(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$policy = $this->entityManager->getRepository(LicensePolicy::class)->findOneBy([
			'id' => $id,
			'siteId' => $siteId,
		]);
		if (!$policy instanceof LicensePolicy) {
			return $this->json(['error' => 'Policy not found.'], 404);
		}

		$licenseCount = $this->entityManager->getRepository(License::class)->count([
			'siteId' => $siteId,
			'policyId' => $id,
		]);
		if ($licenseCount > 0) {
			return $this->json(['error' => 'Cannot delete a policy with issued licenses. Disable it instead.'], 409);
		}

		$beforeState = $policy->toPublicArray();
		$this->entityManager->remove($policy);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted license policy #%d', $id),
			action: 'ecom_lic_policy_deleted',
			objectType: 'ecommerce_license_policy',
			objectId: $id,
			beforeState: $beforeState,
			siteId: $siteId,
			actorType: 'user',
		);

		return $this->json(['deleted' => true]);
	}

	#[Route('/signing-keys', name: 'api_admin_ecommerce_license_signing_keys_list', methods: ['GET'])]
	public function listSigningKeys(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<LicenseSigningKey> $keys */
		$keys = $this->entityManager->getRepository(LicenseSigningKey::class)->findBy(
			['siteId' => $siteId],
			['createdAt' => 'DESC'],
			50,
		);

		return $this->json([
			'keys' => array_map(static fn (LicenseSigningKey $k): array => [
				...$k->toPublicJwk(),
				'createdAt' => $k->getCreatedAt()->format(\DateTimeInterface::ATOM),
				'rotatedAt' => $k->getRotatedAt()?->format(\DateTimeInterface::ATOM),
			], $keys),
		]);
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/signing-keys/rotate', name: 'api_admin_ecommerce_license_signing_keys_rotate', methods: ['POST'])]
	public function rotateSigningKey(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$newKey = $this->leaseSigner->rotate($siteId, 'user');

		return $this->json([
			'key' => [
				...$newKey->toPublicJwk(),
				'createdAt' => $newKey->getCreatedAt()->format(\DateTimeInterface::ATOM),
			],
		], 201);
	}

	private function validatePolicyReferences(
		int $siteId,
		int $productId,
		?int $variantId,
		?int $subscriptionPlanId,
	): ?JsonResponse {
		$conn = $this->entityManager->getConnection();
		$objectsTable = $this->tableNames->resolve('objects');

		$foundProduct = $conn->fetchOne(
			sprintf('SELECT 1 FROM %s WHERE id = :productId AND site_id = :siteId', $objectsTable),
			['productId' => $productId, 'siteId' => $siteId],
		);
		if (false === $foundProduct) {
			return $this->json(['error' => sprintf('Product #%d was not found on this site.', $productId)], 422);
		}

		if (null !== $variantId) {
			$variantsTable = $this->tableNames->resolve('ecommerce_product_variants');
			$variantProductId = $conn->fetchOne(
				sprintf('SELECT product_id FROM %s WHERE id = :variantId AND site_id = :siteId', $variantsTable),
				['variantId' => $variantId, 'siteId' => $siteId],
			);
			if (false === $variantProductId) {
				return $this->json(['error' => sprintf('Variant #%d was not found on this site.', $variantId)], 422);
			}
			if ((int) $variantProductId !== $productId) {
				return $this->json(['error' => sprintf('Variant #%d does not belong to product #%d.', $variantId, $productId)], 422);
			}
		}

		if (null !== $subscriptionPlanId) {
			$plansTable = $this->tableNames->resolve('ecommerce_subscription_plans');
			if ($conn->createSchemaManager()->tablesExist(['ecommerce_subscription_plans'])) {
				$foundPlan = $conn->fetchOne(
					sprintf('SELECT 1 FROM %s WHERE id = :planId AND site_id = :siteId', $plansTable),
					['planId' => $subscriptionPlanId, 'siteId' => $siteId],
				);
				if (false === $foundPlan) {
					return $this->json(['error' => sprintf('Subscription plan #%d was not found on this site.', $subscriptionPlanId)], 422);
				}
			}
		}

		return null;
	}

	/** @return array<string, mixed> */
	private function decodeJsonBody(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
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
