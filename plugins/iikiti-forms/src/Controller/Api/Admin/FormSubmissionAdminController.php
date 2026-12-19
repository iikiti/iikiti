<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Forms\Document\FormDocumentService;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Entity\FormSubmissionDocument;
use iikiti\Extension\Forms\Message\DispatchSpamFeedback;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Repository\FormSubmissionDocumentRepository;
use iikiti\Extension\Forms\Repository\FormSubmissionRepository;
use iikiti\Extension\Forms\Service\FormWebhookDispatcher;
use iikiti\Extension\Forms\Spam\FormSpamIdentifierService;
use iikiti\Extension\Forms\Webhook\FormWebhookEventProvider;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-forms')]
#[Route('/api/admin/plugins/iikiti-forms/submissions')]
#[IsGranted('ROLE_EDITOR')]
final class FormSubmissionAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly EntityManagerInterface $entityManager,
		private readonly FormSubmissionRepository $submissions,
		private readonly FormDefinitionRepository $forms,
		private readonly FormWebhookDispatcher $webhookDispatcher,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
		private readonly ?FormSpamIdentifierService $spamIdentifierService = null,
		private readonly ?MessageBusInterface $messageBus = null,
		private readonly ?FormDocumentService $documentService = null,
		private readonly ?FormSubmissionDocumentRepository $documentRepository = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_forms_submissions_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$status = $request->query->getString('status');
		$excludeStatus = $request->query->getString('excludeStatus');
		$formId = $request->query->getInt('formId');

		$limit = max(1, min(100, $request->query->getInt('limit', 25)));
		$offset = max(0, $request->query->getInt('offset', 0));

		$qb = $this->submissions->createQueryBuilder('s')->
			andWhere('s.siteId = :siteId')->
			setParameter('siteId', $siteId);

		if ('' !== $status) {
			$qb->andWhere('s.status = :status')->setParameter('status', $status);
		} elseif ('' !== $excludeStatus) {
			$qb->andWhere('s.status != :excludeStatus')->setParameter('excludeStatus', $excludeStatus);
		}
		if ($formId > 0) {
			$qb->andWhere('s.formId = :formId')->setParameter('formId', $formId);
		}

		$countQb = clone $qb;
		$total = (int) $countQb->select('COUNT(s.id)')->getQuery()->getSingleScalarResult();
		/** @var list<FormSubmission> $rows */
		$rows = $qb->orderBy('s.createdAt', \SortDirection::Descending)->
			setMaxResults($limit)->
			setFirstResult($offset)->
			getQuery()->
			getResult();

		return $this->json([
			'submissions' => array_map(static fn (FormSubmission $s): array => $s->toArray(), $rows),
			'total' => $total,
		]);
	}

	#[Route('/{id}', name: 'api_admin_forms_submissions_detail', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function detail(int $id): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$submission = $this->submissions->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$submission instanceof FormSubmission) {
			return $this->json(['error' => 'Submission not found.'], Response::HTTP_NOT_FOUND);
		}
		$user = $this->getUser();
		$submission->markRead(($user instanceof User && null !== $user->getId()) ? (int) $user->getId() : null);
		$this->entityManager->flush();

		return $this->json(['submission' => $submission->toArray()]);
	}

	#[Route('/{id}/status', name: 'api_admin_forms_submissions_status', methods: ['PATCH'], requirements: ['id' => '\d+'])]
	public function updateStatus(int $id, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$submission = $this->submissions->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$submission instanceof FormSubmission) {
			return $this->json(['error' => 'Submission not found.'], Response::HTTP_NOT_FOUND);
		}
		$decoded = json_decode($request->getContent(), true);
		$newStatus = is_array($decoded) && is_string($decoded['status'] ?? null) ? trim($decoded['status']) : '';
		if (!in_array($newStatus, [FormSubmission::STATUS_NEW, FormSubmission::STATUS_READ, FormSubmission::STATUS_SPAM, FormSubmission::STATUS_ARCHIVED], true)) {
			return $this->json(['error' => 'Invalid status.'], Response::HTTP_BAD_REQUEST);
		}

		$oldStatus = $submission->getStatus();
		if ($oldStatus === $newStatus) {
			return $this->json(['submission' => $submission->toArray()]);
		}

		$submission->setStatus($newStatus);
		$this->entityManager->flush();

		$form = $this->forms->find($submission->getFormId());
		$fieldsSchema = $form instanceof FormDefinition ? $form->getFieldsSchema() : [];
		if (FormSubmission::STATUS_SPAM === $newStatus) {
			$this->spamIdentifierService?->recordFromSubmission($siteId, (int) $submission->getId(), $submission->getPayload(), $fieldsSchema);
			$this->messageBus?->dispatch(new DispatchSpamFeedback($siteId, (int) $submission->getId(), DispatchSpamFeedback::TYPE_SPAM));
		} elseif (FormSubmission::STATUS_SPAM === $oldStatus) {
			$this->spamIdentifierService?->removeForSubmission($siteId, (int) $submission->getId());
			$this->messageBus?->dispatch(new DispatchSpamFeedback($siteId, (int) $submission->getId(), DispatchSpamFeedback::TYPE_HAM));
		}

		if ($form instanceof FormDefinition) {
			$user = $this->getUser();
			$this->webhookDispatcher->dispatch($form, FormWebhookEventProvider::SUBMISSION_STATUS_CHANGED, [
				'submission_id' => $submission->getId(),
				'submission_uuid' => $submission->getSubmissionUuid(),
				'form_id' => $form->getId(),
				'form_slug' => $form->getSlug(),
				'old_status' => $oldStatus,
				'new_status' => $newStatus,
				'actor_id' => $user instanceof User ? $user->getId() : null,
			], (int) $submission->getId());
		}

		$this->audit->record(sprintf('Changed form submission #%d status from %s to %s', $id, $oldStatus, $newStatus), 'form_submission_status_changed', 'form_submissions', $id, siteId: $siteId);

		return $this->json(['submission' => $submission->toArray()]);
	}

	#[Route('/export', name: 'api_admin_forms_submissions_export', methods: ['GET'])]
	public function export(Request $request): Response
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$this->audit->record(sprintf('Exported form submissions CSV for site #%d', $siteId), 'form_submission_exported', 'form_submissions', null, siteId: $siteId);
		$criteria = ['siteId' => $siteId];
		if (($formId = $request->query->getInt('formId')) > 0) {
			$criteria['formId'] = $formId;
		}
		$rows = $this->submissions->findBy($criteria, ['createdAt' => 'DESC'], 5000);
		$format = strtolower($request->query->getString('format', 'csv'));

		if ('json' === $format) {
			return $this->json(['submissions' => array_map(static fn (FormSubmission $s): array => $s->toArray(), $rows)]);
		}

		$response = new StreamedResponse(function () use ($rows): void {
			$out = fopen('php://output', 'w');
			if (false === $out) {
				return;
			}
			fputcsv($out, ['ID', 'UUID', 'Form', 'Status', 'Created At', 'Payload'], ',', '"', '\\');
			foreach ($rows as $row) {
				fputcsv($out, [
					(string) $row->getId(),
					$this->neutralizeCsvCell($row->getSubmissionUuid()),
					$this->neutralizeCsvCell($row->getFormSlug()),
					$this->neutralizeCsvCell($row->getStatus()),
					$row->getCreatedAt()->format(\DateTimeInterface::ATOM),
					$this->neutralizeCsvCell((string) json_encode($row->getPayload(), JSON_UNESCAPED_SLASHES)),
				], ',', '"', '\\');
			}
			fclose($out);
		});
		$response->headers->set('Content-Type', 'text/csv; charset=utf-8');
		$response->headers->set('Content-Disposition', 'attachment; filename="form-submissions.csv"');
		$response->headers->set('X-Content-Type-Options', 'nosniff');

		return $response;
	}

	#[Route('/{id}', name: 'api_admin_forms_submissions_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function delete(int $id): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess(['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$submission = $this->submissions->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$submission instanceof FormSubmission) {
			return $this->json(['error' => 'Submission not found.'], Response::HTTP_NOT_FOUND);
		}
		if (null !== $this->documentRepository && null !== $this->documentService) {
			foreach ($this->documentRepository->findBySubmissionId($id) as $doc) {
				$this->documentService->deleteDocument($doc);
			}
		}
		$this->entityManager->remove($submission);
		$this->entityManager->flush();
		$this->audit->record(sprintf('Deleted form submission #%d', $id), 'form_submission_deleted', 'form_submissions', $id, siteId: $siteId);

		return $this->json(['deleted' => true]);
	}

	#[Route('/{id}/documents/generate', name: 'api_admin_forms_submissions_doc_generate', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function generateDocument(int $id, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		if (null === $this->documentService) {
			return $this->json(['error' => 'Document service unavailable.'], Response::HTTP_SERVICE_UNAVAILABLE);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$submission = $this->submissions->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$submission instanceof FormSubmission) {
			return $this->json(['error' => 'Submission not found.'], Response::HTTP_NOT_FOUND);
		}
		$form = $this->forms->findOneBy(['id' => $submission->getFormId(), 'siteId' => $siteId]);
		if (!$form instanceof FormDefinition) {
			return $this->json(['error' => 'Form definition not found.'], Response::HTTP_NOT_FOUND);
		}

		$decoded = json_decode($request->getContent(), true);
		$templateKey = is_array($decoded) && is_string($decoded['templateKey'] ?? null) ? $decoded['templateKey'] : 'receipt';
		$force = is_array($decoded) && filter_var($decoded['force'] ?? false, FILTER_VALIDATE_BOOLEAN);
		$issueToken = is_array($decoded) && filter_var($decoded['issueDownloadToken'] ?? false, FILTER_VALIDATE_BOOLEAN);
		$paperSize = is_array($decoded) && is_string($decoded['paperSize'] ?? null) ? $decoded['paperSize'] : 'A4';
		$orientation = is_array($decoded) && is_string($decoded['orientation'] ?? null) ? $decoded['orientation'] : 'portrait';

		try {
			$result = $this->documentService->generateForSubmission($form, $submission, $templateKey, $force, $issueToken, $paperSize, $orientation);
		} catch (\DomainException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$response = $this->json([
			'documentUuid' => $result->document->getDocumentUuid(),
			'templateKey' => $result->document->getTemplateKey(),
			'filename' => $result->document->getFilename(),
			'sizeBytes' => $result->document->getSizeBytes(),
			'sha256' => $result->document->getSha256(),
			'downloadToken' => $result->rawDownloadToken,
		], Response::HTTP_CREATED);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('Referrer-Policy', 'no-referrer');

		return $response;
	}

	#[Route('/{id}/documents/{documentUuid}', name: 'api_admin_forms_submissions_doc_download', methods: ['GET'], requirements: ['id' => '\d+', 'documentUuid' => 'doc_[a-z0-9-]+'])]
	public function downloadDocument(int $id, string $documentUuid): Response
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		if (null === $this->documentService || null === $this->documentRepository) {
			return $this->json(['error' => 'Document service unavailable.'], Response::HTTP_SERVICE_UNAVAILABLE);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$doc = $this->documentRepository->findBySiteAndUuid($siteId, $documentUuid);
		if (!$doc instanceof FormSubmissionDocument || $doc->getSubmissionId() !== $id) {
			return $this->json(['error' => 'Document not found.'], Response::HTTP_NOT_FOUND);
		}

		$bytes = $this->documentService->readDocumentBytes($doc);
		$this->audit->record(
			sprintf('Admin downloaded PDF document %s', $doc->getDocumentUuid()),
			'form_pdf_downloaded',
			'form_submission_documents',
			$doc->getDocumentUuid(),
			details: ['submissionId' => $id],
			siteId: $siteId,
		);

		$cleanedName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $doc->getFilename());
		$safeFilename = null !== $cleanedName && '' !== $cleanedName ? $cleanedName : 'document.pdf';

		return new Response($bytes, Response::HTTP_OK, [
			'Content-Type' => $doc->getMimeType(),
			'Content-Disposition' => sprintf('attachment; filename="%s"', $safeFilename),
			'Content-Security-Policy' => 'sandbox',
			'Cache-Control' => 'private, no-store',
			'X-Content-Type-Options' => 'nosniff',
			'Referrer-Policy' => 'no-referrer',
			'X-Robots-Tag' => 'noindex, nofollow',
		]);
	}

	/**
	 * @param list<string> $allowedRoles
	 */
	private function requireCurrentSiteAccess(array $allowedRoles = ['ROLE_EDITOR', 'ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']): ?JsonResponse
	{
		$user = $this->getUser();
		$site = SiteRegistry::getCurrent();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, $allowedRoles)) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}

	/** Neutralizes CSV formula injection (OWASP) for leading =, +, -, @, tab, or CR. */
	public function neutralizeCsvCell(string $value): string
	{
		if ('' !== $value && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
			return "'".$value;
		}

		return $value;
	}
}
