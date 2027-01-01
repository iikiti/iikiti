<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Service\EmailResendService;

/**
 * Pipeline action handler for `comm.resend_email`.
 * Enforces site ownership when invoked from a site-scoped pipeline (context.siteId > 0).
 */
final readonly class ResendEmailActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private EmailResendService $resendService,
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$messageId = isset($context->inputs['message_id']) && is_numeric($context->inputs['message_id']) ?
			(int) $context->inputs['message_id'] :
			(isset($context->config['message_id']) && is_numeric($context->config['message_id']) ? (int) $context->config['message_id'] : 0);

		if ($messageId <= 0) {
			return PipelineNodeResult::throwError('invalid_message_id', 'A valid message_id is required for comm.resend_email.');
		}

		$message = $this->entityManager->find(CommMessage::class, $messageId);
		if (!$message instanceof CommMessage) {
			return PipelineNodeResult::throwError('message_not_found', sprintf('Email message #%d was not found.', $messageId));
		}

		if ($context->siteId > 0 && $message->getSiteId() !== $context->siteId) {
			return PipelineNodeResult::throwError('forbidden', 'Site-scoped pipeline cannot resend emails belonging to another site.');
		}

		$strategy = is_string($context->config['strategy'] ?? null) && '' !== $context->config['strategy'] ?
			$context->config['strategy'] :
			(is_string($context->inputs['strategy'] ?? null) ? $context->inputs['strategy'] : EmailResendService::STRATEGY_NEXT_PRIORITY);

		$transportId = isset($context->config['transport_id']) && is_numeric($context->config['transport_id']) ?
			(int) $context->config['transport_id'] :
			(isset($context->inputs['transport_id']) && is_numeric($context->inputs['transport_id']) ? (int) $context->inputs['transport_id'] : null);

		$maxAttempts = isset($context->config['max_attempts']) && is_numeric($context->config['max_attempts']) ?
			(int) $context->config['max_attempts'] :
			null;

		$recursionDepth = isset($context->metadata['recursionDepth']) && is_numeric($context->metadata['recursionDepth']) ?
			(int) $context->metadata['recursionDepth'] :
			0;

		$result = $this->resendService->resend(
			message: $message,
			transportIdOverride: $transportId,
			strategy: $strategy,
			triggerSource: 'pipeline',
			maxAttemptsOverride: $maxAttempts,
			recursionDepth: $recursionDepth,
		);

		$this->entityManager->refresh($message);

		return PipelineNodeResult::continue([
			'status' => $result->status,
			'attempt_count' => $message->getAttemptCount(),
			'provider_key' => $message->getLastProviderKey(),
			'error_reason' => $result->error,
		]);
	}
}
