<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Document;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Entity\FormSubmissionDocument;
use iikiti\Extension\Forms\Repository\FormSubmissionDocumentRepository;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use Symfony\Component\Uid\Uuid;

final readonly class FormDocumentService
{
	public const int DEFAULT_DOWNLOAD_TTL_SECONDS = 604_800; // 7 days

	public function __construct(
		private EntityManagerInterface $entityManager,
		private FormSubmissionDocumentRepository $documents,
		private FormDocumentTemplateRenderer $templateRenderer,
		private FormDocumentRendererInterface $pdfRenderer,
		private AssetStorageInterface $storage,
		private FormSubmissionTokenService $tokens,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function generateForSubmission(
		FormDefinition $form,
		FormSubmission $submission,
		string $templateKey = 'receipt',
		bool $forceRegenerate = false,
		bool $issueDownloadToken = false,
		string $paperSize = 'A4',
		string $orientation = 'portrait',
	): FormDocumentResult {
		$submissionId = $submission->getId();
		if (null === $submissionId) {
			throw new \DomainException('Cannot persist PDF documents for zero-storage form submissions.');
		}

		$cleaned = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($templateKey)));
		$cleanKey = null !== $cleaned && '' !== $cleaned ? $cleaned : 'receipt';
		$existing = $this->documents->findBySubmissionAndTemplate($submissionId, $cleanKey);
		if ($existing instanceof FormSubmissionDocument && !$forceRegenerate) {
			$bytes = $this->readDocumentBytes($existing);
			$rawToken = null;
			if ($issueDownloadToken) {
				$rawToken = bin2hex(random_bytes(32));
				$existing->setDownloadToken(
					$this->tokens->hashDocumentToken($form->getSiteId(), $rawToken),
					new \DateTimeImmutable(sprintf('+%d seconds', self::DEFAULT_DOWNLOAD_TTL_SECONDS), new \DateTimeZone('UTC')),
				);
				$this->entityManager->flush();
			}

			return new FormDocumentResult($existing, $bytes, $rawToken);
		}

		$pdfConfig = $form->getPdfConfig();
		$customBody = is_string($pdfConfig['customTemplate'] ?? null) ? $pdfConfig['customTemplate'] : null;

		$rendered = $this->templateRenderer->render($form, $submission, $cleanKey, $customBody);
		try {
			$pdfBytes = $this->pdfRenderer->renderHtml(
				html: $rendered['html'],
				paperSize: $paperSize,
				orientation: $orientation,
				chrootDir: $rendered['chrootDir'],
			);
		} finally {
			FormDocumentTemplateRenderer::cleanupDirectory($rendered['chrootDir']);
		}

		$siteId = $form->getSiteId();
		$formId = (int) $form->getId();
		$documentUuid = $existing instanceof FormSubmissionDocument ?
			$existing->getDocumentUuid() :
			'doc_'.Uuid::v7()->toRfc4122();
		$keyHash = hash('sha256', sprintf('forms:%d:%d:%s', $siteId, $formId, $documentUuid));
		$storageKey = sprintf('%s/%s.pdf', substr($keyHash, 0, 2), $keyHash);
		$slugPart = preg_replace('/[^a-z0-9_-]/i', '-', $form->getSlug());
		$filename = sprintf('%s-%s.pdf', null !== $slugPart && '' !== $slugPart ? $slugPart : 'form', $cleanKey);
		$sha256 = hash('sha256', $pdfBytes);

		$stream = fopen('php://temp', 'rb+');
		if (false === $stream) {
			throw new \RuntimeException('Failed to open temporary stream for PDF storage.');
		}
		try {
			fwrite($stream, $pdfBytes);
			rewind($stream);
			$this->storage->writeStream($storageKey, $stream, $this->pdfRenderer->getMimeType());
		} finally {
			fclose($stream);
		}

		if ($existing instanceof FormSubmissionDocument) {
			$doc = $existing->updateRenderedFile($storageKey, $filename, strlen($pdfBytes), $sha256, $this->pdfRenderer->getMimeType());
		} else {
			$doc = new FormSubmissionDocument(
				siteId: $siteId,
				formId: $formId,
				submissionId: $submissionId,
				templateKey: $cleanKey,
				storageKey: $storageKey,
				filename: $filename,
				sizeBytes: strlen($pdfBytes),
				sha256: $sha256,
				mimeType: $this->pdfRenderer->getMimeType(),
				documentUuid: $documentUuid,
			);
			$this->entityManager->persist($doc);
		}

		$rawToken = null;
		if ($issueDownloadToken) {
			$rawToken = bin2hex(random_bytes(32));
			$doc->setDownloadToken(
				$this->tokens->hashDocumentToken($siteId, $rawToken),
				new \DateTimeImmutable(sprintf('+%d seconds', self::DEFAULT_DOWNLOAD_TTL_SECONDS), new \DateTimeZone('UTC')),
			);
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Generated PDF document %s (%s) for submission %s', $doc->getDocumentUuid(), $cleanKey, $submission->getSubmissionUuid()),
			action: 'form_pdf_generated',
			objectType: 'form_submission_documents',
			objectId: $doc->getDocumentUuid(),
			details: [
				'formId' => $formId,
				'submissionId' => $submissionId,
				'templateKey' => $cleanKey,
				'sizeBytes' => strlen($pdfBytes),
			],
			siteId: $siteId,
			actorType: 'system',
		);

		return new FormDocumentResult($doc, $pdfBytes, $rawToken);
	}

	public function readDocumentBytes(FormSubmissionDocument $doc): string
	{
		$stream = $this->storage->readStream($doc->getStorageKey());
		try {
			$bytes = stream_get_contents($stream);
			if (false === $bytes) {
				throw new \RuntimeException('Failed to read PDF document from storage.');
			}

			return $bytes;
		} finally {
			fclose($stream);
		}
	}

	public function verifyDownloadToken(FormSubmissionDocument $doc, string $rawToken): bool
	{
		$expectedHash = $doc->getDownloadTokenHash();
		$expiresAt = $doc->getDownloadExpiresAt();
		if (null === $expectedHash || null === $expiresAt || '' === trim($rawToken)) {
			return false;
		}
		if ($expiresAt <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
			return false;
		}
		$actualHash = $this->tokens->hashDocumentToken($doc->getSiteId(), trim($rawToken));

		return hash_equals($expectedHash, $actualHash);
	}

	public function deleteDocument(FormSubmissionDocument $doc): void
	{
		try {
			if ($this->storage->exists($doc->getStorageKey())) {
				$this->storage->delete($doc->getStorageKey());
			}
		} catch (\Throwable) {
			// Best-effort blob removal; DB row deletion must still proceed for DSAR/retention compliance.
		}

		$uuid = $doc->getDocumentUuid();
		$siteId = $doc->getSiteId();
		$this->entityManager->remove($doc);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted PDF document %s', $uuid),
			action: 'form_pdf_deleted',
			objectType: 'form_submission_documents',
			objectId: $uuid,
			siteId: $siteId,
			actorType: 'system',
		);
	}
}
