<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormConcurrencyService;
use iikiti\Extension\Forms\Service\FormConfirmationResolver;
use iikiti\Extension\Forms\Service\FormRevisionService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-forms')]
#[Route('/api/admin/plugins/iikiti-forms/forms')]
#[IsGranted('ROLE_SITE_MANAGER')]
final class FormDefinitionAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly FormDefinitionRepository $forms,
		private readonly FormConfirmationResolver $confirmationResolver,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
		private readonly FormConcurrencyService $concurrency,
		private readonly FormRevisionService $revisionService,
		private readonly ?EditorLockManager $lockManager = null,
		private readonly ?MfaAuthenticationGate $mfaGate = null,
		private readonly ?SudoModeGuard $sudoModeGuard = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_forms_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$rows = $this->forms->findBy(['siteId' => $siteId], ['updatedAt' => 'DESC']);

		return $this->json(['forms' => array_map(static fn (FormDefinition $f): array => $f->toArray(), $rows)]);
	}

	#[Route('', name: 'api_admin_forms_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$payload = $this->decodeJson($request);
		$title = is_string($payload['title'] ?? null) ? trim($payload['title']) : '';
		$slug = is_string($payload['slug'] ?? null) ? strtolower(trim($payload['slug'])) : '';
		if ('' === $title || 1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,119}$/', $slug)) {
			return $this->json(['error' => 'Valid title and slug are required.'], Response::HTTP_BAD_REQUEST);
		}

		$user = $this->getUser();
		$form = new FormDefinition($siteId, $slug, $title, ($user instanceof User && null !== $user->getId()) ? (int) $user->getId() : null);
		$this->applyPayload($form, $payload);

		try {
			$this->entityManager->persist($form);
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => 'A form with this slug already exists on this site.'], Response::HTTP_CONFLICT);
		}

		// Auto-assign global notification and integration rules marked auto_assign_new_forms.
		$this->autoAssignGlobalRules($siteId, (int) $form->getId());
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$form->setLastSavedBy(($user instanceof User && null !== $user->getId()) ? (int) $user->getId() : null);
		$form->setLastSavedAt($now);
		$this->revisionService->record($form, 'create', $user instanceof User ? $user : null, $now, force: true);
		$this->entityManager->flush();
		$this->audit->record(sprintf('Created form "%s" (%s)', $title, $slug), 'form_created', 'form_definitions', (int) $form->getId(), siteId: $siteId);

		$response = $this->json(['form' => $form->toArray()], Response::HTTP_CREATED);
		$response->headers->set('ETag', $form->computeEtag());

		return $response;
	}

	#[Route('/{id}', name: 'api_admin_forms_show', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function show(int $id): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		$form = $this->forms->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$form instanceof FormDefinition) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}
		$editingMode = $this->concurrency->resolveEditingMode($form, $site)->toArray();
		$response = $this->json(['form' => $form->toArray(), 'editingMode' => $editingMode]);
		$response->headers->set('ETag', $form->computeEtag());

		return $response;
	}

	#[Route('/{id}/editing-mode', name: 'api_admin_forms_editing_mode', methods: ['PUT'], requirements: ['id' => '\d+'])]
	public function updateEditingMode(int $id, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}
		$payload = $this->decodeJson($request);
		$mode = is_string($payload['editingMode'] ?? null) ? $payload['editingMode'] : '';
		if (!in_array($mode, ['inherit', 'collaborative', 'exclusive'], true)) {
			return $this->json(['error' => 'Invalid editing mode.'], Response::HTTP_BAD_REQUEST);
		}

		$result = $this->concurrency->runLocked($siteId, $id, function (FormDefinition $form) use ($site, $user, $mode, $request): JsonResponse {
			$preError = $this->concurrency->assertWritePreconditions(
				$form,
				$site,
				$user,
				$request->headers->get('If-Match'),
				$request->headers->get('X-Editor-Lock-Token'),
				$request->headers->get('X-Editor-Tab-Id'),
				requirePrecondition: false,
			);
			if (null !== $preError) {
				return $preError;
			}
			$form->setEditingMode($mode);
			$form->incrementVersion();
			$this->entityManager->flush();

			$this->audit->record(
				sprintf('Updated editing mode for form #%d (%s) to %s', (int) $form->getId(), $form->getSlug(), $mode),
				'form_editing_mode_updated',
				'form_definitions',
				(int) $form->getId(),
				details: ['editingMode' => $mode],
				siteId: $form->getSiteId(),
			);

			$response = $this->json([
				'editingMode' => $this->concurrency->resolveEditingMode($form, $site)->toArray(),
				'version' => $form->getVersion(),
				'etag' => $form->computeEtag(),
			]);
			$response->headers->set('ETag', $form->computeEtag());

			return $response;
		});

		return $result ?? $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
	}

	#[Route('/{id}', name: 'api_admin_forms_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
	public function update(int $id, Request $request, ?ImpactGuardService $impactGuard = null): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		$user = $this->getUser();
		$payload = $this->decodeJson($request);
		$saveMode = 'autosave' === ($payload['saveMode'] ?? null) ? 'autosave' : 'manual';
		$note = is_string($payload['note'] ?? null) ? $payload['note'] : null;
		$ifMatch = $request->headers->get('If-Match') ?? (isset($payload['version']) && is_numeric($payload['version']) ? (string) $payload['version'] : null);
		$expectedEpoch = isset($payload['epoch']) && is_numeric($payload['epoch']) ? (int) $payload['epoch'] : null;

		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}
		$result = $this->concurrency->runLocked($siteId, $id, function (FormDefinition $form, \DateTimeImmutable $now) use ($site, $user, $payload, $saveMode, $note, $ifMatch, $expectedEpoch, $request, $impactGuard): JsonResponse {
			$preError = $this->concurrency->assertWritePreconditions(
				$form,
				$site,
				$user,
				$ifMatch,
				$request->headers->get('X-Editor-Lock-Token'),
				$request->headers->get('X-Editor-Tab-Id'),
				$expectedEpoch,
				requirePrecondition: true,
			);
			if (null !== $preError) {
				return $preError;
			}

			if ('autosave' === $saveMode) {
				// Prevent autosave from bypassing the ImpactGuardService status check.
				unset($payload['status']);
				$this->revisionService->maybeCapturePreSaveAutosave($form, $user, $now);
			}

			$nextStatus = is_string($payload['status'] ?? null) ? strtolower(trim($payload['status'])) : null;
			if (
				'autosave' !== $saveMode &&
				null !== $impactGuard &&
				FormDefinition::STATUS_ACTIVE === $form->getStatus() &&
				null !== $nextStatus &&
				in_array($nextStatus, [FormDefinition::STATUS_PAUSED, FormDefinition::STATUS_ARCHIVED], true)
			) {
				$force = $request->query->getBoolean('force') || true === ($payload['force'] ?? false);
				try {
					$impactGuard->assertCanProceed(
						'form',
						(string) $form->getId(),
						'unpublish',
						$form->getSiteId(),
						$force,
						$user,
					);
				} catch (EntityImpactConflictException $e) {
					return $this->json($e->toResponsePayload(), Response::HTTP_CONFLICT);
				}
			}

			$this->applyPayload($form, $payload);
			$form->incrementVersion();
			$form->setLastSavedBy(null !== $user->getId() ? (int) $user->getId() : null);
			$form->setLastSavedAt($now);

			$revision = null;
			if ('autosave' !== $saveMode) {
				$revision = $this->revisionService->record($form, 'save', $user, $now, $note);
			}
			$this->entityManager->flush();

			$this->audit->record(
				sprintf('Updated form #%d (%s)', (int) $form->getId(), $form->getSlug()),
				'form_updated',
				'form_definitions',
				(int) $form->getId(),
				details: [
					'version' => $form->getVersion(),
					'revisionNumber' => $revision?->getRevisionNumber(),
					'saveMode' => $saveMode,
				],
				siteId: $form->getSiteId(),
			);

			$response = $this->json([
				'form' => $form->toArray(),
				'revision' => $revision?->toMetadataArray(),
			]);
			$response->headers->set('ETag', $form->computeEtag());

			return $response;
		});

		return $result ?? $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
	}

	#[Route('/{id}', name: 'api_admin_forms_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function delete(int $id, Request $request, ?ImpactGuardService $impactGuard = null): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$this->sudoModeGuard?->requireRecentAuthentication();
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$result = $this->concurrency->runLocked($siteId, $id, function (FormDefinition $form) use ($site, $user, $request, $siteId, $id, $impactGuard): JsonResponse {
			$resolvedMode = $this->concurrency->resolveEditingMode($form, $site);
			if (EditingMode::Exclusive === $resolvedMode->effectiveMode && null !== $this->lockManager) {
				$lockKey = EditorLockKey::for($siteId, 'form', $id);
				$holder = $this->lockManager->currentHolder($lockKey);
				if (null !== $holder) {
					$token = $request->headers->get('X-Editor-Lock-Token');
					$tabId = $request->headers->get('X-Editor-Tab-Id');
					$valid = null !== $token && null !== $tabId &&
						$this->lockManager->validateWriteAccess($lockKey, (int) ($user->getId() ?? 0), $tabId, $token)->allowed;
					if (!$valid) {
						return $this->json(['error' => 'Form is currently locked by an active editor.', 'lockHolder' => $holder], Response::HTTP_LOCKED);
					}
				}
			}
			if (null !== $impactGuard) {
				$force = $request->query->getBoolean('force');
				try {
					$impactGuard->assertCanProceed('form', (string) $id, 'delete', $siteId, $force, $user);
				} catch (EntityImpactConflictException $e) {
					return $this->json($e->toResponsePayload(), Response::HTTP_CONFLICT);
				}
			}
			$slug = $form->getSlug();
			$this->entityManager->remove($form);
			$this->entityManager->flush();
			$this->audit->record(sprintf('Deleted form #%d (%s)', $id, $slug), 'form_deleted', 'form_definitions', $id, siteId: $siteId);

			return $this->json(['deleted' => true]);
		});

		return $result ?? $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
	}

	/** @param array<string,mixed> $payload */
	private function applyPayload(FormDefinition $form, array $payload): void
	{
		if (is_string($payload['title'] ?? null) && '' !== trim($payload['title'])) {
			$form->setTitle($payload['title']);
		}
		if (array_key_exists('description', $payload)) {
			$form->setDescription(is_string($payload['description']) ? $payload['description'] : null);
		}
		if (is_string($payload['formType'] ?? null)) {
			$form->setFormType($payload['formType']);
		}
		if (is_string($payload['status'] ?? null)) {
			$form->setStatus($payload['status']);
		}
		if (is_array($payload['fieldsSchema'] ?? null)) {
			/** @var list<array<string,mixed>> $schema */
			$schema = array_values(array_filter($payload['fieldsSchema'], 'is_array'));
			$form->setFieldsSchema($schema);
		}
		if (is_array($payload['typeConfig'] ?? null)) {
			$form->setTypeConfig($payload['typeConfig']);
		}
		if (is_array($payload['a11yConfig'] ?? null)) {
			$form->setA11yConfig($payload['a11yConfig']);
		}
		if (is_array($payload['confirmationConfig'] ?? null)) {
			$conf = $payload['confirmationConfig'];
			if (isset($conf['redirectUrl']) && is_string($conf['redirectUrl'])) {
				$conf['redirectUrl'] = $this->confirmationResolver->sanitizeRedirectUrl($conf['redirectUrl']);
			}
			$form->setConfirmationConfig($conf);
		}
		if (is_bool($payload['ajaxEnabled'] ?? null)) {
			$form->setAjaxEnabled($payload['ajaxEnabled']);
		}
		if (is_string($payload['submissionMode'] ?? null)) {
			$mode = strtolower(trim($payload['submissionMode']));
			if (in_array($mode, [FormDefinition::SUBMISSION_MODE_STANDARD, FormDefinition::SUBMISSION_MODE_CONTENT_INTAKE], true)) {
				$form->setSubmissionMode($mode);
			}
		}
		if (is_array($payload['spamConfig'] ?? null)) {
			$form->setSpamConfig($payload['spamConfig']);
		}
		if (is_array($payload['uploadConfig'] ?? null)) {
			$form->setUploadConfig($payload['uploadConfig']);
		}
		if (is_array($payload['retentionConfig'] ?? null)) {
			$form->setRetentionConfig($payload['retentionConfig']);
		}
		if (is_array($payload['saveResumeConfig'] ?? null)) {
			$sr = $payload['saveResumeConfig'];
			$ttlDays = is_numeric($sr['ttlDays'] ?? null) ? max(1, min(90, (int) $sr['ttlDays'])) : 14;
			$cleanSr = [
				'enabled' => filter_var($sr['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
				'ttlDays' => $ttlDays,
				'returnLinkInResponse' => filter_var($sr['returnLinkInResponse'] ?? false, FILTER_VALIDATE_BOOLEAN),
			];
			if (is_string($sr['pipelineSlug'] ?? null) && '' !== trim($sr['pipelineSlug'])) {
				$cleanSr['pipelineSlug'] = mb_substr(trim($sr['pipelineSlug']), 0, 120);
			}
			$form->setSaveResumeConfig($cleanSr);
		}
		if (is_array($payload['pdfConfig'] ?? null)) {
			$pdf = $payload['pdfConfig'];
			$tpl = is_string($pdf['defaultTemplate'] ?? null) && in_array($pdf['defaultTemplate'], ['receipt', 'contract'], true) ?
				$pdf['defaultTemplate'] :
				'receipt';
			$paper = is_string($pdf['paperSize'] ?? null) && in_array($pdf['paperSize'], ['A4', 'letter', 'legal'], true) ?
				$pdf['paperSize'] :
				'A4';
			$orientation = is_string($pdf['orientation'] ?? null) && in_array($pdf['orientation'], ['portrait', 'landscape'], true) ?
				$pdf['orientation'] :
				'portrait';
			$cleanPdf = [
				'enabled' => filter_var($pdf['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
				'defaultTemplate' => $tpl,
				'paperSize' => $paper,
				'orientation' => $orientation,
				'attachToNotifications' => filter_var($pdf['attachToNotifications'] ?? false, FILTER_VALIDATE_BOOLEAN),
			];
			if (is_string($pdf['customTemplate'] ?? null) && '' !== trim($pdf['customTemplate'])) {
				$cleanPdf['customTemplate'] = mb_substr($pdf['customTemplate'], 0, 65_536);
			}
			$form->setPdfConfig($cleanPdf);
		}
		if (is_array($payload['objectMappings'] ?? null)) {
			/** @var list<array<string,mixed>> $mappings */
			$mappings = array_values(array_filter($payload['objectMappings'], 'is_array'));
			$form->setObjectMappings($mappings);
		}
		if (array_key_exists('captureWorkflowKey', $payload)) {
			$form->setCaptureWorkflowKey(is_string($payload['captureWorkflowKey']) ? $payload['captureWorkflowKey'] : null);
		}
	}

	private function autoAssignGlobalRules(int $siteId, int $formId): void
	{
		$this->connection->executeStatement(
			sprintf(
				"INSERT INTO %s (site_id, form_id, rule_id, enabled, overrides, created_at, updated_at)
				 SELECT :siteId, :formId, id, TRUE, '{}'::jsonb, NOW(), NOW()
				 FROM %s WHERE site_id = :siteId AND scope = 'global' AND auto_assign_new_forms = TRUE
				 ON CONFLICT (form_id, rule_id) DO NOTHING",
				$this->tableNames->resolve('form_notification_assignments'),
				$this->tableNames->resolve('form_notification_rules'),
			),
			['siteId' => $siteId, 'formId' => $formId],
		);
		$this->connection->executeStatement(
			sprintf(
				"INSERT INTO %s (site_id, form_id, rule_id, enabled, overrides, created_at, updated_at)
				 SELECT :siteId, :formId, id, TRUE, '{}'::jsonb, NOW(), NOW()
				 FROM %s WHERE site_id = :siteId AND scope = 'global' AND auto_assign_new_forms = TRUE
				 ON CONFLICT (form_id, rule_id) DO NOTHING",
				$this->tableNames->resolve('form_integration_assignments'),
				$this->tableNames->resolve('form_integration_rules'),
			),
			['siteId' => $siteId, 'formId' => $formId],
		);
	}

	private function requireCurrentSiteAccess(): ?JsonResponse
	{
		if (null !== $this->mfaGate && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->json(['error' => 'MFA verification required.'], Response::HTTP_FORBIDDEN);
		}
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$user = $this->getUser();
		$site = SiteRegistry::getCurrent();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}

	/** @return array<string,mixed> */
	private function decodeJson(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
