<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Workflow\Graph\WorkflowGraphCompiler;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Runtime\AppliedWorkflowTransition;
use iikiti\CMS\Workflow\Runtime\WorkflowTransitionResult;
use iikiti\CMS\Workflow\Task\WorkflowTaskAssignmentRegistry;
use iikiti\CMS\Workflow\Task\WorkflowTaskSynchronizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final class WorkflowTaskSynchronizerTest extends TestCase
{
	public function testCreatesRoleTaskOnEntryAndCompletesItWhenPlaceIsLeft(): void
	{
		$site = new Site();
		$instance = $this->createInstance($site);
		$role = new Role('Site manager', 'ROLE_SITE_MANAGER');
		$roleRepository = self::createStub(EntityRepository::class);
		$roleRepository->method('findOneBy')->willReturn($role);
		$createdTasks = [];
		$taskRepository = self::createStub(EntityRepository::class);
		$taskRepository->method('findBy')->willReturnCallback(static function () use (&$createdTasks): array {
			return $createdTasks;
		});
		$entityManager = $this->createMock(EntityManagerInterface::class);
		$entityManager->method('getRepository')->willReturnCallback(static fn (string $class): EntityRepository => WorkflowTask::class === $class ? $taskRepository : $roleRepository);
		$entityManager->expects(self::once())->method('persist')->willReturnCallback(static function (WorkflowTask $task) use (&$createdTasks): void {
			$createdTasks[] = $task;
		});
		$synchronizer = new WorkflowTaskSynchronizer(
			$entityManager,
			new WorkflowGraphCompiler(),
			new WorkflowTaskAssignmentRegistry(),
			new WorkflowAccessPolicy(
				new DigitalAssetAccessPolicy(self::createStub(SiteRepository::class), self::createStub(RoleHierarchyInterface::class)),
				self::createStub(RoleHierarchyInterface::class),
			),
		);

		self::assertSame(1, $synchronizer->createInitialTasks($instance));
		self::assertCount(1, $createdTasks);
		self::assertSame('ROLE_SITE_MANAGER', $createdTasks[0]->getAssigneeRoleKey());
		self::assertSame('open', $createdTasks[0]->getStatus());

		$synchronizer->synchronize($instance, new WorkflowTransitionResult(
			['review' => 1],
			['complete' => 1],
			[new AppliedWorkflowTransition('finish', ['review'], ['complete'], [], ['review' => 1], ['complete' => 1])],
			true,
		));

		self::assertSame('completed', $createdTasks[0]->getStatus());
	}

	public function testSyncSupplementalTaskIsIdempotentAndCleanedUpOnExitBeforeHumanTaskGuard(): void
	{
		$site = new Site();
		$siteRef = new \ReflectionProperty($site, 'id');
		$siteRef->setValue($site, 10);

		$user = self::createStub(User::class);
		$user->method('getId')->willReturn(7);
		$user->method('getRoles')->willReturn(['ROLE_EDITOR']);
		$user->method('registeredToSite')->willReturnCallback(static fn (int|string|null $id): bool => 10 === (int) $id);

		$instance = new WorkflowInstance(new WorkflowDefinitionVersion(
			new WorkflowDefinition('editorial.test', 'Editorial', 'site', '10'),
			1,
			[
				'places' => ['in_review', 'approved', 'draft'],
				'initialPlaces' => ['in_review'],
				'finalPlaces' => ['approved'],
				'transitions' => [
					['name' => 'resubmit', 'from' => 'draft', 'to' => 'in_review'],
					['name' => 'approve', 'from' => 'in_review', 'to' => 'approved'],
					['name' => 'request_changes', 'from' => 'in_review', 'to' => 'draft'],
				],
				'metadata' => ['policyKey' => 'core.content_publishing'],
			],
		), $site);

		$tasks = [];
		$taskRepo = self::createStub(EntityRepository::class);
		$taskRepo->method('findOneBy')->willReturnCallback(static function (array $criteria) use (&$tasks): ?WorkflowTask {
			foreach ($tasks as $task) {
				if (isset($criteria['sourceKey']) && $task->getSourceKey() === $criteria['sourceKey'] && in_array($task->getStatus(), ['open', 'claimed'], true)) {
					return $task;
				}
			}

			return null;
		});
		$taskRepo->method('findBy')->willReturnCallback(static function () use (&$tasks): array {
			return $tasks;
		});

		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($taskRepo);
		$em->expects(self::once())->method('persist')->willReturnCallback(static function (WorkflowTask $task) use (&$tasks): void {
			$tasks[] = $task;
		});
		$em->expects(self::once())->method('flush');

		$synchronizer = new WorkflowTaskSynchronizer(
			$em,
			new WorkflowGraphCompiler(),
			new WorkflowTaskAssignmentRegistry(),
			new WorkflowAccessPolicy(
				new DigitalAssetAccessPolicy(self::createStub(SiteRepository::class), self::createStub(RoleHierarchyInterface::class)),
				self::createStub(RoleHierarchyInterface::class),
			),
		);

		$task1 = $synchronizer->syncSupplementalTask($instance, 'in_review', 'editorial_review_mention', 'editorial_thread:42:user:7', $user, 'Review comment');
		$task2 = $synchronizer->syncSupplementalTask($instance, 'in_review', 'editorial_review_mention', 'editorial_thread:42:user:7', $user, 'Review comment');

		self::assertSame($task1, $task2);
		self::assertTrue($task1->isSupplemental());
		self::assertSame('in_review', $task1->getParentPlaceKey());
		self::assertSame('open', $task1->getStatus());

		// Leaving `in_review` backward cancels the supplemental task even though `in_review` has no humanTask metadata in this graph.
		$synchronizer->synchronize($instance, new WorkflowTransitionResult(
			['in_review' => 1],
			['draft' => 1],
			[new AppliedWorkflowTransition('request_changes', ['in_review'], ['draft'], ['navigation' => 'back'], ['in_review' => 1], ['draft' => 1])],
			false,
		));

		self::assertSame('cancelled', $task1->getStatus());
	}

	private function createInstance(Site $site): WorkflowInstance
	{
		return new WorkflowInstance(new WorkflowDefinitionVersion(
			new WorkflowDefinition('site.review', 'Review', 'site', '7'),
			1,
			[
				'places' => [
					['id' => 'review', 'metadata' => ['humanTask' => ['roleKey' => 'ROLE_SITE_MANAGER']]],
					'complete',
				],
				'initialPlaces' => ['review'],
				'finalPlaces' => ['complete'],
				'transitions' => [['name' => 'finish', 'from' => 'review', 'to' => 'complete']],
				'metadata' => ['policyKey' => 'core.site_workflow'],
			],
		), $site);
	}
}
