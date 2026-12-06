<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\MessageHandler;

use iikiti\CMS\Forms\Spam\FormSpamFeedbackContext;
use iikiti\CMS\Forms\Spam\FormSpamFeedbackProviderInterface;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Message\DispatchSpamFeedback;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Repository\FormSubmissionRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class DispatchSpamFeedbackHandler
{
	/**
	 * @param iterable<FormSpamFeedbackProviderInterface> $providers
	 */
	public function __construct(
		private FormSubmissionRepository $submissions,
		private FormDefinitionRepository $forms,
		#[AutowireIterator('iikiti.forms.spam_feedback_provider')]
		private iterable $providers = [],
		private ?LoggerInterface $logger = null,
	) {
	}

	public function __invoke(DispatchSpamFeedback $message): void
	{
		$submission = $this->submissions->findOneBy([
			'id' => $message->submissionId,
			'siteId' => $message->siteId,
		]);
		if (!$submission instanceof FormSubmission || $submission->isAnonymized()) {
			return;
		}

		$form = $this->forms->find($submission->getFormId());
		$fieldsSchema = $form instanceof FormDefinition ? $form->getFieldsSchema() : [];

		$context = new FormSpamFeedbackContext(
			siteId: $submission->getSiteId(),
			formId: $submission->getFormId(),
			formSlug: $submission->getFormSlug(),
			submissionId: (int) $submission->getId(),
			normalizedPayload: $submission->getPayload(),
			fieldsSchema: $fieldsSchema,
			userAgent: $submission->getUserAgent(),
			refererUrl: $submission->getRefererUrl(),
			pageUrl: $submission->getPageUrl(),
			locale: $submission->getLocale(),
			clientIp: null,
		);

		foreach ($this->providers as $provider) {
			try {
				if (DispatchSpamFeedback::TYPE_SPAM === $message->feedbackType) {
					$provider->reportSpam($context);
				} else {
					$provider->reportHam($context);
				}
			} catch (\Throwable $e) {
				$this->logger?->warning('Spam feedback provider failed.', [
					'provider' => $provider->getKey(),
					'feedbackType' => $message->feedbackType,
					'submissionId' => $message->submissionId,
					'exception' => $e->getMessage(),
				]);
			}
		}
	}
}
