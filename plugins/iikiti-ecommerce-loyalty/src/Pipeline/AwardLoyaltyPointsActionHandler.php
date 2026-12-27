<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;

final readonly class AwardLoyaltyPointsActionHandler implements PipelineActionHandlerInterface
{
	private const int MAX_POINTS = 100_000_000;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private LoyaltyLedgerService $ledgerService,
		private LoyaltyTierEvaluatorService $tierEvaluator,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		// Strictly bind to the executing pipeline's tenant site (never trust caller-supplied site_id).
		$siteId = $context->siteId;
		$userId = isset($context->inputs['user_id']) ? (int) $context->inputs['user_id'] : 0;
		$points = isset($context->inputs['points']) ? (int) $context->inputs['points'] : 0;
		$reason = is_string($context->inputs['reason'] ?? null) && '' !== trim($context->inputs['reason']) ?
			substr(trim($context->inputs['reason']), 0, 48) :
			LoyaltyLedgerEntry::REASON_ADMIN_ADJUSTMENT;
		$qualifying = (bool) ($context->inputs['qualifying'] ?? false);

		$site = $siteId > 0 ? $this->entityManager->find(Site::class, $siteId) : null;
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(EcommerceLoyaltyBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::stopSilently(['reason' => 'skipped_inactive_site']);
		}

		if ($userId <= 0 || $points <= 0 || $points > self::MAX_POINTS) {
			return PipelineNodeResult::stopSilently(['reason' => 'invalid_inputs']);
		}

		$runRef = is_string($context->metadata['run_id'] ?? null) ? $context->metadata['run_id'] : $context->nodeId;
		$rawKey = sprintf('pipeline:%s:%s:%d:%d', $runRef, $context->nodeId, $userId, $points);
		$idempotencyKey = strlen($rawKey) <= 128 ? $rawKey : 'pipeline:'.hash('sha256', $rawKey);
		$entry = $this->ledgerService->credit(
			siteId: $siteId,
			userId: $userId,
			points: $points,
			reason: $reason,
			idempotencyKey: $idempotencyKey,
			qualifyingPoints: $qualifying ? $points : 0,
			referenceType: 'pipeline',
			actorType: 'system',
			auditAction: 'ecom_loyalty_points_adjusted',
		);

		$this->tierEvaluator->evaluateAndSync($siteId, $userId, actorType: 'system');

		return PipelineNodeResult::continue([
			'ledger_id' => $entry->getId(),
			'balance_after' => $entry->getBalanceAfterPoints(),
		]);
	}
}
