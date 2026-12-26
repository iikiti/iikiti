<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\DigitalAsset\ImageEdit;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditManager;
use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRecipe;
use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRecipeValidator;
use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRenderer;
use iikiti\CMS\DigitalAsset\Publish\DigitalAssetDeliveryGuardInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Service\DigitalAssetManager;
use iikiti\CMS\StateMachine\AssetProcessingStateMachine;
use iikiti\CMS\Storage\AssetStorageInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class ImageEditManagerTest extends TestCase
{
	public function testSaveDerivedVariantBlocksWhenSourceDeliveryGuardDenies(): void
	{
		$asset = new UploadedDigitalAsset('Quarantined', 'image/png', str_repeat('a', 64));
		$asset->setStorageKey('aa/'.str_repeat('1', 64).'.png');
		$asset->setChecksum(str_repeat('b', 64));
		$user = $this->globalAdmin();

		$guard = new class implements DigitalAssetDeliveryGuardInterface {
			public function assertCanDeliver(AbstractDigitalAsset $asset, ?string $checksum = null, ?int $versionNumber = null, ?User $actor = null): void
			{
				throw new AccessDeniedHttpException('Asset is quarantined.');
			}
		};

		$manager = $this->createManager($this->createStub(DigitalAssetVariantRepository::class), [$guard]);

		$this->expectException(AccessDeniedHttpException::class);
		$this->expectExceptionMessage('quarantined');
		$manager->saveDerivedVariant($asset, 'edit_crop', 'Crop', new ImageEditRecipe(), $user);
	}

	public function testSaveDerivedVariantRejectsOverlongLabelAndSvgSource(): void
	{
		$asset = new UploadedDigitalAsset('Photo', 'image/png', str_repeat('a', 64));
		$asset->setStorageKey('aa/'.str_repeat('1', 64).'.png');
		$manager = $this->createManager($this->createStub(DigitalAssetVariantRepository::class), []);

		try {
			$manager->saveDerivedVariant($asset, 'edit_crop', str_repeat('a', 121), new ImageEditRecipe(), $this->globalAdmin());
			self::fail('Expected InvalidArgumentException for label > 120 chars.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('120', $e->getMessage());
		}

		$svgAsset = new UploadedDigitalAsset('Vector', 'image/svg+xml', str_repeat('c', 64));
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('raster image');
		$manager->saveDerivedVariant($svgAsset, 'edit_crop', 'Crop', new ImageEditRecipe(), $this->globalAdmin());
	}

	public function testSaveAsNewAssetBlocksExpiredMakePrivateSource(): void
	{
		$asset = new UploadedDigitalAsset('Expired', 'image/png', str_repeat('a', 64));
		$asset->setStorageKey('aa/'.str_repeat('1', 64).'.png');
		$asset->setExpiresAt(new \DateTimeImmutable('-1 hour'));
		$asset->setExpiryAction(AbstractDigitalAsset::EXPIRY_ACTION_MAKE_PRIVATE);

		$manager = $this->createManager($this->createStub(DigitalAssetVariantRepository::class), []);

		$this->expectException(AccessDeniedHttpException::class);
		$this->expectExceptionMessage('expired');
		$manager->saveAsNewAsset($asset, 'Copy', new ImageEditRecipe(), $this->globalAdmin());
	}

	public function testDeleteDerivedVariantRefusesSystemVariant(): void
	{
		$asset = new UploadedDigitalAsset('Photo', 'image/png', str_repeat('a', 64));
		$user = $this->globalAdmin();

		$systemVariant = new DigitalAssetVariant($asset, 'edit_legacy', 'aa/key.png', 'image/png', 100);
		$systemVariant->setIsCustomEdit(false);

		$variantRepo = $this->createStub(DigitalAssetVariantRepository::class);
		$variantRepo->method('findByAssetAndKey')->willReturn($systemVariant);

		$manager = $this->createManager($variantRepo, []);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('not a custom edit');
		$manager->deleteDerivedVariant($asset, 'edit_legacy', $user);
	}

	public function testDeleteDerivedVariantRemovesBlobAndDispatchesEvent(): void
	{
		$asset = new UploadedDigitalAsset('Photo', 'image/png', str_repeat('a', 64));
		$variant = new DigitalAssetVariant($asset, 'edit_crop', 'aa/crop.png', 'image/png', 100);
		$variant->setIsCustomEdit(true);

		$variantRepo = $this->createStub(DigitalAssetVariantRepository::class);
		$variantRepo->method('findByAssetAndKey')->willReturn($variant);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::once())->method('remove')->with($variant);
		$em->expects(self::once())->method('flush');

		$storage = $this->createMock(AssetStorageInterface::class);
		$storage->expects(self::once())->method('delete')->with('aa/crop.png');

		$dispatcher = $this->createMock(EventDispatcherInterface::class);
		$dispatcher->expects(self::once())->method('dispatch')->with(self::anything(), DigitalAssetEvents::VARIANT_EDITED);

		$manager = $this->createManager($variantRepo, [], $em, $storage, $dispatcher);
		$manager->deleteDerivedVariant($asset, 'edit_crop', $this->globalAdmin());
	}

	private function globalAdmin(): User
	{
		$user = new User();
		$user->setProperties(new ArrayCollection());
		$user->setProperty('roles', [0 => ['ROLE_SUPER_ADMIN']]);

		return $user;
	}

	/**
	 * @param list<DigitalAssetDeliveryGuardInterface> $deliveryGuards
	 */
	private function createManager(
		DigitalAssetVariantRepository $variantRepo,
		array $deliveryGuards,
		?EntityManagerInterface $em = null,
		?AssetStorageInterface $storage = null,
		?EventDispatcherInterface $dispatcher = null,
		?DigitalAssetRepository $assetRepo = null,
	): ImageEditManager {
		$entityManager = $em ?? $this->createStub(EntityManagerInterface::class);
		$siteRepo = $this->createStub(SiteRepository::class);
		$assetStorage = $storage ?? $this->createStub(AssetStorageInterface::class);
		$bus = $this->createStub(MessageBusInterface::class);
		$eventDispatcher = $dispatcher ?? $this->createStub(EventDispatcherInterface::class);

		$accessPolicy = new DigitalAssetAccessPolicy($siteRepo, new RoleHierarchy([]));
		$assetManager = new DigitalAssetManager(
			$entityManager,
			$variantRepo,
			$siteRepo,
			$this->createStub(SiteRegistry::class),
			$accessPolicy,
			$assetStorage,
			$bus,
			$eventDispatcher,
			new AssetProcessingStateMachine($this->createStub(WorkflowInterface::class)),
		);

		return new ImageEditManager(
			$entityManager,
			$assetRepo ?? $this->createStub(DigitalAssetRepository::class),
			$variantRepo,
			$accessPolicy,
			$assetStorage,
			new ImageEditRenderer(),
			new ImageEditRecipeValidator(),
			$assetManager,
			$eventDispatcher,
			deliveryGuards: $deliveryGuards,
		);
	}
}
