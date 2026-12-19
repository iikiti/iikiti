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
use iikiti\CMS\Url\UriHelper;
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
	private const int MAX_ORIGINS = 10;

	public function __construct(
		private SiteRepository $sites,
		private DeliveryTokenRepository $tokens,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
		private EntityManagerInterface $entityManager,
		private ?SudoModeGuard $sudoModeGuard = null,
		private ?AuditRecorder $auditRecorder = null,
		#[\Symfony\Component\DependencyInjection\Attribute\Autowire('%kernel.environment%')]
		private string $environment = 'prod',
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
		$settings = is_array($raw) ? $raw : [];

		return new JsonResponse([
			'anonymousAccess' => true === ($settings['anonymousAccess'] ?? false),
			'previewOrigins' => is_array($settings['previewOrigins'] ?? null) ? array_values($settings['previewOrigins']) : [],
			'previewUrlTemplate' => is_string($settings['previewUrlTemplate'] ?? null) ? $settings['previewUrlTemplate'] : null,
			'corsAllowedOrigins' => is_array($settings['corsAllowedOrigins'] ?? null) ? array_values($settings['corsAllowedOrigins']) : [],
		]);
	}

	#[Route('/delivery-settings', name: 'api_site_delivery_settings_update', methods: ['PUT'])]
	public function updateSettings(int $siteId, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($siteId);
		$this->sudoModeGuard?->requireRecentAuthentication();
		$payload = $this->decodeJsonBody($request);

		$existing = $site->getConfiguration()->get('delivery');
		$merged = is_array($existing) ? $existing : [];

		if (array_key_exists('anonymousAccess', $payload)) {
			$merged['anonymousAccess'] = true === $payload['anonymousAccess'];
		} else {
			$merged['anonymousAccess'] = true === ($merged['anonymousAccess'] ?? false);
		}

		if (array_key_exists('previewOrigins', $payload)) {
			$merged['previewOrigins'] = $this->validateOriginList($payload['previewOrigins'], 'previewOrigins');
		} else {
			$merged['previewOrigins'] = is_array($merged['previewOrigins'] ?? null) ? array_values($merged['previewOrigins']) : [];
		}

		if (array_key_exists('corsAllowedOrigins', $payload)) {
			$merged['corsAllowedOrigins'] = $this->validateOriginList($payload['corsAllowedOrigins'], 'corsAllowedOrigins');
		} else {
			$merged['corsAllowedOrigins'] = is_array($merged['corsAllowedOrigins'] ?? null) ? array_values($merged['corsAllowedOrigins']) : [];
		}

		if (array_key_exists('previewUrlTemplate', $payload)) {
			$merged['previewUrlTemplate'] = $this->validatePreviewUrlTemplate($payload['previewUrlTemplate'], $merged['previewOrigins']);
		} else {
			$existingTemplate = is_string($merged['previewUrlTemplate'] ?? null) ? $merged['previewUrlTemplate'] : null;
			// Re-validate stored template whenever previewOrigins changes so removed origins cannot remain active.
			$merged['previewUrlTemplate'] = null !== $existingTemplate ?
				$this->validatePreviewUrlTemplate($existingTemplate, $merged['previewOrigins']) :
				null;
		}

		$site->getConfiguration()->set('delivery', $merged);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated delivery settings for site #%d', $siteId),
			action: 'delivery_settings_updated',
			objectType: 'Site',
			objectId: $siteId,
			details: [
				'anonymous_access' => $merged['anonymousAccess'],
				'preview_origins_count' => count($merged['previewOrigins']),
				'cors_origins_count' => count($merged['corsAllowedOrigins']),
			],
			siteId: $siteId,
		);

		return new JsonResponse([
			'anonymousAccess' => $merged['anonymousAccess'],
			'previewOrigins' => $merged['previewOrigins'],
			'previewUrlTemplate' => $merged['previewUrlTemplate'],
			'corsAllowedOrigins' => $merged['corsAllowedOrigins'],
		]);
	}

	/** @return list<string> */
	private function validateOriginList(mixed $raw, string $field): array
	{
		if (!is_array($raw)) {
			throw new BadRequestHttpException(sprintf('%s must be an array of origin strings.', $field));
		}
		if (count($raw) > self::MAX_ORIGINS) {
			throw new BadRequestHttpException(sprintf('Maximum of %d origins allowed for %s.', self::MAX_ORIGINS, $field));
		}

		$validated = [];
		foreach ($raw as $item) {
			if (!is_string($item)) {
				throw new BadRequestHttpException(sprintf('Each entry in %s must be a string.', $field));
			}
			$origin = rtrim(trim($item), '/');
			if ('' === $origin) {
				continue;
			}
			if (str_contains($origin, '*')) {
				throw new BadRequestHttpException(sprintf('Wildcard origins are not permitted in %s.', $field));
			}
			$allowedSchemes = 'dev' === $this->environment ? ['https', 'http'] : ['https'];
			$url = UriHelper::parseAbsoluteAuthorityUrl($origin, $allowedSchemes);
			if (null === $url) {
				throw new BadRequestHttpException(sprintf('Invalid origin URL "%s" in %s. Must be https://host[:port] (http://localhost allowed in dev only).', $origin, $field));
			}
			$scheme = strtolower($url->getScheme());
			$host = strtolower((string) $url->getAsciiHost());
			$isLocalDev = 'dev' === $this->environment && 'http' === $scheme && in_array($host, ['localhost', '127.0.0.1'], true);
			if ('https' !== $scheme && !$isLocalDev) {
				throw new BadRequestHttpException(sprintf('Origin "%s" must use https:// (http://localhost allowed in dev only).', $origin));
			}
			$path = $url->getPath();
			if ('' !== $path && '/' !== $path) {
				throw new BadRequestHttpException(sprintf('Origin "%s" must contain only scheme, host, and optional port.', $origin));
			}
			$port = $url->getPort();
			$normalized = $scheme.'://'.$host.(null !== $port ? ':'.$port : '');
			$validated[$normalized] = $normalized;
		}

		return array_values($validated);
	}

	/** @param list<string> $previewOrigins */
	private function validatePreviewUrlTemplate(mixed $raw, array $previewOrigins): ?string
	{
		if (null === $raw) {
			return null;
		}
		if (!is_string($raw)) {
			throw new BadRequestHttpException('previewUrlTemplate must be a string or null.');
		}
		$template = trim($raw);
		if ('' === $template) {
			return null;
		}
		$probe = str_replace(['{path}', '{slug}', '{locale}', '{id}', '{type}'], ['sample', 'sample', 'en', '1', 'page'], $template);
		$origin = UriHelper::extractOrigin($probe);
		if (null === $origin) {
			throw new BadRequestHttpException('previewUrlTemplate must be a valid URL template.');
		}
		if (!in_array($origin, $previewOrigins, true)) {
			throw new BadRequestHttpException('previewUrlTemplate origin must be listed in previewOrigins.');
		}

		return $template;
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
