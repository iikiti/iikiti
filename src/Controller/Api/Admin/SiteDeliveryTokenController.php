<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\DeliveryToken;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\DeliveryTokenRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/site/{siteId}', requirements: ['siteId' => '\d+'])]
final readonly class SiteDeliveryTokenController
{
	private const int MAX_ACTIVE_TOKENS_PER_SITE = 25;

	public function __construct(
		private SiteRepository $sites,
		private DeliveryTokenRepository $tokens,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
		private EntityManagerInterface $entityManager,
		private ?SudoModeGuard $sudoModeGuard = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('/delivery-tokens', name: 'api_site_delivery_tokens_list', methods: ['GET'])]
	public function list(int $siteId): JsonResponse
	{
		$this->resolveAuthorizedSite($siteId);
		$items = [];
		foreach ($this->tokens->findBy(['site' => (string) $siteId], null, null, null, ['filterBySite' => false]) as $token) {
			$items[] = [
				'id' => $token->getId(),
				'label' => $token->getLabel(),
				'expiresAt' => $token->getExpiresAt()?->format(\DateTimeInterface::ATOM),
				'revokedAt' => $token->getRevokedAt()?->format(\DateTimeInterface::ATOM),
				'active' => $token->isActive(),
			];
		}

		return new JsonResponse(['items' => $items]);
	}

	#[Route('/delivery-tokens', name: 'api_site_delivery_tokens_create', methods: ['POST'])]
	public function create(int $siteId, Request $request): JsonResponse
	{
		$this->resolveAuthorizedSite($siteId);
		$this->sudoModeGuard?->requireRecentAuthentication();

		$activeCount = 0;
		foreach ($this->tokens->findBy(['site' => (string) $siteId], null, null, null, ['filterBySite' => false]) as $existing) {
			if ($existing->isActive()) {
				++$activeCount;
			}
		}
		if ($activeCount >= self::MAX_ACTIVE_TOKENS_PER_SITE) {
			throw new BadRequestHttpException(sprintf('Maximum of %d active delivery tokens per site reached.', self::MAX_ACTIVE_TOKENS_PER_SITE));
		}

		$payload = $this->decodeJsonBody($request);
		$label = is_string($payload['label'] ?? null) ? trim($payload['label']) : '';
		if ('' === $label || strlen($label) > 120) {
			throw new BadRequestHttpException('A token label (1-120 chars) is required.');
		}

		$expiresAt = null;
		if (is_string($payload['expiresAt'] ?? null) && '' !== trim($payload['expiresAt'])) {
			try {
				$expiresAt = new \DateTimeImmutable($payload['expiresAt']);
			} catch (\Throwable $exception) {
				throw new BadRequestHttpException('Invalid expiresAt timestamp.', $exception);
			}
		}

		$rawToken = DeliveryToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$user = $this->security->getUser();
		$creatorId = $user instanceof User && null !== $user->getId() ? $user->getId() : 0;

		$token = new DeliveryToken();
		$token->setSiteId((string) $siteId);
		$token->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$token->setCreatorId($creatorId);
		$token->setLabel($label);
		$token->setTokenHash(hash('sha256', $rawToken));
		$token->setExpiresAt($expiresAt);

		$this->entityManager->persist($token);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Created delivery token "%s" for site #%d', $label, $siteId),
			action: 'delivery_token_created',
			objectType: 'DeliveryToken',
			objectId: $token->getId(),
			details: [
				'token_id' => $token->getId(),
				'label' => $label,
			],
			siteId: $siteId,
		);

		return new JsonResponse([
			'id' => $token->getId(),
			'label' => $label,
			'token' => $rawToken,
			'expiresAt' => $expiresAt?->format(\DateTimeInterface::ATOM),
		], Response::HTTP_CREATED);
	}

	#[Route('/delivery-tokens/{tokenId}', name: 'api_site_delivery_tokens_revoke', requirements: ['tokenId' => '\d+'], methods: ['DELETE'])]
	public function revoke(int $siteId, int $tokenId): JsonResponse
	{
		$this->resolveAuthorizedSite($siteId);
		$this->sudoModeGuard?->requireRecentAuthentication();
		$token = $this->tokens->find($tokenId, options: ['filterBySite' => false]);
		if (!$token instanceof DeliveryToken || (string) $token->getSiteId() !== (string) $siteId) {
			throw new NotFoundHttpException('Delivery token not found.');
		}

		$token->revoke();
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Revoked delivery token #%d for site #%d', $tokenId, $siteId),
			action: 'delivery_token_revoked',
			objectType: 'DeliveryToken',
			objectId: $tokenId,
			details: ['token_id' => $tokenId],
			siteId: $siteId,
		);

		return new JsonResponse(['revoked' => true, 'id' => $tokenId]);
	}

	#[Route('/delivery-settings', name: 'api_site_delivery_settings_get', methods: ['GET'])]
	public function getSettings(int $siteId): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		$raw = $site->getConfiguration()->get('delivery');

		return new JsonResponse([
			'anonymousAccess' => is_array($raw) && true === ($raw['anonymousAccess'] ?? false),
		]);
	}

	#[Route('/delivery-settings', name: 'api_site_delivery_settings_update', methods: ['PUT'])]
	public function updateSettings(int $siteId, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		$this->sudoModeGuard?->requireRecentAuthentication();
		$payload = $this->decodeJsonBody($request);
		$anonymousAccess = true === ($payload['anonymousAccess'] ?? false);

		$site->getConfiguration()->set('delivery', ['anonymousAccess' => $anonymousAccess]);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated delivery settings for site #%d', $siteId),
			action: 'delivery_settings_updated',
			objectType: 'Site',
			objectId: $siteId,
			details: ['anonymous_access' => $anonymousAccess],
			siteId: $siteId,
		);

		return new JsonResponse(['anonymousAccess' => $anonymousAccess]);
	}

	private function resolveAuthorizedSite(int $siteId): Site
	{
		$site = $this->sites->find($siteId);
		if (!$site instanceof Site) {
			throw new NotFoundHttpException(sprintf('Site %d not found.', $siteId));
		}

		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			throw new AccessDeniedHttpException('You do not have permission to manage delivery settings for this site.');
		}

		return $site;
	}

	/** @return array<string,mixed> */
	private function decodeJsonBody(Request $request): array
	{
		try {
			$decoded = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new BadRequestHttpException('Invalid JSON request body.', $exception);
		}

		if (!is_array($decoded)) {
			throw new BadRequestHttpException('JSON body must be an object.');
		}

		return $decoded;
	}
}
