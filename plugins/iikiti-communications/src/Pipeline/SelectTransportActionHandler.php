<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;

/**
 * Pipeline action handler for `comm.select_transport`.
 *
 * Returns a validated primary + ordered backup transport ID chain consumed by
 * `HubEmailSender` / `TransportRouter::resolveExplicitChain()`.
 */
final readonly class SelectTransportActionHandler implements PipelineActionHandlerInterface
{
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$primaryRaw = $context->inputs['primary_transport_id'] ?? $context->config['primary_transport_id'] ?? null;
		$primaryId = is_numeric($primaryRaw) && (int) $primaryRaw > 0 ? (int) $primaryRaw : null;
		if (null === $primaryId) {
			return PipelineNodeResult::throwError('missing_primary_transport', 'Select Transport requires a valid positive primary_transport_id.');
		}

		$rawBackups = $context->inputs['backup_transport_ids'] ?? $context->config['backup_transport_ids'] ?? [];
		$backupIds = [];
		if (is_array($rawBackups)) {
			foreach ($rawBackups as $candidate) {
				if (is_numeric($candidate) && (int) $candidate > 0 && (int) $candidate !== $primaryId) {
					$backupIds[] = (int) $candidate;
				}
			}
		}
		$backupIds = array_values(array_unique($backupIds));

		$fallbackToPriority = (bool) ($context->inputs['fallback_to_priority'] ?? $context->config['fallback_to_priority'] ?? true);

		return PipelineNodeResult::continue([
			'primary_transport_id' => $primaryId,
			'backup_transport_ids' => $backupIds,
			'fallback_to_priority' => $fallbackToPriority,
		]);
	}
}
