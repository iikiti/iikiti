<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\ConnectedAccounts\Analytics\ConnectedAccountAnalyticsSyncService;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderRegistry;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountUsageTracker;
use iikiti\CMS\ConnectedAccounts\ManualCredentialValidatingProviderInterface;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\ConnectedAccountSiteLinkRepository;
use iikiti\CMS\Repository\ConnectedAccountUsageRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin API for global Connected Accounts (OAuth 2.0 + PKCE, manual links,
 * resource/sub-resource discovery, site links, `<head>` tag injection, and "Where Used" audit).
 */
#[AsController]
#[Route('/api/admin/connected-accounts')]
final class ConnectedAccountAdminController extends AppController
{
	private const OAUTH_STATE_PREFIX = 'connected_acct_oauth_state_';
	private const OAUTH_STATE_TTL = 600;

	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly EntityManagerInterface $entityManager,
		private readonly ConnectedAccountRepository $accounts,
		private readonly ConnectedAccountSiteLinkRepository $siteLinks,
		private readonly ConnectedAccountUsageRepository $usages,
		private readonly ConnectedAccountProviderRegistry $providers,
		private readonly ConnectedAccountTokenManager $tokenManager,
		private readonly ConnectedAccountUsageTracker $usageTracker,
		private readonly ConnectedAccountAnalyticsSyncService $analyticsSync,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly SiteRepository $sites,
		private readonly AuditRecorder $auditRecorder,
		private readonly SudoModeGuard $sudoMode,
		#[Autowire(service: 'cache.app')]
		private readonly CacheItemPoolInterface $cache,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/providers', name: 'api_admin_connected_accounts_providers', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listProviders(): JsonResponse
	{
		$items = [];
		foreach ($this->providers->all() as $provider) {
			$items[] = [
				'key' => $provider->getKey(),
				'label' => $provider->getLabel(),
				'authType' => $provider->getAuthType(),
				'requiredScopes' => $provider->getRequiredScopes(),
				'supportsManualResource' => $provider->supportsManualResource(),
			];
		}

		return $this->json(['providers' => $items]);
	}

	#[Route('', name: 'api_admin_connected_accounts_list', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listAccounts(Request $request): JsonResponse
	{
		$providerFilter = $request->query->getString('provider');
		$rows = $this->accounts->findAllGlobal('' !== $providerFilter ? $providerFilter : null);

		$items = [];
		foreach ($rows as $account) {
			$id = (int) $account->getId();
			$summary = $account->toSummaryArray();
			$summary['siteLinksCount'] = count($this->siteLinks->findByAccount($id));
			$summary['usagesCount'] = $this->usages->countByAccount($id);
			$items[] = $summary;
		}

		return $this->json(['accounts' => $items]);
	}

