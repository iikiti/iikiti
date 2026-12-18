<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchAccessPolicy;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Batch\BatchJob;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\TaxonomyRepository;
use iikiti\Extension\Importers\Driver\ImporterDriverRegistry;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Entity\ImportRun;
use iikiti\Extension\Importers\ImportersBundle;
use iikiti\Extension\Importers\Repository\ImportRunRepository;
use iikiti\Extension\Importers\Service\ImportCredentialVault;
use iikiti\Extension\Importers\Service\ImportExecutionService;
use iikiti\Extension\Importers\Service\ImportPreviewService;
use iikiti\Extension\Importers\Service\ImportRedirectGenerator;
use iikiti\Extension\Importers\Service\ImportStagingService;
use iikiti\Extension\Importers\Service\ImportUrlValidator;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/importers', name: 'api_admin_importers_')]
#[RequiresPlugin(ImportersBundle::PLUGIN_SLUG)]
final class ImportersAdminController extends AppController
{
	#[Route('/drivers', name: 'drivers', methods: ['GET'])]
	public function drivers(
		Request $request,
		BatchAccessPolicy $access,
		PluginActivationChecker $activationChecker,
		SiteRepository $sites,
		ImporterDriverRegistry $drivers,
		ContentTypeDefinitionRepository $contentTypes,
		TaxonomyRepository $taxonomies,
		ImportRedirectGenerator $redirectGenerator,
	): JsonResponse {
		$user = $this->adminUser();
		$siteId = $request->query->getInt('siteId', 0);
		if (null === $user || $siteId <= 0 || !$access->canManageSite($user, $siteId)) {
			return $this->forbidden();
		}

		$site = $sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site || !$activationChecker->isActiveForSite(ImportersBundle::PLUGIN_SLUG, $site)) {
			return $this->notFound();
		}

		$ctList = [];
		foreach ($contentTypes->findBy(['site' => $siteId], ['slug' => 'ASC']) as $ct) {
			$fields = [];
			foreach ($ct->getFieldSchema() as $fieldDef) {
				if (is_string($fieldDef['name'] ?? null)) {
					$fields[] = [
						'name' => $fieldDef['name'],
						'label' => is_string($fieldDef['label'] ?? null) ? $fieldDef['label'] : $fieldDef['name'],
						'type' => is_string($fieldDef['type'] ?? null) ? $fieldDef['type'] : 'text',
						'required' => (bool) ($fieldDef['required'] ?? false),
					];
				}
			}
			$ctList[] = [
				'slug' => $ct->getSlug(),
				'label' => $ct->getLabel(),
				'fields' => $fields,
			];
		}

		$taxList = [];
		foreach ($taxonomies->findBy(['site' => $siteId], ['slug' => 'ASC']) as $tax) {
			$taxList[] = [
				'id' => (int) $tax->getId(),
				'slug' => (string) $tax->getSlug(),
				'label' => $tax->getLabel(),
				'hierarchical' => $tax->isHierarchical(),
			];
		}

