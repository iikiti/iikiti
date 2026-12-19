<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Service\BookingService;

final readonly class CancelBookingActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private BookingService $bookingService,
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		if ($siteId <= 0 || !$this->activationChecker->isActive(EventsBundle::PLUGIN_SLUG, (string) $siteId)) {
			return PipelineNodeResult::continue(['booking_id' => 0, 'state' => 'skipped_inactive', 'cancelled' => false]);
		}

		$bookingId = isset($context->inputs['booking_id']) ? (int) $context->inputs['booking_id'] : 0;
		$bookingNumber = is_string($context->inputs['booking_number'] ?? null) ? trim($context->inputs['booking_number']) : '';
		$reason = is_string($context->inputs['reason'] ?? null) ? trim($context->inputs['reason']) : (is_string($context->config['reason'] ?? null) ? trim($context->config['reason']) : 'Cancelled by pipeline');
		$notify = (bool) ($context->inputs['notify_attendee'] ?? $context->config['notify_attendee'] ?? true);

		$repo = $this->entityManager->getRepository(EventBooking::class);
		/** @var EventBooking|null $booking */
		$booking = $bookingId > 0 ?
			$repo->findOneBy(['id' => $bookingId, 'siteId' => $siteId]) :
			('' !== $bookingNumber ? $repo->findOneBy(['bookingNumber' => strtoupper($bookingNumber), 'siteId' => $siteId]) : null);

		if (null === $booking) {
			return PipelineNodeResult::continue(['booking_id' => 0, 'state' => 'not_found', 'cancelled' => false]);
		}

		if (in_array($booking->getState(), [EventBooking::STATE_CANCELLED, EventBooking::STATE_REFUNDED], true)) {
			return PipelineNodeResult::continue([
				'booking_id' => (int) $booking->getId(),
				'state' => $booking->getState(),
				'cancelled' => false,
			]);
		}

		$this->bookingService->cancelBooking($booking, $reason, $notify);

		return PipelineNodeResult::continue([
			'booking_id' => (int) $booking->getId(),
			'state' => $booking->getState(),
			'cancelled' => true,
		]);
	}
}
