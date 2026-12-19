<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Events\Entity\EventTicket;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Service\TicketCheckinService;

final readonly class CheckinTicketActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private TicketCheckinService $checkinService,
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		if ($siteId <= 0 || !$this->activationChecker->isActive(EventsBundle::PLUGIN_SLUG, (string) $siteId)) {
			return PipelineNodeResult::continue(['ticket_id' => 0, 'outcome' => 'skipped_inactive', 'checked_in_at' => '']);
		}

		$ticketId = isset($context->inputs['ticket_id']) ? (int) $context->inputs['ticket_id'] : 0;
		$ticketCode = is_string($context->inputs['ticket_code'] ?? null) ? trim($context->inputs['ticket_code']) : '';
		$expectedOccurrenceId = isset($context->inputs['expected_occurrence_id']) ? (int) $context->inputs['expected_occurrence_id'] : null;
		$deviceLabel = is_string($context->inputs['device_label'] ?? null) ? trim($context->inputs['device_label']) : 'pipeline';

		if ('' === $ticketCode && $ticketId > 0) {
			/** @var EventTicket|null $ticket */
			$ticket = $this->entityManager->getRepository(EventTicket::class)->findOneBy([
				'id' => $ticketId,
				'siteId' => $siteId,
			]);
			$ticketCode = $ticket?->getTicketCode() ?? '';
		}

		$result = $this->checkinService->scanAndCheckIn(
			siteId: $siteId,
			tokenOrCode: $ticketCode,
			expectedOccurrenceId: $expectedOccurrenceId,
			scannerUserId: null,
			deviceLabel: $deviceLabel,
		);

		return PipelineNodeResult::continue([
			'ticket_id' => (int) ($result['ticket']['id'] ?? 0),
			'outcome' => $result['outcome'],
			'checked_in_at' => (string) ($result['ticket']['checkedInAt'] ?? ''),
		]);
	}
}
