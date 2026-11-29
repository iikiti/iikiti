<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Controller\Api\Editor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Controller\Api\Editor\EditorAssetController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\DigitalAssetTag;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetTagRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Service\DigitalAssetManager;
use iikiti\CMS\Service\DigitalAssetSerializer;
use iikiti\CMS\StateMachine\AssetProcessingStateMachine;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\CMS\Tests\Support\StateMachineFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class EditorAssetControllerTest extends TestCase
{
	protected function tearDown(): void
	{
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);

		parent::tearDown();
	}

	public function testIndexForbidsUnauthenticatedOrUnauthorizedUsers(): void
	{
		$this->pushCurrentSite(10);
		$assets = $this->createStub(DigitalAssetRepository::class);
		$serializer = new DigitalAssetSerializer();
		$checker = $this->permissionChecker(static fn (string $type, string $action): bool => false);

		$response = $this->controller(new User())->index(
			Request::create('/api/editor/assets', 'GET'),
			$checker,
			$assets,
			$serializer,
		);

		self::assertSame(403, $response->getStatusCode());
	}

	public function testIndexAllowsPageEditorWithoutAdminRoleAndScopesToCurrentSite(): void
	{
		$site = $this->pushCurrentSite(10);
		$asset = $this->makeAsset(55, 'Banner', 'image/jpeg', $site);

		$assets = $this->createMock(DigitalAssetRepository::class);
		$assets->expects(self::once())
			->method('findAccessibleToSiteByCriteria')
			->with(
				$site,
				self::callback(static fn ($criteria): bool => 'banner' === $criteria->query
					&& 'image' === $criteria->mimeCategory
					&& 'image/jpeg' === $criteria->mimeType
					&& null === $criteria->siteId),
			)
			->willReturn([$asset]);
		$assets->expects(self::once())
			->method('countAccessibleToSiteByCriteria')
			->with(
				$site,
				self::callback(static fn ($criteria): bool => null === $criteria->siteId),
			)
			->willReturn(1);

		$checker = $this->permissionChecker(static fn (string $type, string $action): bool => 'Page' === $type && 'write' === $action);
		$response = $this->controller(new User())->index(
			Request::create('/api/editor/assets?q=banner&mimeCategory=image&mimeType=image/jpeg&siteId=999', 'GET'),
			$checker,
			$assets,
			new DigitalAssetSerializer(),
		);

		self::assertSame(200, $response->getStatusCode());
		/** @var array<string,mixed> $body */
		$body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(1, $body['totalItems']);
		self::assertSame(1, $body['page']);
		self::assertSame(24, $body['itemsPerPage']);
		self::assertCount(1, $body['assets']);
		self::assertSame(55, $body['assets'][0]['id']);
		self::assertSame('/assets/'.str_repeat('a', 64).'/original', $body['assets'][0]['fileUrl']);
		self::assertNotNull($body['assets'][0]['thumbnailUrl']);
		self::assertNotNull($body['assets'][0]['previewUrl']);
	}

	public function testShowReturns404WhenAssetNotGrantedToCurrentSite(): void
	{
		$site = $this->pushCurrentSite(10);
		$assets = $this->createMock(DigitalAssetRepository::class);
		$assets->expects(self::once())
			->method('findAccessibleToSite')
			->with(999, $site)
			->willReturn(null);

		$checker = $this->permissionChecker(static fn (string $type, string $action): bool => 'Template' === $type && 'write' === $action);
		$response = $this->controller(new User())->show(
			999,
			Request::create('/api/editor/assets/999', 'GET'),
			$checker,
			$assets,
			new DigitalAssetSerializer(),
		);

		self::assertSame(404, $response->getStatusCode());
	}

	public function testUploadDefaultsToPublicVisibilityAndCurrentSiteGrant(): void
	{
		$site = $this->pushCurrentSite(10);
		$user = new User();
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($user, 1);

		$tmpFile = tempnam(sys_get_temp_dir(), 'iikiti_editor_upload_');
		self::assertIsString($tmpFile);
		$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
		file_put_contents($tmpFile, $png);
		try {
			$file = new UploadedFile($tmpFile, 'hero.png', 'image/png', null, true);

			$persistedAsset = null;
			$em = $this->createMock(EntityManagerInterface::class);
			$em->expects(self::atLeastOnce())->method('persist')->willReturnCallback(static function (object $entity) use (&$persistedAsset): void {
				if ($entity instanceof UploadedDigitalAsset) {
					(new \ReflectionProperty(DbObject::class, 'id'))->setValue($entity, 77);
					$persistedAsset = $entity;
				}
			});
			$em->expects(self::atLeastOnce())->method('flush');

			$storage = $this->createMock(AssetStorageInterface::class);
			$storage->expects(self::once())
				->method('storeUploadedFile')
				->with($file, 'image/png')
				->willReturn('ab/'.str_repeat('1', 64).'.png');

			$bus = $this->createMock(MessageBusInterface::class);
			$bus->expects(self::once())
				->method('dispatch')
				->willReturnCallback(static fn (object $m): Envelope => new Envelope($m));

			$tag3 = new DigitalAssetTag('Tag 3');
			(new \ReflectionProperty(DbObject::class, 'id'))->setValue($tag3, 3);
			$tag4 = new DigitalAssetTag('Tag 4');
			(new \ReflectionProperty(DbObject::class, 'id'))->setValue($tag4, 4);
			$tags = $this->createStub(DigitalAssetTagRepository::class);
			$tags->method('findByIds')->willReturn([$tag3, $tag4]);

			$siteRepo = $this->createStub(SiteRepository::class);
			$hierarchy = $this->createStub(RoleHierarchyInterface::class);
			$hierarchy->method('getReachableRoleNames')->willReturnCallback(static fn (array $roles): array => $roles);
			$dispatcher = $this->createStub(EventDispatcherInterface::class);
			$dispatcher->method('dispatch')->willReturnArgument(0);

			$manager = new DigitalAssetManager(
				$em,
				$this->createStub(DigitalAssetVariantRepository::class),
				$siteRepo,
				(new \ReflectionClass(SiteRegistry::class))->newInstanceWithoutConstructor(),
				new DigitalAssetAccessPolicy($siteRepo, $hierarchy),
				$storage,
				$bus,
				$dispatcher,
				StateMachineFactory::wire(new AssetProcessingStateMachine()),
				tags: $tags,
			);

			$checker = $this->permissionChecker(static fn (string $type, string $action): bool => 'Page' === $type && 'write' === $action);
			$request = Request::create('/api/editor/assets/upload', 'POST', ['title' => 'Hero Photo', 'tagIds' => ['3', '4']], [], ['file' => $file]);

			$response = $this->controller($user)->upload($request, $checker, $manager, new DigitalAssetSerializer());
		} finally {
			@unlink($tmpFile);
		}

		self::assertSame(201, $response->getStatusCode());
		self::assertInstanceOf(UploadedDigitalAsset::class, $persistedAsset);
		self::assertCount(2, $persistedAsset->getTags());
		/** @var array<string,mixed> $body */
		$body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(77, $body['id']);
		self::assertSame('public', $body['visibility']);
		self::assertSame([10], $body['siteIds']);
	}

	private function pushCurrentSite(int $id): Site
	{
		$site = new Site();
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($site, $id);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, true);
		SiteRegistry::pushSite($site);

		return $site;
	}

	private function makeAsset(int $id, string $title, string $mimeType, Site $site): UploadedDigitalAsset
	{
		$asset = new UploadedDigitalAsset($title, $mimeType, str_repeat('a', 64));
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($asset, $id);
		$asset->setVisibility('public');
		$asset->setAccessSites([$site]);
		$asset->setWidth(1200)->setHeight(630);

		return $asset;
	}

	/** @param callable(string,string):bool $check */
	private function permissionChecker(callable $check): PermissionChecker
	{
		$checker = $this->createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturnCallback(
			static fn (User $user, string $type, string $action): bool => $check($type, $action),
		);

		return $checker;
	}

	private function controller(User $user): EditorAssetController
	{
		$tokenStorage = $this->createStub(TokenStorageInterface::class);
		$tokenStorage->method('getToken')->willReturn(new UsernamePasswordToken($user, 'main', []));
		$container = $this->createStub(ContainerInterface::class);
		$container->method('has')->willReturnCallback(static fn (string $id): bool => 'security.token_storage' === $id);
		$container->method('get')->willReturnCallback(static fn (string $id): mixed => 'security.token_storage' === $id ? $tokenStorage : null);
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		return new EditorAssetController($security, $container);
	}
}
