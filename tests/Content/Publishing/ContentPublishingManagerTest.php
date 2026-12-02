<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Publishing\ContentPublishingStateSynchronizer;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Content\Publishing\ContentWorkflowPolicyResolver;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Content\Publishing\CoreContentPublishingTypeProvider;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Runtime\WorkflowFormValidator;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ContentPublishingManagerTest extends TestCase
{
	public function testScheduleRejectsWhenBothTimestampsAreEmpty(): void
	{
		$em = self::createStub(EntityManagerInterface::class);
		$manager = $this->buildManager($em);

		$this->expectException(BadRequestHttpException::class);
		$manager->schedule('page', 1, '', null, new User());
	}

	public function testCancelScheduleRejectsInvalidTarget(): void
	{
		$em = self::createStub(EntityManagerInterface::class);
		$manager = $this->buildManager($em);

		$this->expectException(BadRequestHttpException::class);
		$manager->cancelSchedule('page', 1, new User(), 'invalid_target');
	}

	public function testBulkScheduleRejectsEmptyItemsList(): void
	{
		$em = self::createStub(EntityManagerInterface::class);
		$manager = $this->buildManager($em);

		$this->expectException(BadRequestHttpException::class);
		$manager->bulkSchedule([], null, '2026-12-15T12:00:00Z', new User());
	}

	public function testBulkScheduleReturnsPartialFailureAndReloadsDetachedActor(): void
	{
		$actor = self::createStub(User::class);
		$actor->method('getId')->willReturn(7);
		$reloadedActor = self::createStub(User::class);
		$reloadedActor->method('getId')->willReturn(7);

		$repo = self::createStub(ObjectRepository::class);
		$repo->method('find')->willReturn(null);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($repo);
		$em->method('contains')->willReturnOnConsecutiveCalls(true, false);
		$em->expects(self::once())->method('find')->with(User::class, 7)->willReturn($reloadedActor);

		$manager = $this->buildManager($em);

		$result = $manager->bulkSchedule(
			[
				['objectType' => 'page', 'objectId' => 999],
				['objectType' => 'page', 'objectId' => 998],
			],
			null,
			'2026-12-15T12:00:00Z',
			$actor,
		);

		self::assertSame(['total' => 2, 'succeeded' => 0, 'failed' => 2], $result['summary']);
		self::assertSame(404, $result['failed'][0]['status']);
		self::assertSame(404, $result['failed'][1]['status']);
	}

	private function buildManager(EntityManagerInterface $em): ContentPublishingManager
	{
		$types = new ContentPublishingTypeRegistry([new CoreContentPublishingTypeProvider()]);
		$accessPolicy = (new \ReflectionClass(WorkflowAccessPolicy::class))->newInstanceWithoutConstructor();
		$subjectResolver = new ContentWorkflowSubjectResolver(
			$em,
			$types,
			new RevisionTargetRegistry([]),
			$accessPolicy,
			(new \ReflectionClass(PermissionChecker::class))->newInstanceWithoutConstructor(),
		);
		$stateRepo = (new \ReflectionClass(ContentPublishingStateRepository::class))->newInstanceWithoutConstructor();
		$policyResolver = (new \ReflectionClass(ContentWorkflowPolicyResolver::class))->newInstanceWithoutConstructor();
		$wfManager = (new \ReflectionClass(WorkflowInstanceManager::class))->newInstanceWithoutConstructor();
		$formValidator = (new \ReflectionClass(WorkflowFormValidator::class))->newInstanceWithoutConstructor();

		return new ContentPublishingManager(
			$em,
			$subjectResolver,
			$stateRepo,
			new ContentPublishingStateSynchronizer($em, $stateRepo),
			$policyResolver,
			$wfManager,
			$formValidator,
			$accessPolicy,
			$types,
		);
	}
}