	#[Route('/manual', name: 'api_admin_connected_accounts_manual', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function createManual(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireGlobalAdmin())) {
			return $denied;
		}
		$this->sudoMode->requireRecentAuthentication();

		$payload = $this->decodeJson($request);
		$providerKey = is_string($payload['provider'] ?? null) ? trim($payload['provider']) : '';
		$label = is_string($payload['label'] ?? null) ? trim($payload['label']) : '';
		if ('' === $providerKey || !$this->providers->has($providerKey)) {
			return $this->json(['error' => 'Invalid connected account provider.'], Response::HTTP_BAD_REQUEST);
		}
		if ('' === $label) {
			return $this->json(['error' => 'Account label is required.'], Response::HTTP_BAD_REQUEST);
		}

		$apiKey = is_string($payload['apiKey'] ?? null) ? trim($payload['apiKey']) : '';
		if ('' !== $apiKey) {
			$provider = $this->providers->get($providerKey);
			if ($provider instanceof ManualCredentialValidatingProviderInterface) {
				try {
					$provider->validateManualCredential($apiKey);
				} catch (\InvalidArgumentException $e) {
					return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
				}
			}
		}

		$user = $this->getUser();
		$account = new ConnectedAccount()->
			setProvider($providerKey)->
			setStatus(ConnectedAccount::STATUS_MANUAL)->
			setLabel($label)->
			setExternalId(is_string($payload['externalId'] ?? null) ? $payload['externalId'] : null);
		if ($user instanceof User && null !== $user->getId()) {
			$account->setCreatorId((int) $user->getId());
		}

		$this->entityManager->persist($account);
		$this->entityManager->flush();

		if ('' !== $apiKey) {
			$this->tokenManager->storeApiKey($account, $apiKey, preserveManualStatus: true);
		}

		$this->auditRecorder->record(sprintf('Created manual connected account "%s" (%s)', $label, $providerKey), 'connected_account_created', 'connected_account', (int) $account->getId(), null, null, ['provider' => $providerKey, 'mode' => 'manual']);

		return $this->json(['account' => $account->toSummaryArray()], Response::HTTP_CREATED);
	}

	#[Route('/{provider}/oauth/start', name: 'api_admin_connected_accounts_oauth_start', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function startOAuth(string $provider, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireGlobalAdmin())) {
			return $denied;
		}
		$this->sudoMode->requireRecentAuthentication();

		if (!$this->providers->has($provider)) {
			return $this->json(['error' => 'Unknown provider.'], Response::HTTP_NOT_FOUND);
		}
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		$redirectUri = $request->getSchemeAndHttpHost().'/admin/connected-accounts/oauth/callback';

		$state = bin2hex(random_bytes(24));
		$codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

		$item = $this->cache->getItem(self::OAUTH_STATE_PREFIX.$state);
		$item->set([
			'provider' => $provider,
			'userId' => (int) $user->getId(),
			'codeVerifier' => $codeVerifier,
			'redirectUri' => $redirectUri,
		]);
		$item->expiresAfter(self::OAUTH_STATE_TTL);
		$this->cache->save($item);

		$authUrl = $this->providers->get($provider)->buildAuthorizationUrl($state, $codeChallenge, $redirectUri, []);

		return $this->json(['authorizationUrl' => $authUrl, 'state' => $state]);
	}

	/**
	 * Exchanges OAuth authorization code + state posted by the Admin SPA callback
	 * (`/admin/connected-accounts/oauth/callback`) over the authenticated stateless Bearer API.
	 */
	#[Route('/{provider}/oauth/exchange', name: 'api_admin_connected_accounts_oauth_exchange', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function exchangeOAuth(string $provider, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireGlobalAdmin())) {
			return $denied;
		}
		$this->sudoMode->requireRecentAuthentication();

		if (!$this->providers->has($provider)) {
			return $this->json(['error' => 'Unknown provider.'], Response::HTTP_NOT_FOUND);
		}
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		$payload = $this->decodeJson($request);
		$code = is_string($payload['code'] ?? null) ? trim($payload['code']) : '';
		$state = is_string($payload['state'] ?? null) ? trim($payload['state']) : '';
		if ('' === $code || '' === $state) {
			return $this->json(['error' => 'Both code and state are required.'], Response::HTTP_BAD_REQUEST);
		}

		$cacheKey = self::OAUTH_STATE_PREFIX.$state;
		$item = $this->cache->getItem($cacheKey);
		if (!$item->isHit() || !is_array($stored = $item->get())) {
			return $this->json(['error' => 'OAuth state is invalid or expired.'], Response::HTTP_BAD_REQUEST);
		}
		$this->cache->deleteItem($cacheKey);

		if (($stored['provider'] ?? null) !== $provider || (int) ($stored['userId'] ?? 0) !== (int) $user->getId()) {
			return $this->json(['error' => 'OAuth state does not match the initiating administrator.'], Response::HTTP_FORBIDDEN);
		}

		$oauthClientConfig = [];
		if (is_string($payload['realmId'] ?? null) && '' !== trim($payload['realmId'])) {
			$realmId = trim($payload['realmId']);
			if (1 !== preg_match('/^[0-9]{1,32}$/D', $realmId)) {
				return $this->json(['error' => 'Invalid realmId format.'], Response::HTTP_BAD_REQUEST);
			}
			$oauthClientConfig['callback_realmId'] = $realmId;
		}
		if (is_string($payload['tenant'] ?? null) && '' !== trim($payload['tenant'])) {
			$tenant = trim($payload['tenant']);
			if (1 !== preg_match('/^(?:common|organizations|consumers|[0-9a-fA-F-]{36}|[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+)$/D', $tenant)) {
				return $this->json(['error' => 'Invalid tenant format.'], Response::HTTP_BAD_REQUEST);
			}
			$oauthClientConfig['callback_tenant'] = $tenant;
		}

		$tokens = $this->providers->get($provider)->exchangeCode(
			$code,
			(string) ($stored['codeVerifier'] ?? ''),
			(string) ($stored['redirectUri'] ?? ''),
			$oauthClientConfig,
		);

		$existing = null !== $tokens->externalId ?
			$this->accounts->findOneByProviderAndExternalId($provider, $tokens->externalId) :
			null;
		$account = $existing ?? new ConnectedAccount()->setProvider($provider);
		$account->setLabel($tokens->label ?? $this->providers->get($provider)->getLabel());
		$account->setExternalId($tokens->externalId);
		if (null === $existing) {
			$account->setCreatorId((int) $user->getId());
			$this->entityManager->persist($account);
			$this->entityManager->flush();
		}

		$this->tokenManager->storeTokens($account, $tokens);
		$this->auditRecorder->record(sprintf('Connected OAuth account #%d (%s)', (int) $account->getId(), $provider), 'connected_account_oauth', 'connected_account', (int) $account->getId(), null, null, ['provider' => $provider]);

		return $this->json(['account' => $account->toSummaryArray()], null === $existing ? Response::HTTP_CREATED : Response::HTTP_OK);
	}

	#[Route('/{id}/resources', name: 'api_admin_connected_accounts_resources', methods: ['GET'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listResources(int $id): JsonResponse
	{
		$account = $this->accounts->find($id);
		if (!$account instanceof ConnectedAccount || !$this->providers->has($account->getProvider())) {
			return $this->json(['error' => 'Connected account not found.'], Response::HTTP_NOT_FOUND);
		}
		if (ConnectedAccount::STATUS_MANUAL === $account->getStatus()) {
			return $this->json(['resources' => []]);
		}

		$token = $this->tokenManager->getValidAccessToken($account);
		$resources = $this->providers->get($account->getProvider())->listResources($account, $token);

		return $this->json(['resources' => array_map(static fn ($r): array => $r->toArray(), $resources)]);
	}

	#[Route('/{id}/resources/{resourceId}/sub-resources', name: 'api_admin_connected_accounts_sub_resources', methods: ['GET'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listSubResources(int $id, string $resourceId): JsonResponse
	{
		$account = $this->accounts->find($id);
		if (!$account instanceof ConnectedAccount || !$this->providers->has($account->getProvider())) {
			return $this->json(['error' => 'Connected account not found.'], Response::HTTP_NOT_FOUND);
		}
		if (ConnectedAccount::STATUS_MANUAL === $account->getStatus()) {
			return $this->json(['subResources' => []]);
		}

		$token = $this->tokenManager->getValidAccessToken($account);
		$sub = $this->providers->get($account->getProvider())->listSubResources($account, $token, $resourceId);

		return $this->json(['subResources' => array_map(static fn ($r): array => $r->toArray(), $sub)]);
	}

	#[Route('/{id}/site-links', name: 'api_admin_connected_accounts_site_links_list', methods: ['GET'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listSiteLinks(int $id): JsonResponse
	{
		$links = $this->siteLinks->findByAccount($id);
		$manageableSiteIds = $this->getManageableSiteIdSet(['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']);
		if (null !== $manageableSiteIds) {
			$links = array_values(array_filter(
				$links,
				static fn (ConnectedAccountSiteLink $l): bool => isset($manageableSiteIds[$l->getSiteId()]),
			));
		}

		return $this->json(['siteLinks' => array_map(static fn (ConnectedAccountSiteLink $l): array => $l->toArray(), $links)]);
	}

	#[Route('/{id}/site-links', name: 'api_admin_connected_accounts_site_links_create', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function createSiteLink(int $id, Request $request): JsonResponse
	{
		$account = $this->accounts->find($id);
		if (!$account instanceof ConnectedAccount) {
			return $this->json(['error' => 'Connected account not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->decodeJson($request);
		$siteId = is_numeric($payload['siteId'] ?? null) ? (int) $payload['siteId'] : 0;
		$resourceType = is_string($payload['resourceType'] ?? null) ? trim($payload['resourceType']) : '';
		$resourceId = is_string($payload['resourceId'] ?? null) ? trim($payload['resourceId']) : '';
		$resourceLabel = is_string($payload['resourceLabel'] ?? null) ? trim($payload['resourceLabel']) : $resourceId;
		if ($siteId <= 0 || '' === $resourceType || '' === $resourceId) {
			return $this->json(['error' => 'siteId, resourceType, and resourceId are required.'], Response::HTTP_BAD_REQUEST);
		}
		if (null !== ($denied = $this->requireSiteAccess($siteId, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			return $denied;
		}

		$link = new ConnectedAccountSiteLink(
			accountId: $id,
			siteId: $siteId,
			resourceType: $resourceType,
			resourceId: $resourceId,
			resourceLabel: $resourceLabel,
			resourceMetadata: is_array($payload['resourceMetadata'] ?? null) ? $payload['resourceMetadata'] : [],
		);
		$link->setInjectHeadTag((bool) ($payload['injectHeadTag'] ?? false));
		if (is_array($payload['headTagOptions'] ?? null)) {
			$link->setHeadTagOptions($payload['headTagOptions']);
		}

		$this->entityManager->persist($link);
		$this->entityManager->flush();

		if ($link->isInjectHeadTag()) {
			$this->usageTracker->recordUsage(
				accountId: $id,
				siteLinkId: (int) $link->getId(),
				siteId: $siteId,
				consumerPlugin: 'core:head_tag',
				consumerType: 'site_head_tag',
				consumerId: (string) $link->getId(),
				consumerLabel: $resourceLabel,
				purpose: sprintf('Site #%d <head> tag injection (%s)', $siteId, $resourceId),
			);
		}

		$this->auditRecorder->record(sprintf('Linked connected account #%d to site #%d (%s)', $id, $siteId, $resourceId), 'connected_account_site_linked', 'connected_account_site_link', (int) $link->getId(), null, null, ['accountId' => $id, 'siteId' => $siteId, 'resourceId' => $resourceId]);

		return $this->json(['siteLink' => $link->toArray()], Response::HTTP_CREATED);
	}

	#[Route('/{id}/usages', name: 'api_admin_connected_accounts_usages', methods: ['GET'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listUsages(int $id): JsonResponse
	{
		$rows = $this->usages->findByAccount($id);
		$manageableSiteIds = $this->getManageableSiteIdSet(['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']);
		if (null !== $manageableSiteIds) {
			$rows = array_values(array_filter(
				$rows,
				static fn ($u): bool => isset($manageableSiteIds[$u->getSiteId()]),
			));
		}

		return $this->json(['usages' => array_map(static fn ($u): array => $u->toArray(), $rows)]);
	}

	#[Route('/{id}', name: 'api_admin_connected_accounts_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_ADMIN')]
	public function deleteAccount(int $id, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireGlobalAdmin())) {
			return $denied;
		}
		$this->sudoMode->requireRecentAuthentication();

		$account = $this->accounts->find($id);
		if (!$account instanceof ConnectedAccount) {
			return $this->json(['error' => 'Connected account not found.'], Response::HTTP_NOT_FOUND);
		}

		$activeUsages = $this->usages->findByAccount($id);
		if ([] !== $activeUsages && !$request->query->getBoolean('force')) {
			return $this->json([
				'error' => 'Connected account is currently in use. Pass ?force=1 to disconnect anyway.',
				'usages' => array_map(static fn ($u): array => $u->toArray(), $activeUsages),
			], Response::HTTP_CONFLICT);
		}

		$this->entityManager->remove($account);
		$this->entityManager->flush();
		$this->auditRecorder->record(sprintf('Deleted connected account #%d (%s)', $id, $account->getProvider()), 'connected_account_deleted', 'connected_account', $id, null, null, ['provider' => $account->getProvider()]);

		return $this->json(['deleted' => true]);
	}

	#[Route('/site-links/{linkId}/sync-walkthrough', name: 'api_admin_connected_accounts_sync_walkthrough', methods: ['GET'], requirements: ['linkId' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function getSyncWalkthrough(int $linkId): JsonResponse
	{
		if (null !== ($denied = $this->requireLinkAccess($linkId, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			return $denied;
		}
		try {
			return $this->json($this->analyticsSync->buildWalkthrough($linkId));
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		}
	}

	#[Route('/site-links/{linkId}/sync-check', name: 'api_admin_connected_accounts_sync_check', methods: ['POST'], requirements: ['linkId' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function checkSync(int $linkId): JsonResponse
	{
		if (null !== ($denied = $this->requireLinkAccess($linkId, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			return $denied;
		}
		try {
			return $this->json($this->analyticsSync->inspectSiteLink($linkId));
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		}
	}

	#[Route('/site-links/{linkId}/sync-apply', name: 'api_admin_connected_accounts_sync_apply', methods: ['POST'], requirements: ['linkId' => '\d+'])]
	#[IsGranted('ROLE_ADMIN')]
	public function applySync(int $linkId): JsonResponse
	{
		if (null !== ($denied = $this->requireLinkAccess($linkId, ['ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			return $denied;
		}
		$this->sudoMode->requireRecentAuthentication();

		try {
			$result = $this->analyticsSync->applySync($linkId);
			$this->auditRecorder->record(sprintf('Applied analytics schema sync for site link #%d', $linkId), 'connected_account_synced', 'connected_account_site_link', $linkId, null, null, ['created' => $result['created'] ?? []]);

			return $this->json($result);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\RuntimeException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	#[Route('/site-links/{linkId}/gtm-export.json', name: 'api_admin_connected_accounts_gtm_export', methods: ['GET'], requirements: ['linkId' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function downloadGtmExport(int $linkId): Response
	{
		if (null !== ($denied = $this->requireLinkAccess($linkId, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			return $denied;
		}
		try {
			$payload = $this->analyticsSync->buildGtmExportForLink($linkId);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		}

		$json = (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

		return new Response($json, Response::HTTP_OK, [
			'Content-Type' => 'application/json; charset=utf-8',
			'Content-Disposition' => sprintf('attachment; filename="iikiti-gtm-import-%d.json"', $linkId),
			'X-Content-Type-Options' => 'nosniff',
		]);
	}

	#[Route('/sync-alerts', name: 'api_admin_connected_accounts_sync_alerts', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listSyncAlerts(Request $request): JsonResponse
	{
		$siteId = $request->query->has('siteId') ? $request->query->getInt('siteId') : null;
		if (null !== $siteId && null !== ($denied = $this->requireSiteAccess($siteId, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			return $denied;
		}

		$alerts = $this->analyticsSync->listAlerts($siteId);
		$manageableSiteIds = $this->getManageableSiteIdSet(['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']);
		if (null !== $manageableSiteIds) {
			$alerts = array_values(array_filter(
				$alerts,
				static fn (array $a): bool => isset($manageableSiteIds[(int) ($a['site_id'] ?? 0)]),
			));
		}

		return $this->json(['alerts' => $alerts]);
	}

	private function requireGlobalAdmin(): ?JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator privileges are required.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}

	/**
	 * @param list<string> $allowedSiteRoles
	 */
	private function requireSiteAccess(int $siteId, array $allowedSiteRoles): ?JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return null;
		}
		$site = $this->sites->find($siteId);
		if (!$site instanceof Site || !$this->siteAccessPolicy->canManageSite($user, $site, $allowedSiteRoles)) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}

	/**
	 * @param list<string> $allowedSiteRoles
	 */
	private function requireLinkAccess(int $linkId, array $allowedSiteRoles): ?JsonResponse
	{
		$link = $this->siteLinks->find($linkId);
		if (!$link instanceof ConnectedAccountSiteLink) {
			return $this->json(['error' => 'Connected account site link not found.'], Response::HTTP_NOT_FOUND);
		}

		return $this->requireSiteAccess($link->getSiteId(), $allowedSiteRoles);
	}

	/**
	 * Returns null for global admins (unrestricted), or a lookup map of manageable site IDs.
	 *
	 * @param list<string> $allowedSiteRoles
	 *
	 * @return array<int, true>|null
	 */
	private function getManageableSiteIdSet(array $allowedSiteRoles): ?array
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return [];
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return null;
		}
		$set = [];
		foreach ($this->siteAccessPolicy->getManageableSiteIds($user, $allowedSiteRoles) as $sid) {
			$set[(int) $sid] = true;
		}

		return $set;
	}

	/** @return array<string,mixed> */
	private function decodeJson(Request $request): array
	{
		$raw = $request->getContent();
		if ('' === trim($raw)) {
			return [];
		}
		try {
			$decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}
}