		return $this->json([
			'drivers' => $drivers->describe(),
			'contentTypes' => $ctList,
			'taxonomies' => $taxList,
			'redirectsPluginActive' => $redirectGenerator->isAvailableForSite($site),
		]);
	}

	#[Route('/runs', name: 'runs_list', methods: ['GET'])]
	public function listRuns(
		Request $request,
		BatchAccessPolicy $access,
		PluginActivationChecker $activationChecker,
		SiteRepository $sites,
		ImportRunRepository $runs,
	): JsonResponse {
		$user = $this->adminUser();
		$siteId = $request->query->getInt('siteId', 0);
		if (null === $user || $siteId <= 0 || !$access->canManageSite($user, $siteId)) {
			return $this->forbidden();
		}
		$site = $sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site || !$activationChecker->isActiveForSite(ImportersBundle::PLUGIN_SLUG, $site)) {
			return $this->notFound();
		}

		$page = max(1, $request->query->getInt('page', 1));
		$limit = min(100, max(1, $request->query->getInt('limit', 20)));
		$result = $runs->paginateForSite($siteId, $page, $limit);

		return $this->json([
			'items' => array_map($this->serializeRun(...), $result['items']),
			'total' => $result['total'],
			'page' => $result['page'],
			'limit' => $result['limit'],
		]);
	}

	#[Route('/runs', name: 'runs_create', methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function createRun(
		Request $request,
		BatchAccessPolicy $access,
		PluginActivationChecker $activationChecker,
		SiteRepository $sites,
		ImporterDriverRegistry $drivers,
		ImportStagingService $staging,
		ImportCredentialVault $credentials,
		ImportUrlValidator $urlValidator,
		EntityManagerInterface $entityManager,
		?AuditRecorder $auditRecorder = null,
		?LoggerInterface $logger = null,
	): JsonResponse {
		$user = $this->adminUser();
		if (null === $user) {
			return $this->forbidden();
		}

		$isMultipart = str_contains($request->headers->get('Content-Type', ''), 'multipart/form-data');
		if ($isMultipart) {
			$siteId = (int) $request->request->get('siteId', '0');
			$driverKey = trim($request->request->getString('driver', ''));
			$inputMode = 'upload';
			$optionsRaw = json_decode((string) $request->request->get('options', '{}'), true);
			$optionsArr = is_array($optionsRaw) ? $optionsRaw : [];
		} else {
			try {
				$body = $request->toArray();
			} catch (\Throwable) {
				return $this->json(['error' => 'Invalid JSON request body.'], Response::HTTP_BAD_REQUEST);
			}
			$siteId = (int) ($body['siteId'] ?? 0);
			$driverKey = trim((string) ($body['driver'] ?? ''));
			$inputMode = is_string($body['inputMode'] ?? null) ? trim($body['inputMode']) : 'remote_url';
			$optionsArr = is_array($body['options'] ?? null) ? $body['options'] : [];
			$remoteBaseUrl = is_string($body['remoteBaseUrl'] ?? null) ? trim($body['remoteBaseUrl']) : '';
			$remoteEndpoint = is_string($body['remoteEndpoint'] ?? null) ? trim($body['remoteEndpoint']) : '/jsonapi/node/article';
			$authBearer = is_string($body['authBearer'] ?? null) ? trim($body['authBearer']) : '';
			$authBasicUser = is_string($body['authBasicUser'] ?? null) ? trim($body['authBasicUser']) : '';
			$authBasicPassword = is_string($body['authBasicPassword'] ?? null) ? $body['authBasicPassword'] : '';
		}

		if ($siteId <= 0 || !$access->canManageSite($user, $siteId)) {
			return $this->forbidden();
		}
		$site = $sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site || !$activationChecker->isActiveForSite(ImportersBundle::PLUGIN_SLUG, $site)) {
			return $this->notFound();
		}
		if (!$drivers->has($driverKey)) {
			return $this->json(['error' => sprintf('Unknown importer driver "%s".', $driverKey)], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$driver = $drivers->get($driverKey);
		if (!in_array($inputMode, $driver->getSupportedInputModes(), true)) {
			return $this->json(['error' => sprintf('Driver "%s" does not support input mode "%s".', $driverKey, $inputMode)], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$runDir = $staging->createRunDir($siteId, bin2hex(random_bytes(8)));
		$options = ImportOptions::fromArray($optionsArr);
		$authHeader = null;

		try {
			if ('upload' === $inputMode) {
				$uploaded = $request->files->get('file');
				if (!$uploaded instanceof UploadedFile || !$uploaded->isValid()) {
					$staging->cleanupRunDir($runDir);

					return $this->json(['error' => 'A valid import source file upload is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
				}
				$staged = $staging->stageFile($runDir, $uploaded->getPathname(), $uploaded->getClientOriginalName(), $driver->getAcceptedExtensions());
				$sourceLabel = $uploaded->getClientOriginalName();
				$fingerprint = $staged['fingerprint'];
				$optionsConfig = $options->toArray();
				$source = new ImportSource(
					inputMode: 'upload',
					stagingDir: $runDir,
					primaryFilePath: $staged['primaryFilePath'],
					extractedDir: $staged['extractedDir'],
				);
			} else {
				$validatedUrl = $urlValidator->assertValid($remoteBaseUrl ?? '');
				if (isset($authBearer) && '' !== $authBearer) {
					$authHeader = 'Bearer '.$authBearer;
				} elseif (isset($authBasicUser) && '' !== $authBasicUser) {
					$authHeader = 'Basic '.base64_encode($authBasicUser.':'.($authBasicPassword ?? ''));
				}
				$sourceLabel = $validatedUrl;
				$fingerprint = hash('sha256', $driverKey."\0".$validatedUrl."\0".($remoteEndpoint ?? ''));
				$optionsConfig = array_merge($options->toArray(), [
					'remoteBaseUrl' => $validatedUrl,
					'remoteConfig' => ['endpoint' => $remoteEndpoint ?? '/jsonapi/node/article'],
				]);
				$source = new ImportSource(
					inputMode: 'remote_url',
					stagingDir: $runDir,
					remoteBaseUrl: $validatedUrl,
					remoteConfig: ['endpoint' => $remoteEndpoint ?? '/jsonapi/node/article'],
					authHeader: $authHeader,
				);
			}

			$inspection = $driver->inspect($source, $options);
		} catch (\InvalidArgumentException|\DomainException $e) {
			$staging->cleanupRunDir($runDir);

			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\Throwable $e) {
			$staging->cleanupRunDir($runDir);
			$logger?->error('Failed to stage import run.', ['driver' => $driverKey, 'siteId' => $siteId, 'exception' => $e]);

			return $this->json(['error' => 'Failed to stage or inspect the import source.'], Response::HTTP_BAD_REQUEST);
		}

		$run = new ImportRun(
			siteId: $siteId,
			driver: $driverKey,
			inputMode: $inputMode,
			sourceLabel: $sourceLabel,
			sourceFingerprint: $fingerprint,
			createdByUserId: (int) ($user->getId() ?? 0),
		);
		$run->setStagingDir($runDir);
		$run->setOptionsConfig($optionsConfig);

		$entityManager->persist($run);
		$entityManager->flush();

		$runId = $run->getId() ?? 0;
		if (null !== $authHeader && $runId > 0) {
			try {
				$credentials->store($siteId, $runId, $authHeader);
			} catch (\Throwable $e) {
				$staging->cleanupRunDir($runDir);
				$entityManager->remove($run);
				$entityManager->flush();
				$logger?->error('Failed to store encrypted importer credentials.', ['runId' => $runId, 'siteId' => $siteId, 'exception' => $e]);

				return $this->json(['error' => 'Unable to securely store remote credentials.'], Response::HTTP_INTERNAL_SERVER_ERROR);
			}
		}

		$auditRecorder?->record(
			sprintf('Staged %s import run #%d (%s)', $driverKey, $runId, $sourceLabel),
			'import_run_staged',
			'import_run',
			$runId,
			details: ['driver' => $driverKey, 'inputMode' => $inputMode],
			siteId: $siteId,
		);

		return $this->json([
			'run' => $this->serializeRun($run),
			'inspection' => $inspection->toArray(),
		], Response::HTTP_CREATED);
	}

	#[Route('/runs/{id}/preview', name: 'runs_preview', requirements: ['id' => '\d+'], methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function previewRun(
		int $id,
		Request $request,
		BatchAccessPolicy $access,
		PluginActivationChecker $activationChecker,
		SiteRepository $sites,
		ImportRunRepository $runs,
		ImportPreviewService $previewService,
		ImportExecutionService $executionService,
		ImportCredentialVault $credentials,
		EntityManagerInterface $entityManager,
		?AuditRecorder $auditRecorder = null,
		?LoggerInterface $logger = null,
	): JsonResponse {
		$user = $this->adminUser();
		$run = $runs->find($id);
		if (null === $user || !$run instanceof ImportRun || !$access->canManageSite($user, $run->getSiteId())) {
			return $this->notFound();
		}

		$site = $sites->find($run->getSiteId(), null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site || !$activationChecker->isActiveForSite(ImportersBundle::PLUGIN_SLUG, $site)) {
			return $this->notFound();
		}

		$stagingDir = $run->getStagingDir();
		if (null === $stagingDir || '' === $stagingDir) {
			return $this->json(['error' => 'Staging files for this import run have expired or been cleaned up.'], Response::HTTP_GONE);
		}

		try {
			$body = $request->toArray();
		} catch (\Throwable) {
			$body = [];
		}

		$existingOpts = $run->getOptionsConfig();
		$mapping = ImportMapping::fromArray(is_array($body['mapping'] ?? null) ? $body['mapping'] : $run->getMappingConfig());
		$mergedOpts = array_merge($existingOpts, is_array($body['options'] ?? null) ? $body['options'] : []);
		$options = ImportOptions::fromArray($mergedOpts);

		// Preserve immutable validated remoteBaseUrl/remoteConfig from createRun() so callers cannot redirect vaulted credentials.
		$persistedOpts = $options->toArray();
		if (isset($existingOpts['remoteBaseUrl'])) {
			$persistedOpts['remoteBaseUrl'] = $existingOpts['remoteBaseUrl'];
		}
		if (isset($existingOpts['remoteConfig'])) {
			$persistedOpts['remoteConfig'] = $existingOpts['remoteConfig'];
		}

		$authHeader = $credentials->get($run->getSiteId(), $run->getId() ?? 0);
		$source = $executionService->buildSource($run, $stagingDir, $authHeader);

		try {
			$preview = $previewService->preview($run->getDriver(), $source, $mapping, $options, $site);
		} catch (\InvalidArgumentException|\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\Throwable $e) {
			$logger?->error('Dry-run preview failed.', ['runId' => $id, 'siteId' => $run->getSiteId(), 'exception' => $e]);

			return $this->json(['error' => 'Dry-run preview failed.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$run->setMappingConfig($mapping->toArray());
		$run->setOptionsConfig($persistedOpts);
		$run->setPreviewSummary($preview);
		if (in_array($run->getStatus(), [ImportRun::STATUS_STAGED, ImportRun::STATUS_PREVIEWED], true)) {
			$run->setStatus(ImportRun::STATUS_PREVIEWED);
		}
		$entityManager->flush();

		$auditRecorder?->record(
			sprintf('Previewed import run #%d (%s)', $id, $run->getDriver()),
			'import_run_previewed',
			'import_run',
			$id,
			details: ['counts' => $preview['counts'] ?? []],
			siteId: $run->getSiteId(),
		);

		return $this->json([
			'run' => $this->serializeRun($run),
			'preview' => $preview,
		]);
	}

	#[Route('/runs/{id}/execute', name: 'runs_execute', requirements: ['id' => '\d+'], methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function executeRun(
		int $id,
		BatchAccessPolicy $access,
		PluginActivationChecker $activationChecker,
		SiteRepository $sites,
		ImportRunRepository $runs,
		ImportExecutionService $executionService,
	): JsonResponse {
		$user = $this->adminUser();
		$run = $runs->find($id);
		if (null === $user || !$run instanceof ImportRun || !$access->canManageSite($user, $run->getSiteId())) {
			return $this->notFound();
		}
		$site = $sites->find($run->getSiteId(), null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site || !$activationChecker->isActiveForSite(ImportersBundle::PLUGIN_SLUG, $site)) {
			return $this->notFound();
		}

		try {
			$result = $executionService->execute($run, $user, 'user');
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return $this->json($result, Response::HTTP_ACCEPTED);
	}

	#[Route('/runs/{id}', name: 'runs_show', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function showRun(
		int $id,
		BatchAccessPolicy $access,
		PluginActivationChecker $activationChecker,
		SiteRepository $sites,
		ImportRunRepository $runs,
		Connection $connection,
		DatabaseTableNameResolver $tableNames,
	): JsonResponse {
		$user = $this->adminUser();
		$run = $runs->find($id);
		if (null === $user || !$run instanceof ImportRun || !$access->canManageSite($user, $run->getSiteId())) {
			return $this->notFound();
		}
		$site = $sites->find($run->getSiteId(), null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site || !$activationChecker->isActiveForSite(ImportersBundle::PLUGIN_SLUG, $site)) {
			return $this->notFound();
		}

		$batch = null;
		$batchJobId = $run->getBatchJobId();
		if (null !== $batchJobId && $batchJobId > 0) {
			$row = $connection->fetchAssociative(
				$tableNames->qualifySql(
					'SELECT id, status, total_items, terminal_items FROM batch_jobs WHERE id = :id LIMIT 1',
				),
				['id' => $batchJobId],
			);
			if (false !== $row) {
				$stateCounts = $connection->fetchAllKeyValue(
					$tableNames->qualifySql('SELECT state, COUNT(*) FROM batch_items WHERE batch_job_id = :id GROUP BY state'),
					['id' => $batchJobId],
				);
				$batch = [
					'id' => (int) $row['id'],
					'status' => (string) $row['status'],
					'totalItems' => (int) ($row['total_items'] ?? 0),
					'succeededItems' => (int) ($stateCounts['succeeded'] ?? 0),
					'failedItems' => (int) ($stateCounts['failed'] ?? 0),
					'skippedItems' => (int) ($stateCounts['skipped'] ?? 0),
				];
			}
		}

		return $this->json([
			'run' => $this->serializeRun($run),
			'batch' => $batch,
		]);
	}

	#[Route('/runs/{id}/cancel', name: 'runs_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function cancelRun(
		int $id,
		BatchAccessPolicy $access,
		PluginActivationChecker $activationChecker,
		SiteRepository $sites,
		ImportRunRepository $runs,
		ImportExecutionService $executionService,
	): JsonResponse {
		$user = $this->adminUser();
		$run = $runs->find($id);
		if (null === $user || !$run instanceof ImportRun || !$access->canManageSite($user, $run->getSiteId())) {
			return $this->notFound();
		}
		$site = $sites->find($run->getSiteId(), null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site || !$activationChecker->isActiveForSite(ImportersBundle::PLUGIN_SLUG, $site)) {
			return $this->notFound();
		}

		$executionService->cancel($run, 'user');

		return $this->json(['runId' => $id, 'status' => ImportRun::STATUS_CANCELLED]);
	}

	/** @return array<string, mixed> */
	private function serializeRun(ImportRun $run): array
	{
		return [
			'id' => $run->getId() ?? 0,
			'siteId' => $run->getSiteId(),
			'driver' => $run->getDriver(),
			'inputMode' => $run->getInputMode(),
			'status' => $run->getStatus(),
			'sourceLabel' => $run->getSourceLabel(),
			'hasStaging' => null !== $run->getStagingDir(),
			'mappingConfig' => $run->getMappingConfig(),
			'optionsConfig' => $run->getOptionsConfig(),
			'previewSummary' => $run->getPreviewSummary(),
			'resultReport' => $run->getResultReport(),
			'batchJobId' => $run->getBatchJobId(),
			'createdByUserId' => $run->getCreatedByUserId(),
			'createdAt' => $run->getCreatedAt()->format(\DateTimeInterface::ATOM),
			'updatedAt' => $run->getUpdatedAt()->format(\DateTimeInterface::ATOM),
			'expiresAt' => $run->getExpiresAt()->format(\DateTimeInterface::ATOM),
		];
	}

	private function adminUser(): ?\iikiti\CMS\Entity\Object\User
	{
		$user = $this->getUser();

		return $user instanceof \iikiti\CMS\Entity\Object\User && $this->isGranted('ROLE_ADMIN') ? $user : null;
	}

	private function forbidden(): JsonResponse
	{
		return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
	}

	private function notFound(): JsonResponse
	{
		return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
	}
}
