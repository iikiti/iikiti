<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Events\Unit;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Events\Audit\EventsAuditActionProvider;
use iikiti\Extension\Events\Pipeline\CancelBookingActionHandler;
use iikiti\Extension\Events\Pipeline\CheckinTicketActionHandler;
use iikiti\Extension\Events\Pipeline\EventsPipelineActionProvider;
use iikiti\Extension\Events\Pipeline\EventsPipelineContextLinkProvider;
use iikiti\Extension\Events\Pipeline\EventsPipelineTriggerProvider;
use iikiti\Extension\Events\Pipeline\SendBookingReminderActionHandler;
use iikiti\Extension\Events\Pipeline\SyncOccurrencesActionHandler;
use iikiti\Extension\Events\Service\BookingService;
use iikiti\Extension\Events\Service\OccurrenceSyncService;
use iikiti\Extension\Events\Service\TicketCheckinService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class EventsPipelineProvidersTest extends TestCase
{
	public function testTriggerProviderRegistersSevenSafeAsyncTriggers(): void
	{
		$provider = new EventsPipelineTriggerProvider();
		$triggers = $provider->getTriggers();

		self::assertCount(7, $triggers);
		$keys = [];
		foreach ($triggers as $trigger) {
			$keys[] = $trigger->key;
			self::assertSame([PipelineExecutionMode::ASYNC], $trigger->executionModes);
			self::assertSame(PipelineAccessPolicy::INTERNAL_ONLY, $trigger->accessPolicy);
			foreach ($trigger->outputSockets as $socket) {
				self::assertStringNotContainsString('token', $socket->name);
				self::assertStringNotContainsString('hash', $socket->name);
			}
		}

		self::assertContains(EventsPipelineTriggerProvider::TRIGGER_BOOKING_CREATED, $keys);
		self::assertContains(EventsPipelineTriggerProvider::TRIGGER_BOOKING_CONFIRMED, $keys);
		self::assertContains(EventsPipelineTriggerProvider::TRIGGER_BOOKING_DEPOSIT_PAID, $keys);
		self::assertContains(EventsPipelineTriggerProvider::TRIGGER_BOOKING_CANCELLED, $keys);
		self::assertContains(EventsPipelineTriggerProvider::TRIGGER_TICKET_CHECKED_IN, $keys);
		self::assertContains(EventsPipelineTriggerProvider::TRIGGER_OCCURRENCE_CANCELLED, $keys);
		self::assertContains(EventsPipelineTriggerProvider::TRIGGER_CAPACITY_LOW, $keys);
	}

	public function testActionProviderRegistersFourActionsAndMarksReminderOutbound(): void
	{
		$em = $this->createStub(EntityManagerInterface::class);
		$checker = new PluginActivationChecker(
			$this->createStub(\iikiti\CMS\Plugin\PluginRegistry::class),
			$this->createStub(\iikiti\CMS\Registry\SiteRegistry::class),
		);
		$bus = $this->createStub(MessageBusInterface::class);
		$audit = $this->createStub(AuditRecorder::class);

		$availability = new \iikiti\Extension\Events\Service\ResourceAvailabilityService($em);
		$holds = new \iikiti\Extension\Events\Service\CapacityHoldService($em, $availability, $audit);
		$checkin = new TicketCheckinService($em, $audit, 'unit-test-secret-key-at-least-16-bytes');
		$bridge = new \iikiti\Extension\Events\Service\EventsEcommerceBridge($em, $checker);
		$bookings = new BookingService($em, $holds, $checkin, $bridge, $audit, $bus);
		$sync = new OccurrenceSyncService($em, new \iikiti\Extension\Events\Service\RecurrenceExpander());

		$provider = new EventsPipelineActionProvider(
			new CancelBookingActionHandler($em, $checker, $bookings),
			new SendBookingReminderActionHandler($em, $checker, $bus, $audit),
			new CheckinTicketActionHandler($em, $checker, $checkin),
			new SyncOccurrencesActionHandler($em, $checker, $sync),
		);

		$actions = $provider->getActions();
		self::assertCount(4, $actions);

		$reminder = null;
		foreach ($actions as $action) {
			self::assertNotNull($provider->getHandler($action->key));
			if (EventsPipelineActionProvider::ACTION_SEND_BOOKING_REMINDER === $action->key) {
				$reminder = $action;
			}
		}
		self::assertNotNull($reminder);
		self::assertTrue($reminder->isOutboundChannel);
		self::assertSame('email', $reminder->outboundChannelType);
	}

	public function testContextLinkProviderAndAuditActions(): void
	{
		$links = new EventsPipelineContextLinkProvider();
		self::assertTrue($links->supports('events_hub'));
		self::assertTrue($links->supports('event_detail'));
		self::assertTrue($links->supports('events_resource'));
		self::assertNotNull($links->resolveLink(1, 'event_detail', '42'));

		$audit = new EventsAuditActionProvider();
		foreach ($audit->getAuditActions() as $action) {
			self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{1,31}$/', $action);
		}
	}
}
