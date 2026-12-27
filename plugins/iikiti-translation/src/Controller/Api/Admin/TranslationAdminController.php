<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Translation\TranslationJobService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Translation\Service\AiDraftTranslationOrchestrator;
use iikiti\Extension\Translation\Service\GlossaryService;
use iikiti\Extension\Translation\Service\TranslatableTargetRegistry;
use iikiti\Extension\Translation\Service\TranslationConnectorBindingService;
use iikiti\Extension\Translation\Service\TranslationConnectorRegistry;
use iikiti\Extension\Translation\Service\TranslationDriftService;
use iikiti\Extension\Translation\Service\TranslationExchangeService;
use iikiti\Extension\Translation\Service\TranslationMemoryService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-translation')]
#[Route('/api/admin/translation')]
#[IsGranted('ROLE_EDITOR')]
final class TranslationAdminController extends AppController
{
	private const MAX_IMPORT_REQUEST_BYTES = 11534336; // 11 MB raw JSON envelope cap

	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly ContentAccessPolicy $contentAccessPolicy,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/dashboard', name: 'api_admin_translation_dashboard', methods: ['GET'])]
	public function dashboard(
		Request $request,
		TranslationDriftService $driftService,
		AiDraftTranslationOrchestrator $aiOrchestrator,
		TranslationConnectorRegistry $connectorRegistry,
	): JsonResponse {
		[$site, $user, $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		try {
			$summary = $driftService->getCoverageSummary(
				$site,
				$this->nullableQuery($request, 'locale'),
				$this->nullableQuery($request, 'status'),
				$this->nullableQuery($request, 'objectType'),
				max(1, min(200, $request->query->getInt('limit', 50))),
				max(0, $request->query->getInt('offset', 0)),
			);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		$summary['aiAvailable'] = $aiOrchestrator->isAvailable($site);
		$summary['connectors'] = $connectorRegistry->listMetadata();
		$summary['defaultSourceLocale'] = $site->getDefaultLocale()?->getTag() ?? 'en';
		$summary['supportedLocales'] = array_map(static fn ($t): string => $t->getTag(), $site->getSupportedContentLocales() ?? []);

		return $this->noStoreJson($summary);
	}

	#[Route('/jobs', name: 'api_admin_translation_jobs', methods: ['GET'])]
	public function jobs(Request $request, TranslationJobService $jobService): JsonResponse
	{
		[$site, $user, $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		return $this->noStoreJson($jobService->listJobs(
			$site,
			$user,
			$this->nullableQuery($request, 'status'),
			$this->nullableQuery($request, 'targetLocale'),
			max(1, min(200, $request->query->getInt('limit', 100))),
			max(0, $request->query->getInt('offset', 0)),
		));
	}

	#[Route('/drift/scan', name: 'api_admin_translation_drift_scan', methods: ['POST'])]
	public function scanDrift(TranslationDriftService $driftService): JsonResponse
	{
		[$site, , $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		return $this->noStoreJson($driftService->scanSite($site));
	}

	#[Route('/ai-draft', name: 'api_admin_translation_ai_draft', methods: ['POST'])]
	public function aiDraft(
		Request $request,
		TranslatableTargetRegistry $targetRegistry,
		AiDraftTranslationOrchestrator $orchestrator,
	): JsonResponse {
		[$site, $user, $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}
		$objectType = is_string($body['objectType'] ?? null) ? trim($body['objectType']) : '';
		$objectId = is_numeric($body['objectId'] ?? null) ? (int) $body['objectId'] : 0;
		$sourceLocale = is_string($body['sourceLocale'] ?? null) ? trim($body['sourceLocale']) : ($site->getDefaultLocale()?->getTag() ?? 'en');
		$targetLocale = is_string($body['targetLocale'] ?? null) ? trim($body['targetLocale']) : '';
		$submitForReview = (bool) ($body['submitForReview'] ?? true);

		$provider = $targetRegistry->get($objectType);
		$object = null !== $provider && $objectId > 0 ? $provider->loadObject((int) $site->getId(), $objectId) : null;
		if (null === $object || '' === $targetLocale) {
			return $this->noStoreJson(['error' => 'Valid objectType, objectId, and targetLocale are required.'], Response::HTTP_BAD_REQUEST);
		}

		$accessContext = 'customcontententry' === $objectType ? 'object' : $objectType;
		if (!$this->contentAccessPolicy->canAccessTarget($user, $accessContext, 'write', $object)) {
			return $this->noStoreJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		try {
			$result = $orchestrator->translateObject($site, $objectType, $object, $sourceLocale, $targetLocale, $user, submitForReview: $submitForReview);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return $this->noStoreJson($result, $result['ok'] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
	}

	#[Route('/export', name: 'api_admin_translation_export', methods: ['POST'])]
	public function export(
		Request $request,
		TranslatableTargetRegistry $targetRegistry,
		TranslationExchangeService $exchange,
	): JsonResponse {
		[$site, $user, $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}
		$sourceLocale = is_string($body['sourceLocale'] ?? null) ? trim($body['sourceLocale']) : ($site->getDefaultLocale()?->getTag() ?? 'en');
		$targetLocale = is_string($body['targetLocale'] ?? null) ? trim($body['targetLocale']) : '';
		$format = is_string($body['format'] ?? null) ? trim($body['format']) : 'xliff21';
		$rawObjects = is_array($body['objects'] ?? null) ? $body['objects'] : [];

		$objects = [];
		foreach ($rawObjects as $ref) {
			if (!is_array($ref) || !is_string($ref['objectType'] ?? null) || !is_numeric($ref['objectId'] ?? null)) {
				continue;
			}
			$ot = trim($ref['objectType']);
			$oid = (int) $ref['objectId'];
			$obj = $targetRegistry->get($ot)?->loadObject((int) $site->getId(), $oid);
			$accessContext = 'customcontententry' === $ot ? 'object' : $ot;
			if (null === $obj || !$this->contentAccessPolicy->canAccessTarget($user, $accessContext, 'read', $obj)) {
				return $this->noStoreJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
			}
			$objects[] = ['objectType' => $ot, 'objectId' => $oid];
		}

		if ('' === $targetLocale || [] === $objects) {
			return $this->noStoreJson(['error' => 'targetLocale and at least one object reference are required.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			return $this->noStoreJson($exchange->export($site, $sourceLocale, $targetLocale, $objects, $format));
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/import', name: 'api_admin_translation_import', methods: ['POST'])]
	public function import(Request $request, TranslationExchangeService $exchange): JsonResponse
	{
		[$site, $user, $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		$raw = $request->getContent();
		if (strlen($raw) > self::MAX_IMPORT_REQUEST_BYTES) {
			return $this->noStoreJson(['error' => 'Import request exceeds maximum allowed size.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
		}

		$body = json_decode($raw, true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}
		$content = is_string($body['content'] ?? null) ? $body['content'] : '';
		$format = is_string($body['format'] ?? null) ? trim($body['format']) : 'xliff21';
		$dryRun = (bool) ($body['dryRun'] ?? true);
		$submitForReview = (bool) ($body['submitForReview'] ?? false);
		$updateTm = (bool) ($body['updateTm'] ?? true);

		if ('' === trim($content)) {
			return $this->noStoreJson(['error' => 'Import content is required.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			return $this->noStoreJson($exchange->import($site, $content, $format, $user, $dryRun, $submitForReview, $updateTm));
		} catch (\InvalidArgumentException|\JsonException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/tm', name: 'api_admin_translation_tm_list', methods: ['GET'])]
	public function listTm(Request $request, TranslationMemoryService $tm): JsonResponse
	{
		[$site, , $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		try {
			return $this->noStoreJson([
				'items' => $tm->listEntries(
					(int) $site->getId(),
					$this->nullableQuery($request, 'sourceLocale'),
					$this->nullableQuery($request, 'targetLocale'),
					$this->nullableQuery($request, 'search'),
				),
			]);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	#[Route('/tm', name: 'api_admin_translation_tm_upsert', methods: ['POST'])]
	public function upsertTm(Request $request, TranslationMemoryService $tm): JsonResponse
	{
		[$site, $user, $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}
		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}
		try {
			$id = $tm->upsertEntry(
				(int) $site->getId(),
				(string) ($body['sourceLocale'] ?? ''),
				(string) ($body['targetLocale'] ?? ''),
				(string) ($body['sourceText'] ?? ''),
				(string) ($body['targetText'] ?? ''),
				(string) ($body['origin'] ?? 'human'),
				(string) ($body['contextKey'] ?? ''),
				(int) ($body['qualityScore'] ?? 100),
				$user,
			);

			return $this->noStoreJson(['id' => $id], Response::HTTP_CREATED);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/tm/{id}', name: 'api_admin_translation_tm_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function updateTm(int $id, Request $request, TranslationMemoryService $tm): JsonResponse
	{
		[$site, , $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}
		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}
		try {
			$updated = $tm->updateEntry(
				(int) $site->getId(),
				$id,
				(string) ($body['targetText'] ?? ''),
				is_numeric($body['qualityScore'] ?? null) ? (int) $body['qualityScore'] : null,
			);

			return $this->noStoreJson(['updated' => $updated], $updated ? Response::HTTP_OK : Response::HTTP_NOT_FOUND);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/tm/lookup', name: 'api_admin_translation_tm_lookup', methods: ['POST'])]
	public function lookupTm(Request $request, TranslationMemoryService $tm): JsonResponse
	{
		[$site, , $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}
		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			return $this->noStoreJson([
				'matches' => $tm->lookup(
					$site,
					(string) ($body['sourceLocale'] ?? 'en'),
					(string) ($body['targetLocale'] ?? ''),
					(string) ($body['text'] ?? ''),
					(float) ($body['minSimilarity'] ?? 0.70),
					(int) ($body['limit'] ?? 5),
				),
			]);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	#[Route('/tm/{id}', name: 'api_admin_translation_tm_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function deleteTm(int $id, TranslationMemoryService $tm): JsonResponse
	{
		[$site, , $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		return $this->noStoreJson(['deleted' => $tm->deleteEntry((int) $site->getId(), $id)]);
	}

	#[Route('/glossary', name: 'api_admin_translation_glossary_list', methods: ['GET'])]
	public function listGlossary(Request $request, GlossaryService $glossary): JsonResponse
	{
		[$site, , $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		try {
			return $this->noStoreJson([
				'items' => $glossary->listTerms(
					(int) $site->getId(),
					$this->nullableQuery($request, 'sourceLocale'),
					$this->nullableQuery($request, 'targetLocale'),
				),
			]);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	#[Route('/glossary', name: 'api_admin_translation_glossary_upsert', methods: ['POST'])]
	public function upsertGlossary(Request $request, GlossaryService $glossary): JsonResponse
	{
		[$site, , $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}
		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}
		try {
			$id = $glossary->upsertTerm(
				(int) $site->getId(),
				(string) ($body['sourceLocale'] ?? 'en'),
				(string) ($body['targetLocale'] ?? ''),
				(string) ($body['sourceTerm'] ?? ''),
				is_string($body['targetTerm'] ?? null) ? $body['targetTerm'] : null,
				(bool) ($body['doNotTranslate'] ?? false),
				(bool) ($body['caseSensitive'] ?? false),
				(string) ($body['notes'] ?? ''),
			);

			return $this->noStoreJson(['id' => $id], Response::HTTP_CREATED);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/glossary/{id}', name: 'api_admin_translation_glossary_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function updateGlossary(int $id, Request $request, GlossaryService $glossary): JsonResponse
	{
		[$site, , $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}
		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}
		$updated = $glossary->updateTerm(
			(int) $site->getId(),
			$id,
			is_string($body['targetTerm'] ?? null) ? $body['targetTerm'] : null,
			(bool) ($body['doNotTranslate'] ?? false),
			(bool) ($body['caseSensitive'] ?? false),
			(string) ($body['notes'] ?? ''),
		);

		return $this->noStoreJson(['updated' => $updated], $updated ? Response::HTTP_OK : Response::HTTP_NOT_FOUND);
	}

	#[Route('/glossary/{id}', name: 'api_admin_translation_glossary_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function deleteGlossary(int $id, GlossaryService $glossary): JsonResponse
	{
		[$site, , $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return $err;
		}

		return $this->noStoreJson(['deleted' => $glossary->deleteTerm((int) $site->getId(), $id)]);
	}

	#[Route('/connectors/{key}', name: 'api_admin_translation_connector_get', methods: ['GET'])]
	public function getConnector(string $key, TranslationConnectorBindingService $bindings): JsonResponse
	{
		[$site, , $err] = $this->guardManagerAccess();
		if (null !== $err) {
			return $err;
		}
		$binding = $bindings->getBinding((int) $site->getId(), $key);
		if (null !== $binding) {
			$hasWebhook = is_string($binding['webhookSecretRef'] ?? null) && '' !== $binding['webhookSecretRef'];
			unset($binding['webhookSecretRef']);
			$config = is_array($binding['config'] ?? null) ? $binding['config'] : [];
			$binding['hasWebhookSecret'] = $hasWebhook;
			$binding['hasApiKeySecret'] = is_string($config['apiKeySecretRef'] ?? null) && '' !== $config['apiKeySecretRef'];
			$binding['hasTokenSecret'] = is_string($config['tokenSecretRef'] ?? null) && '' !== $config['tokenSecretRef'];
			unset($config['apiKeySecretRef'], $config['tokenSecretRef'], $config['webhookSecretRef']);
			$binding['config'] = $config;
		}

		return $this->noStoreJson(['binding' => $binding]);
	}

	#[Route('/connectors/{key}', name: 'api_admin_translation_connector_put', methods: ['PUT'])]
	public function putConnector(
		string $key,
		Request $request,
		TranslationConnectorBindingService $bindings,
		EntityManagerInterface $entityManager,
	): JsonResponse {
		[$site, $user, $err] = $this->guardManagerAccess();
		if (null !== $err) {
			return $err;
		}
		$body = json_decode($request->getContent(), true);
		if (!is_array($body)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}

		$accountId = is_numeric($body['connectedAccountId'] ?? null) ? (int) $body['connectedAccountId'] : 0;
		$account = $accountId > 0 ? $entityManager->find(ConnectedAccount::class, $accountId) : null;
		if (!$account instanceof ConnectedAccount) {
			return $this->noStoreJson(['error' => 'ConnectedAccount not found.'], Response::HTTP_BAD_REQUEST);
		}
		$accountSiteId = (int) $account->getSiteId();
		if (0 === $accountSiteId && !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->noStoreJson(['error' => 'Only global administrators can bind global ConnectedAccounts.'], Response::HTTP_FORBIDDEN);
		}
		if ($accountSiteId > 0 && $accountSiteId !== (int) $site->getId()) {
			return $this->noStoreJson(['error' => 'ConnectedAccount does not belong to this site.'], Response::HTTP_FORBIDDEN);
		}

		$bindings->upsertBinding(
			(int) $site->getId(),
			$key,
			$accountId,
			(bool) ($body['enabled'] ?? false),
			is_array($body['config'] ?? null) ? $body['config'] : [],
			is_string($body['webhookSecretRef'] ?? null) ? $body['webhookSecretRef'] : null,
		);

		return $this->noStoreJson(['saved' => true]);
	}

	#[Route('/connectors/{key}', name: 'api_admin_translation_connector_delete', methods: ['DELETE'])]
	public function deleteConnector(string $key, TranslationConnectorBindingService $bindings): JsonResponse
	{
		[$site, , $err] = $this->guardManagerAccess();
		if (null !== $err) {
			return $err;
		}

		return $this->noStoreJson(['deleted' => $bindings->deleteBinding((int) $site->getId(), $key)]);
	}

	#[Route('/connectors/{key}/test', name: 'api_admin_translation_connector_test', methods: ['POST'])]
	public function testConnector(
		string $key,
		TranslationConnectorRegistry $registry,
		TranslationConnectorBindingService $bindings,
	): JsonResponse {
		[$site, , $err] = $this->guardManagerAccess();
		if (null !== $err) {
			return $err;
		}
		$connector = $registry->get($key);
		$binding = $bindings->getBinding((int) $site->getId(), $key);
		if (null === $connector || null === $binding) {
			return $this->noStoreJson(['ok' => false, 'message' => 'Connector or binding not found.'], Response::HTTP_NOT_FOUND);
		}

		return $this->noStoreJson($connector->testConnection($site, $binding));
	}

	/**
	 * @return array{0: Site, 1: User, 2: null}|array{0: null, 1: null, 2: JsonResponse}
	 */
	private function guardEditorialAccess(): array
	{
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return [null, null, $this->noStoreJson(['error' => 'MFA verification required.'], Response::HTTP_UNAUTHORIZED)];
		}
		$user = $this->getUser();
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$user instanceof User || !$site instanceof Site) {
			return [null, null, $this->noStoreJson(['error' => 'Site context and authenticated user are required.'], Response::HTTP_BAD_REQUEST)];
		}
		if (!$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_EDITOR', 'ROLE_SITE_MANAGER', 'ROLE_ADMIN'])) {
			return [null, null, $this->noStoreJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN)];
		}

		return [$site, $user, null];
	}

	/**
	 * @return array{0: Site, 1: User, 2: null}|array{0: null, 1: null, 2: JsonResponse}
	 */
	private function guardManagerAccess(): array
	{
		[$site, $user, $err] = $this->guardEditorialAccess();
		if (null !== $err) {
			return [null, null, $err];
		}
		if (!$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN'])) {
			return [null, null, $this->noStoreJson(['error' => 'Site manager or administrator role required.'], Response::HTTP_FORBIDDEN)];
		}

		return [$site, $user, null];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function noStoreJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function nullableQuery(Request $request, string $name): ?string
	{
		$val = $request->query->get($name);

		return is_string($val) && '' !== trim($val) ? trim($val) : null;
	}
}
