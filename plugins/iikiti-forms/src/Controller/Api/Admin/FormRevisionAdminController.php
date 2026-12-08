<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormRevision;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Repository\FormRevisionRepository;
use iikiti\Extension\Forms\Service\FormConcurrencyService;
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
#[Route('/api/admin/plugins/iikiti-forms/forms/{formId}/revisions', requirements: ['formId' => '\d+'])]
#[IsGranted('ROLE_SITE_MANAGER')]
final class FormRevisionAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly EntityManagerInterface $entityManager,
		private readonly FormDefinitionRepository $forms,
		private readonly FormRevisionRepository $revisions,
		private readonly FormConcurrencyService $concurrency,
		private readonly FormRevisionService $revisionService,
		private readonly PresenceStore $presenceStore,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
		private readonly ?MfaAuthenticationGate $mfaGate = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_forms_revisions_list', methods: ['GET'])]
	public function list(int $formId, Request $request): JsonResponse
	{
		[$user, $form, $denied] = $this->loadAndAuthorize($formId);
		if (null !== $denied || !$form instanceof FormDefinition) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$beforeRaw = $request->query->getInt('before');
		$before = $beforeRaw > 0 ? $beforeRaw : null;
		$kindRaw = trim($request->query->getString('kind'));
		$kind = '' !== $kindRaw ? $kindRaw : null;
		$limit = max(1, min(100, $request->query->getInt('limit', 30)));

		$rows = $this->revisions->findForForm($form->getSiteId(), $formId, $before, $kind, $limit);

		return $this->json([
			'revisions' => array_map(static fn (FormRevision $r): array => $r->toMetadataArray(), $rows),
		]);
	}

	#[Route('/diff', name: 'api_admin_forms_revisions_diff', methods: ['GET'])]
	public function diff(int $formId, Request $request): JsonResponse
	{
		[$user, $form, $denied] = $this->loadAndAuthorize($formId);
		if (null !== $denied || !$form instanceof FormDefinition) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$fromRef = $request->query->getString('from', '');
		$toRef = $request->query->getString('to', 'current');

		$fromSnap = $this->resolveRef($form, $fromRef);
		$toSnap = $this->resolveRef($form, $toRef);
		if (null === $fromSnap || null === $toSnap) {
			return $this->json(['error' => 'Unable to resolve requested revision references.'], Response::HTTP_NOT_FOUND);
		}

		return $this->json([
			'from' => $fromRef,
			'to' => $toRef,
			'diff' => $this->revisionService->diff($fromSnap, $toSnap),
		]);
	}

	#[Route('/{number}', name: 'api_admin_forms_revisions_show', methods: ['GET'], requirements: ['number' => '\d+'])]
	public function show(int $formId, int $number): JsonResponse
	{
		[$user, $form, $denied] = $this->loadAndAuthorize($formId);
		if (null !== $denied || !$form instanceof FormDefinition) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$rev = $this->revisions->findByFormAndNumber($form->getSiteId(), $formId, $number);
		if (!$rev instanceof FormRevision) {
			return $this->json(['error' => 'Revision not found.'], Response::HTTP_NOT_FOUND);
		}

		return $this->json(['revision' => $rev->toFullArray()]);
	}

	#[Route('/checkpoints', name: 'api_admin_forms_revisions_checkpoint', methods: ['POST'])]
	public function checkpoint(int $formId, Request $request): JsonResponse
	{
		[$user, $form, $denied] = $this->loadAndAuthorize($formId);
		if (null !== $denied || !$user instanceof User || !$form instanceof FormDefinition) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = $form->getSiteId();
		$payload = json_decode($request->getContent(), true);
		$note = is_array($payload) && is_string($payload['note'] ?? null) ? $payload['note'] : null;

		$revision = $this->concurrency->runLocked($siteId, $formId, function (FormDefinition $locked, \DateTimeImmutable $now) use ($user, $note): ?FormRevision {
			$rev = $this->revisionService->record($locked, 'checkpoint', $user, $now, $note, force: true);
			$this->entityManager->flush();

			return $rev;
		});

		if (!$revision instanceof FormRevision) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}

		$this->audit->record(
			summary: sprintf('Created checkpoint revision #%d on form #%d (%s)', $revision->getRevisionNumber(), $formId, $form->getSlug()),
			action: 'form_revision_checkpoint',
			objectType: 'form_revisions',
			objectId: $formId,
			details: ['revisionNumber' => $revision->getRevisionNumber(), 'note' => $note],
			siteId: $siteId,
		);

		return $this->json(['revision' => $revision->toFullArray()], Response::HTTP_CREATED);
	}

	#[Route('/{number}/restore', name: 'api_admin_forms_revisions_restore', methods: ['POST'], requirements: ['number' => '\d+'])]
	public function restore(int $formId, int $number, Request $request): JsonResponse
	{
		[$user, $form, $denied] = $this->loadAndAuthorize($formId);
		if (null !== $denied || !$user instanceof User || !$form instanceof FormDefinition) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$site = SiteRegistry::getCurrent();
		$siteId = $form->getSiteId();
		$payload = json_decode($request->getContent(), true);
		$payload = is_array($payload) ? $payload : [];
		$note = is_string($payload['note'] ?? null) ? $payload['note'] : null;
		$ifMatch = $request->headers->get('If-Match') ?? (is_string($payload['ifMatch'] ?? null) ? $payload['ifMatch'] : null);

		try {
			$result = $this->concurrency->runLocked(
				$siteId,
				$formId,
				function (FormDefinition $locked, \DateTimeImmutable $now) use ($site, $user, $number, $note, $ifMatch, $request): JsonResponse {
					$preError = $this->concurrency->assertWritePreconditions(
						$locked,
						$site,
						$user,
						$ifMatch,
						$request->headers->get('X-Editor-Lock-Token'),
						$request->headers->get('X-Editor-Tab-Id'),
					);
					if (null !== $preError) {
						return $preError;
					}

					$targetRev = $this->revisions->findByFormAndNumber($locked->getSiteId(), (int) $locked->getId(), $number);
					if (!$targetRev instanceof FormRevision) {
						return $this->json(['error' => 'Revision not found.'], Response::HTTP_NOT_FOUND);
					}

					$this->revisionService->applySnapshot($locked, $targetRev->getSnapshot());
					$locked->incrementVersion();
					$locked->incrementContentEpoch();
					$locked->setLastSavedBy(null !== $user->getId() ? (int) $user->getId() : null);
					$locked->setLastSavedAt($now);

					$newRev = $this->revisionService->record(
						$locked,
						'restore',
						$user,
						$now,
						$note,
						['restored_from_revision' => $number],
						force: true,
					);
					$this->entityManager->flush();

					$this->presenceStore->setContentReplaced(
						'form',
						(int) $locked->getId(),
						$locked->getContentEpoch(),
						$newRev?->getRevisionNumber() ?? 0,
						$user->getUsername() ?? $user->getUserIdentifier(),
					);

					$this->audit->record(
						summary: sprintf('Restored form #%d (%s) to revision #%d', (int) $locked->getId(), $locked->getSlug(), $number),
						action: 'form_revision_restored',
						objectType: 'form_revisions',
						objectId: (int) $locked->getId(),
						details: [
							'restoredFrom' => $number,
							'newRevision' => $newRev?->getRevisionNumber(),
							'version' => $locked->getVersion(),
							'contentEpoch' => $locked->getContentEpoch(),
						],
						siteId: $locked->getSiteId(),
					);

					$response = $this->json([
						'form' => $locked->toArray(),
						'revision' => $newRev?->toMetadataArray(),
					]);
					$response->headers->set('ETag', $locked->computeEtag());

					return $response;
				},
			);
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => 'Cannot restore revision because its slug conflicts with another form on this site.'], Response::HTTP_CONFLICT);
		}

		return $result ?? $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
	}

	/**
	 * @return array{0: ?User, 1: ?FormDefinition, 2: ?JsonResponse}
	 */
	private function loadAndAuthorize(int $formId): array
	{
		if (null !== $this->mfaGate && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return [null, null, $this->json(['error' => 'MFA verification required.'], Response::HTTP_FORBIDDEN)];
		}
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return [null, null, $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST)];
		}
		$user = $this->getUser();
		$site = SiteRegistry::getCurrent();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return [null, null, $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN)];
		}
		$siteId = (int) ($site->getId() ?? 0);
		$form = $this->forms->findOneBy(['id' => $formId, 'siteId' => $siteId]);
		if (!$form instanceof FormDefinition) {
			return [null, null, $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND)];
		}

		return [$user, $form, null];
	}

	/** @return array<string,mixed>|null */
	private function resolveRef(FormDefinition $form, string $ref): ?array
	{
		if ('current' === $ref) {
			return $this->revisionService->snapshotFrom($form);
		}
		if (ctype_digit($ref)) {
			$rev = $this->revisions->findByFormAndNumber($form->getSiteId(), (int) $form->getId(), (int) $ref);

			return $rev?->getSnapshot();
		}

		return null;
	}
}
