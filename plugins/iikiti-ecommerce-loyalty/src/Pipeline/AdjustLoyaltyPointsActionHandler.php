<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;

final readonly class AdjustLoyaltyPointsActionHandler implements PipelineActionHandlerInterface
{
	private const int MAX_ABS_POINTS = 100_000_000;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private LoyaltyLedgerService $ledgerService,
		private LoyaltyTierEvaluatorService $tierEvaluator,
		private AuditRecorder $auditRecorder,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		// Strictly bind to the executing pipeline's tenant site (never trust caller-supplied site_id).
		$siteId = $context->siteId;
		$userId = isset($context->inputs['user_id']) ? (int) $context->inputs['user_id'] : 0;
		$deltaPoints = isset($context->inputs['delta_points']) ? (int) $context->inputs['delta_points'] : 0;
		$qualifying = (bool) ($context->inputs['qualifying'] ?? false);

		$site = $siteId > 0 ? $this->entityManager->find(Site::class, $siteId) : null;
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(EcommerceLoyaltyBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::stopSilently(['reason' => 'skipped_inactive_site']);
		}

		if ($userId <= 0 || 0 === $deltaPoints || \PHP_INT_MIN === $deltaPoints || abs($deltaPoints) > self::MAX_ABS_POINTS) {
			return PipelineNodeResult::stopSilently(['reason' => 'invalid_inputs']);
		}

		$runRef = is_string($context->metadata['run_id'] ?? null) ? $context->metadata['run_id'] : $context->nodeId;
		$rawKey = sprintf('pipeline_adj:%s:%s:%d:%d', $runRef, $context->nodeId, $userId, $deltaPoints);
		$idempotencyKey = strlen($rawKey) <= 128 ? $rawKey : 'pipeline_adj:'.hash('sha256', $rawKey);

		if ($deltaPoints > 0) {
			$entry = $this->ledgerService->credit(
				siteId: $siteId,
				userId: $userId,
				points: $deltaPoints,
				reason: LoyaltyLedgerEntry::REASON_ADMIN_ADJUSTMENT,
				idempotencyKey: $idempotencyKey,
				qualifyingPoints: $qualifying ? $deltaPoints : 0,
				referenceType: 'pipeline',
				actorType: 'system',
				auditAction: 'ecom_loyalty_points_adjusted',
			);
		} else {
			/** @var LoyaltyLedgerEntry $entry */
			$entry = $this->entityManager->wrapInTransaction(fn (): LoyaltyLedgerEntry => $this->ledgerService->clawbackInTransaction(
				siteId: $siteId,
				userId: $userId,
				clawbackPoints: abs($deltaPoints),
				idempotencyKey: $idempotencyKey,
				referenceType: 'pipeline',
				referenceId: 0,
				reason: LoyaltyLedgerEntry::REASON_ADMIN_ADJUSTMENT,
				qualifying: $qualifying,
			));
			$this->auditRecorder->record(
				summary: sprintf('Adjusted loyalty points by %d for user #%d via pipeline', $deltaPoints, $userId),
				action: 'ecom_loyalty_points_adjusted',
				objectType: 'ecommerce_loyalty_accounts',
				objectId: $entry->getAccountId(),
				siteId: $siteId,
				actorType: 'system',
			);
		}

		$this->tierEvaluator->evaluateAndSync($siteId, $userId, actorType: 'system');

		return PipelineNodeResult::continue([
			'ledger_id' => $entry->getId(),
			'balance_after' => $entry->getBalanceAfterPoints(),
		]);
	}
}
