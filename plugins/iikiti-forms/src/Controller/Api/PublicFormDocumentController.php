<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Forms\Document\FormDocumentService;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmissionDocument;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Repository\FormSubmissionDocumentRepository;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST-only public submitter PDF download endpoint authenticated by a body-only signed token.
 */
#[AsController]
#[RequiresPlugin('iikiti-forms')]
final class PublicFormDocumentController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly FormDefinitionRepository $forms,
		private readonly FormSubmissionDocumentRepository $documents,
		private readonly FormDocumentService $documentService,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.forms_document_download_ip')]
		private readonly RateLimiterFactory $downloadIpLimiter,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/api/forms/public/{slug}/documents/{documentUuid}/download', name: 'api_forms_public_document_download', methods: ['POST'], requirements: ['slug' => '[a-z0-9][a-z0-9_-]{0,119}', 'documentUuid' => 'doc_[a-z0-9-]+'])]
	public function download(string $slug, string $documentUuid, Request $request): Response
	{
		if (!SiteRegistry::hasCurrent()) {
			return new JsonResponse(['error' => 'Site context required.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$form = $this->forms->findActiveBySiteAndSlug($siteId, $slug);
		if (!$form instanceof FormDefinition) {
			return new JsonResponse(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}

		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->downloadIpLimiter->create($siteId.':doc-dl:'.$clientIp)->consume()->isAccepted()) {
			return new JsonResponse(['error' => 'Too many download requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$decoded = json_decode($request->getContent(), true);
		$token = is_array($decoded) && is_string($decoded['token'] ?? null) ? trim($decoded['token']) : '';
		if ('' === $token) {
			return new JsonResponse(['error' => 'Download token is required.'], Response::HTTP_BAD_REQUEST);
		}

		$doc = $this->documents->findBySiteAndUuid($siteId, $documentUuid);
		if (
			!$doc instanceof FormSubmissionDocument ||
			$doc->getFormId() !== (int) $form->getId() ||
			!$this->documentService->verifyDownloadToken($doc, $token)
		) {
			return new JsonResponse(['error' => 'Document not found or token expired.'], Response::HTTP_NOT_FOUND, [
				'Cache-Control' => 'private, no-store',
				'Referrer-Policy' => 'no-referrer',
			]);
		}

		$bytes = $this->documentService->readDocumentBytes($doc);
		$this->auditRecorder->record(
			summary: sprintf('Public download of PDF document %s', $doc->getDocumentUuid()),
			action: 'form_pdf_downloaded',
			objectType: 'form_submission_documents',
			objectId: $doc->getDocumentUuid(),
			details: ['formId' => $doc->getFormId(), 'submissionId' => $doc->getSubmissionId()],
			siteId: $siteId,
			actorType: 'user',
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
}
