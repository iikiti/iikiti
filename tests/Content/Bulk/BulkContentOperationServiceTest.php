<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Bulk;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Content\Bulk\BulkContentAction;
use iikiti\CMS\Content\Bulk\BulkContentOperationService;
use iikiti\CMS\Content\Bulk\BulkOperationContext;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Publishing\ContentPublishingStateSynchronizer;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Content\Publishing\ContentWorkflowPolicyResolver;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Content\Publishing\CoreContentPublishingTypeProvider;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Runtime\WorkflowFormValidator;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class BulkContentOperationServiceTest extends TestCase
{
	public function testRejectsEmptyItems(): void
	{
		$service = $this->buildService();

		$this->expectException(BadRequestHttpException::class);
		$service->execute(BulkContentAction::Publish, [], [], new User());
	}

	public function testRejectsUnsupportedObjectType(): void
	{
		$service = $this->buildService();

		$this->expectException(BadRequestHttpException::class);
		$service->execute(
			BulkContentAction::Publish,
			[['objectType' => 'digital_asset', 'objectId' => 5]],
			[],
			new User(),
		);
	}

	public function testEnforcesBatchSizeCap(): void
	{
		$service = $this->buildService();
		$items = [];
		for ($i = 1; $i <= BulkContentOperationService::MAX_ITEMS + 1; ++$i) {
			$items[] = ['objectType' => 'page', 'objectId' => $i];
		}

		$this->expectException(BadRequestHttpException::class);
		$service->execute(BulkContentAction::Publish, $items, [], new User());
	}

	public function testDryRunReportsInvalidItemsWithoutMutating(): void
	{
		$repo = self::createStub(\iikiti\CMS\Repository\ObjectRepository::class);
		$repo->method('find')->willReturn(null);
		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($repo);
		$em->expects(self::never())->method('wrapInTransaction');
		$em->expects(self::never())->method('flush');

		$site = self::createStub(\iikiti\CMS\Entity\Object\Site::class);
		$site->method('getId')->willReturn(1);
		$actor = self::createStub(User::class);
		$actor->method('getGlobalRoles')->willReturn([]);
		\iikiti\CMS\Registry\SiteRegistry::pushSite($site);
		try {
			$service = $this->buildService($em);
			$result = $service->execute(
				BulkContentAction::Publish,
				[
					['objectType' => 'page', 'objectId' => 999],
					['objectType' => 'page', 'objectId' => 999], // duplicate must be deduped
				],
				[],
				$actor,
				atomic: true,
				dryRun: true,
			);
		} finally {
			\iikiti\CMS\Registry\SiteRegistry::popSite();
		}

		self::assertTrue($result['dryRun']);
		self::assertSame(1, $result['summary']['total']);
		self::assertSame(0, $result['summary']['valid']);
		self::assertSame(1, $result['summary']['failed']);
	}

	public function testAtomicModeReturns422WhenPreFlightValidationFails(): void
	{
		$repo = self::createStub(\iikiti\CMS\Repository\ObjectRepository::class);
		$repo->method('find')->willReturn(null);
		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($repo);
		$em->expects(self::never())->method('wrapInTransaction');

		$site = self::createStub(\iikiti\CMS\Entity\Object\Site::class);
		$site->method('getId')->willReturn(1);
		$actor = self::createStub(User::class);
		$actor->method('getGlobalRoles')->willReturn([]);
		\iikiti\CMS\Registry\SiteRegistry::pushSite($site);
		try {
			$service = $this->buildService($em);
			$result = $service->execute(
				BulkContentAction::Publish,
				[['objectType' => 'page', 'objectId' => 999]],
				[],
				$actor,
				atomic: true,
				dryRun: false,
			);
		} finally {
			\iikiti\CMS\Registry\SiteRegistry::popSite();
		}

		self::assertTrue($result['rolledBack']);
		self::assertSame(422, $result['httpStatus']);
		self::assertSame(0, $result['summary']['succeeded']);
		self::assertSame(1, $result['summary']['failed']);
	}

	public function testSetAuthorRequiresSiteManagerOrGlobalAdmin(): void
	{
		$site = self::createStub(\iikiti\CMS\Entity\Object\Site::class);
		$site->method('getId')->willReturn(1);
		$actor = self::createStub(User::class);
		$actor->method('getGlobalRoles')->willReturn([]);
		\iikiti\CMS\Registry\SiteRegistry::pushSite($site);
		try {
			$this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
			$this->buildService()->execute(
				BulkContentAction::SetAuthor,
				[['objectType' => 'page', 'objectId' => 10]],
				['authorId' => 2],
				$actor,
			);
		} finally {
			\iikiti\CMS\Registry\SiteRegistry::popSite();
		}
	}

	public function testRejectsExcessiveTargetLocalesAndNonStringSourceLocale(): void
	{
		$site = self::createStub(\iikiti\CMS\Entity\Object\Site::class);
		$site->method('getId')->willReturn(1);
		$actor = self::createStub(User::class);
		$actor->method('getGlobalRoles')->willReturn([]);
		\iikiti\CMS\Registry\SiteRegistry::pushSite($site);
		try {
			$tooMany = [];
			for ($i = 1; $i <= BulkContentOperationService::MAX_TARGET_LOCALES + 1; ++$i) {
				$tooMany[] = 'en-x-'.$i;
			}
			try {
				$this->buildService()->execute(
					BulkContentAction::CreateTranslationJobs,
					[['objectType' => 'page', 'objectId' => 10]],
					['targetLocales' => $tooMany],
					$actor,
				);
				self::fail('Expected BadRequestHttpException for >25 targetLocales.');
			} catch (BadRequestHttpException) {
				$this->addToAssertionCount(1);
			}

			$this->expectException(BadRequestHttpException::class);
			$this->buildService()->execute(
				BulkContentAction::CreateTranslationJobs,
				[['objectType' => 'page', 'objectId' => 10]],
				['targetLocales' => ['fr-CA'], 'sourceLocale' => ['not-a-string']],
				$actor,
			);
		} finally {
			\iikiti\CMS\Registry\SiteRegistry::popSite();
		}
	}

	public function testRejectsLooseNonIntegerObjectId(): void
	{
		$this->expectException(BadRequestHttpException::class);
		$this->buildService()->execute(
			BulkContentAction::Publish,
			[['objectType' => 'page', 'objectId' => '12abc']],
			[],
			new User(),
		);
	}

	private function buildService(?EntityManagerInterface $em = null): BulkContentOperationService
	{
		$em ??= self::createStub(EntityManagerInterface::class);
		$types = new ContentPublishingTypeRegistry([new CoreContentPublishingTypeProvider()]);
		$permChecker = self::createStub(\iikiti\CMS\Security\PermissionChecker::class);
		$roleHierarchy = new \Symfony\Component\Security\Core\Role\RoleHierarchy([]);
		$siteAccess = new \iikiti\CMS\Service\DigitalAssetAccessPolicy(
			self::createStub(\iikiti\CMS\Repository\Object\SiteRepository::class),
			$roleHierarchy,
		);
		$accessPolicy = new WorkflowAccessPolicy($siteAccess, $roleHierarchy);

		$subjectResolver = new ContentWorkflowSubjectResolver(
			$em,
			$types,
			new RevisionTargetRegistry([]),
			$accessPolicy,
			$permChecker,
		);

		$publishingManager = new ContentPublishingManager(
			$em,
			$subjectResolver,
			self::createStub(ContentPublishingStateRepository::class),
			new \ReflectionClass(ContentPublishingStateSynchronizer::class)->newInstanceWithoutConstructor(),
			new \ReflectionClass(ContentWorkflowPolicyResolver::class)->newInstanceWithoutConstructor(),
			new \ReflectionClass(WorkflowInstanceManager::class)->newInstanceWithoutConstructor(),
			new \ReflectionClass(WorkflowFormValidator::class)->newInstanceWithoutConstructor(),
			$accessPolicy,
			$types,
		);

		return new BulkContentOperationService(
			$em,
			self::createStub(ManagerRegistry::class),
			$publishingManager,
			$types,
			$accessPolicy,
			new BulkOperationContext(),
		);
	}
}
