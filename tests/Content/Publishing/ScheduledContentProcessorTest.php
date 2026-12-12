<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Publishing;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\Action\ContentPublishingActionHandler;
use iikiti\CMS\Content\Publishing\ContentPublishingStateSynchronizer;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeDefinition;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubject;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Content\Publishing\CoreContentPublishingTypeProvider;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Content\Publishing\ScheduledContentProcessor;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\DigitalAsset\Publish\DigitalAssetPublishGuardInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Exception\DigitalAssetPublishBlockedException;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Workflow\Action\WorkflowActionContext;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Runtime\AppliedWorkflowTransition;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Notifier\AdminRecipientsProviderInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class ScheduledContentProcessorTest extends TestCase
{
	public function testProcessDueSkipsAlreadyClaimedItemsWithoutCountingThem(): void
	{
		$now = new \DateTimeImmutable('2026-12-01T12:00:00Z');
		$clock = new MockClock($now);

		$connection = self::createStub(Connection::class);
		$connection->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
			[['object_id' => 10, 'object_type' => 'page']],
			[],
		);
		$connection->method('fetchOne')->willReturn(false);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);
		$em->method('isOpen')->willReturn(true);

		$processor = $this->buildProcessor($em, $connection, $clock);
		$result = $processor->processDue();

		self::assertSame(['published' => 0, 'unpublished' => 0, 'failed' => 0], $result);
	}

	public function testRecordFailureUsesDbalAndNotifiesAdminsOnMaxAttempts(): void
	{
		$now = new \DateTimeImmutable('2026-12-01T12:00:00Z');
		$clock = new MockClock($now);

		$connection = $this->createMock(Connection::class);
		$connection->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
			[['object_id' => 42, 'object_type' => 'page']],
			[],
		);
		$connection->method('fetchOne')->willReturn(42);
		$connection->method('fetchAssociative')->willReturn(['schedule_attempts' => 4, 'object_type' => 'page']);
		$connection->expects(self::exactly(2))->method('executeStatement')->willReturnCallback(
			static function (string $sql, array $params): int {
				if (str_contains($sql, 'schedule_attempts = :attempts')) {
					self::assertSame(5, $params['attempts']);
					self::assertNull($params['nextRetry']);
					self::assertSame('Scheduled publishing failed due to an internal error. Check server logs for details.', $params['error']);
				}

				return 1;
			},
		);

		$repo = self::createStub(ObjectRepository::class);
		$repo->method('find')->willReturn(null);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);
		$em->method('isOpen')->willReturn(true);
		$em->method('getRepository')->willReturn($repo);

		$emailSender = $this->createMock(\iikiti\CMS\Mail\EmailSenderInterface::class);
		$emailSender->expects(self::once())->method('send')->willReturn(\iikiti\CMS\Mail\EmailSendResult::sent());

		$recipients = self::createStub(AdminRecipientsProviderInterface::class);
		$recipients->method('getAdminRecipients')->willReturn([new Recipient('admin@example.test')]);

		$processor = $this->buildProcessor($em, $connection, $clock, $emailSender, $recipients);
		$result = $processor->processDue();

		self::assertSame(['published' => 0, 'unpublished' => 0, 'failed' => 1], $result);
	}

	public function testInFlightUnpublishUpdatesDigitalAssetVisibilityAndDispatchesEvent(): void
	{
		$now = new \DateTimeImmutable('2026-12-01T12:00:00Z');
		$clock = new MockClock($now);

		$asset = new UploadedDigitalAsset('Asset', 'image/png', 'pub-token-1');
		$asset->setSiteId(0);
		$asset->setVisibility(AbstractDigitalAsset::VISIBILITY_PUBLIC);

		$state = new ContentPublishingState(99, 'digital_asset', 0, 'draft', true);
		$state->setUnpublishAt($now->modify('-1 minute'));

		$connection = $this->createMock(Connection::class);
		$connection->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
			[],
			[['object_id' => 99, 'object_type' => 'digital_asset']],
		);
		$connection->method('fetchOne')->willReturn(99);
		$connection->expects(self::once())->method('beginTransaction');
		$connection->expects(self::once())->method('commit');

		$assetRepo = self::createStub(ObjectRepository::class);
		$assetRepo->method('find')->willReturn($asset);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);
		$em->method('isOpen')->willReturn(true);
		$em->method('getRepository')->willReturn($assetRepo);
		$em->method('find')->willReturn($state);

		$dispatched = [];
		$dispatcher = $this->createMock(EventDispatcherInterface::class);
		$dispatcher->expects(self::exactly(2))->method('dispatch')->willReturnCallback(
			static function (object $event, ?string $eventName = null) use (&$dispatched): object {
				$dispatched[] = [$event, $eventName];

				return $event;
			},
		);

		$processor = $this->buildProcessor($em, $connection, $clock, eventDispatcher: $dispatcher);
		$result = $processor->processDue();

		self::assertSame(['published' => 0, 'unpublished' => 1, 'failed' => 0], $result);
		self::assertFalse($state->isLive());
		self::assertNull($state->getUnpublishAt());
		self::assertSame(AbstractDigitalAsset::VISIBILITY_PRIVATE, $asset->getVisibility());
		self::assertCount(2, $dispatched);
		self::assertInstanceOf(DigitalAssetEvent::class, $dispatched[0][0]);
		self::assertSame(DigitalAssetEvents::UPDATED, $dispatched[0][1]);
		self::assertInstanceOf(ContentPublishingEvent::class, $dispatched[1][0]);
		self::assertSame(ContentPublishingEvents::UNPUBLISHED, $dispatched[1][1]);
		self::assertSame('digital_asset', $dispatched[1][0]->objectType);
		self::assertSame(99, $dispatched[1][0]->objectId);
		self::assertTrue($dispatched[1][0]->wasScheduled);
	}

	public function testDigitalAssetPublishGuardBlocksPublishingBeforeVisibilityMutation(): void
	{
		$asset = new UploadedDigitalAsset('Guarded Asset', 'image/png', 'pub-guard-1');
		$asset->setSiteId(0);
		$asset->setVisibility(AbstractDigitalAsset::VISIBILITY_PRIVATE);

		$typeDef = new ContentPublishingTypeDefinition('digital_asset', AbstractDigitalAsset::class, 'Digital Asset', 'DigitalAsset');
		$subject = new ContentWorkflowSubject('digital_asset', 77, $asset, $typeDef, null);
		$state = new ContentPublishingState(77, 'digital_asset', 0, 'draft', false);

		$connection = self::createStub(Connection::class);
		$connection->method('fetchOne')->willReturn(77);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$stateRepo = $this->createMock(ContentPublishingStateRepository::class);
		$stateRepo->expects(self::once())->method('findByObjectId')->willReturn($state);

		$guard = new class implements DigitalAssetPublishGuardInterface {
			public function assertCanPublish(AbstractDigitalAsset $asset, ?User $actor = null): void
			{
				throw new DigitalAssetPublishBlockedException(77, 'Enrichment review pending.', ['proposalId' => 5]);
			}
		};

		$handler = new ContentPublishingActionHandler(
			$em,
			new ContentPublishingStateSynchronizer($em, $stateRepo),
			new SitePartitionManager($connection, new DatabaseTableNameResolver($connection, 'iikiti_iikiti')),
			new DatabaseTableNameResolver($connection, 'iikiti_iikiti'),
			digitalAssetPublishGuards: [$guard],
		);

		$version = new \ReflectionClass(WorkflowDefinitionVersion::class)->newInstanceWithoutConstructor();
		$instance = new \ReflectionClass(WorkflowInstance::class)->newInstanceWithoutConstructor();
		$instance->setContext([]);
		$transition = new AppliedWorkflowTransition('publish_now', ['draft'], ['published'], ['actionKey' => 'core.content_publishing.publish'], ['draft' => 1], ['published' => 1]);
		$context = new WorkflowActionContext($version, $instance, $transition, null, $subject);

		try {
			$handler->handle('core.content_publishing.publish', $context);
			self::fail('Expected DigitalAssetPublishBlockedException to be thrown.');
		} catch (DigitalAssetPublishBlockedException $e) {
			self::assertSame('Enrichment review pending.', $e->getMessage());
			self::assertSame(AbstractDigitalAsset::VISIBILITY_PRIVATE, $asset->getVisibility());
			self::assertFalse($state->isLive());
		}
	}

	private function buildProcessor(
		EntityManagerInterface $em,
		Connection $connection,
		MockClock $clock,
		?\iikiti\CMS\Mail\EmailSenderInterface $emailSender = null,
		?AdminRecipientsProviderInterface $recipients = null,
		?EventDispatcherInterface $eventDispatcher = null,
	): ScheduledContentProcessor {
		$tableNames = new DatabaseTableNameResolver($connection, 'iikiti_iikiti');
		$partitions = new SitePartitionManager($connection, $tableNames);
		$types = new ContentPublishingTypeRegistry([new CoreContentPublishingTypeProvider()]);
		$subjectResolver = new ContentWorkflowSubjectResolver(
			$em,
			$types,
			new RevisionTargetRegistry([]),
			new \ReflectionClass(WorkflowAccessPolicy::class)->newInstanceWithoutConstructor(),
			new \ReflectionClass(PermissionChecker::class)->newInstanceWithoutConstructor(),
		);
		$stateRepo = new \ReflectionClass(ContentPublishingStateRepository::class)->newInstanceWithoutConstructor();
		$wfManager = new \ReflectionClass(WorkflowInstanceManager::class)->newInstanceWithoutConstructor();

		return new ScheduledContentProcessor(
			$em,
			$tableNames,
			$partitions,
			$subjectResolver,
			new ContentPublishingStateSynchronizer($em, $stateRepo),
			$wfManager,
			emailSender: $emailSender,
			adminRecipients: $recipients,
			clock: $clock,
			eventDispatcher: $eventDispatcher,
		);
	}
}
