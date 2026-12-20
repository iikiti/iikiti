<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Fonts;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\Fonts\Controller\Api\Admin\FontsAdminController;
use iikiti\Extension\Fonts\Entity\FontFamily;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;
use iikiti\Extension\Fonts\Service\FontMetadataInspector;
use iikiti\Extension\Fonts\Service\FontUploadValidator;
use iikiti\Extension\Fonts\Service\Woff2Subsetter;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final class FontsAdminControllerTest extends TestCase
{
	private bool $pushedSite = false;

	protected function tearDown(): void
	{
		if ($this->pushedSite) {
			SiteRegistry::popSite();
			$this->pushedSite = false;
		}
	}

	private function setEntityId(object $entity, int $id): void
	{
		$ref = new \ReflectionProperty($entity, 'id');
		$ref->setValue($entity, $id);
	}

	public function testRejectsCrossSiteDeleteForNonAdminEditor(): void
	{
		$siteA = new Site();
		$this->setEntityId($siteA, 1);
		SiteRegistry::pushSite($siteA);
		$this->pushedSite = true;

		$familyB = new FontFamily();
		$this->setEntityId($familyB, 42);
		$familyB->setScopeType(FontFamily::SCOPE_SITE);
		$familyB->setScopeId(2);
		$familyB->setFamilyName('Secret Font');

		$repo = $this->createStub(FontFamilyRepository::class);
		$repo->method('find')->willReturn($familyB);

		$user = new User();
		$this->setEntityId($user, 99);
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$controller = new FontsAdminController(
			$repo,
			$this->createStub(EntityManagerInterface::class),
			new FontUploadValidator(),
			new FontMetadataInspector(pyftsubsetBin: ''),
			new Woff2Subsetter($this->createStub(AssetStorageInterface::class), pyftsubsetBin: ''),
			$this->createStub(AssetStorageInterface::class),
			$this->createStub(AuditRecorder::class),
			$security,
			null,
		);

		$this->expectException(AccessDeniedHttpException::class);
		$controller->delete(42);
	}

	public function testIndexSetsNoStoreAndHidesOtherSiteFonts(): void
	{
		$siteA = new Site();
		$this->setEntityId($siteA, 1);
		SiteRegistry::pushSite($siteA);
		$this->pushedSite = true;

		$familyA = new FontFamily();
		$this->setEntityId($familyA, 1);
		$familyA->setScopeType(FontFamily::SCOPE_SITE);
		$familyA->setScopeId(1);
		$familyA->setFamilyName('SiteA Sans');

		$familyB = new FontFamily();
		$this->setEntityId($familyB, 2);
		$familyB->setScopeType(FontFamily::SCOPE_SITE);
		$familyB->setScopeId(2);
		$familyB->setFamilyName('SiteB Sans');

		$repo = $this->createStub(FontFamilyRepository::class);
		$repo->method('findAllFamilies')->willReturn([$familyA, $familyB]);

		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn(new User());

		$controller = new FontsAdminController(
			$repo,
			$this->createStub(EntityManagerInterface::class),
			new FontUploadValidator(),
			new FontMetadataInspector(pyftsubsetBin: ''),
			new Woff2Subsetter($this->createStub(AssetStorageInterface::class), pyftsubsetBin: ''),
			$this->createStub(AssetStorageInterface::class),
			$this->createStub(AuditRecorder::class),
			$security,
			null,
		);

		$siteRef = new \ReflectionProperty(SiteRegistry::class, 'initialized');
		$prevInit = $siteRef->getValue();
		$siteRef->setValue(null, true);
		try {
			$resp = $controller->index();
		} finally {
			$siteRef->setValue(null, $prevInit);
		}
		self::assertStringContainsString('no-store', (string) $resp->headers->get('Cache-Control'));
		$data = json_decode((string) $resp->getContent(), true);
		self::assertIsArray($data);
		self::assertCount(1, $data['families']);
		self::assertSame('SiteA Sans', $data['families'][0]['familyName']);
	}

	public function testDeleteSkipsSharedStorageKeysReferencedByAnotherFamily(): void
	{
		$sharedKey = 'aa/'.str_repeat('a', 64).'.woff2';
		$uniqueKey = 'bb/'.str_repeat('b', 64).'.woff2';

		$family = new FontFamily();
		$this->setEntityId($family, 10);
		$family->setScopeType(FontFamily::SCOPE_GLOBAL);
		$family->setScopeId(0);
		$family->setFamilyName('Shared');
		$family->setVariants([
			['id' => 'v1', 'fullStorageKey' => $sharedKey, 'subsets' => [['storageKey' => $uniqueKey]], 'pageSubsets' => []],
		]);

		$repo = $this->createStub(FontFamilyRepository::class);
		$repo->method('find')->willReturn($family);
		$repo->method('collectReferencedStorageKeys')->willReturn([$sharedKey => true]);

		$deleted = [];
		$storage = $this->createStub(AssetStorageInterface::class);
		$storage->method('exists')->willReturn(true);
		$storage->method('delete')->willReturnCallback(static function (string $key) use (&$deleted): void {
			$deleted[] = $key;
		});

		$adminUser = new User();
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($adminUser);
		$roleHierarchy = $this->createStub(RoleHierarchyInterface::class);
		$roleHierarchy->method('getReachableRoleNames')->willReturn(['ROLE_SUPER_ADMIN']);
		$policy = new SiteAccessPolicy($this->createStub(SiteRepository::class), $roleHierarchy);

		$controller = new FontsAdminController(
			$repo,
			$this->createStub(EntityManagerInterface::class),
			new FontUploadValidator(),
			new FontMetadataInspector(pyftsubsetBin: ''),
			new Woff2Subsetter($storage, pyftsubsetBin: ''),
			$storage,
			$this->createStub(AuditRecorder::class),
			$security,
			$policy,
		);

		$controller->delete(10);
		self::assertSame([$uniqueKey], $deleted);
	}
}
