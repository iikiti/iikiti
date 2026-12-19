<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\Extension\Forms\Document\FormDocumentService;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Repository\FormSubmissionRepository;

final readonly class GenerateFormPdfActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private FormSubmissionRepository $submissions,
		private FormDefinitionRepository $forms,
		private FormDocumentService $documentService,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$input = is_array($context->inputs['submission'] ?? null) ?
			$context->inputs['submission'] :
			$context->inputs;
		$submissionId = is_numeric($input['submission_id'] ?? null) ?
			(int) $input['submission_id'] :
			(is_numeric($context->config['submission_id'] ?? null) ? (int) $context->config['submission_id'] : 0);

		if ($submissionId <= 0) {
			return PipelineNodeResult::throwError('missing_submission_id', 'No valid submission_id provided to forms.generate_pdf.');
		}

		$submission = $this->submissions->findOneBy(['id' => $submissionId, 'siteId' => $context->siteId]);
		if (!$submission instanceof FormSubmission) {
			return PipelineNodeResult::throwError('submission_not_found', sprintf('Submission #%d not found for site #%d.', $submissionId, $context->siteId));
		}

		$form = $this->forms->findOneBy(['id' => $submission->getFormId(), 'siteId' => $context->siteId]);
		if (!$form instanceof FormDefinition) {
			return PipelineNodeResult::throwError('form_not_found', 'Parent form definition not found.');
		}

		$templateKey = is_string($context->config['template_key'] ?? null) ? $context->config['template_key'] : 'receipt';
		$paperSize = is_string($context->config['paper_size'] ?? null) ? $context->config['paper_size'] : 'A4';
		$orientation = is_string($context->config['orientation'] ?? null) ? $context->config['orientation'] : 'portrait';
		$issueLink = filter_var($context->config['issue_download_link'] ?? false, FILTER_VALIDATE_BOOLEAN);

		try {
			$result = $this->documentService->generateForSubmission(
				form: $form,
				submission: $submission,
				templateKey: $templateKey,
				forceRegenerate: false,
				issueDownloadToken: $issueLink,
				paperSize: $paperSize,
				orientation: $orientation,
			);
		} catch (\Throwable $e) {
			return PipelineNodeResult::throwError('pdf_generation_failed', $e->getMessage());
		}

		// Never emit raw download tokens or binary PDF bytes on pipeline sockets.
		return PipelineNodeResult::continue([
			'out' => [
				'document_uuid' => $result->document->getDocumentUuid(),
				'template_key' => $result->document->getTemplateKey(),
				'filename' => $result->document->getFilename(),
				'size_bytes' => $result->document->getSizeBytes(),
				'sha256' => $result->document->getSha256(),
			],
		]);
	}
}
