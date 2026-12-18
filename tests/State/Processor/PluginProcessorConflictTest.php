<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\State\Processor;

use ApiPlatform\Metadata\Post;
use iikiti\CMS\ApiResource\PluginOperation;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Enum\EnumCase;
use iikiti\CMS\Plugin\Exception\PluginActionConflictException;
use iikiti\CMS\Plugin\PluginDownloader;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\State\Processor\PluginProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class PluginProcessorConflictTest extends TestCase
{
	public function testConflictFailureMapsToHttp409WithDetails(): void
	{
		$manifest = $this->manifest();
		$conflicts = [['site' => '4', 'plugin' => 'optimizer-b', 'action' => 'content.transform.minify.html']];
		$manager = self::createStub(PluginManager::class);
		$manager->method('getInstalled')->willReturn([
			$manifest->slug => ['manifest' => $manifest, 'path' => '', 'installInfo' => null],
		]);
		$manager->method('getActivationConflicts')->willReturn($conflicts);
		$manager->method('activateForAllSites')->willThrowException(new PluginActionConflictException('Plugin action conflicts prevent activation.', $conflicts));
		$processor = $this->processor($manager, self::createStub(AuditRecorder::class));

		try {
			$processor->process(new PluginOperation(slug: $manifest->slug), new Post(name: 'admin_plugin_enable'));
			self::fail('Expected the API processor to reject the activation.');
		} catch (ConflictHttpException $exception) {
			self::assertSame(409, $exception->getStatusCode());
			self::assertSame(json_encode($conflicts, JSON_THROW_ON_ERROR), $exception->getHeaders()['X-Plugin-Action-Conflicts']);
			self::assertInstanceOf(PluginActionConflictException::class, $exception->getPrevious());
			self::assertSame($conflicts, $exception->getPrevious()->getConflicts());
		}
	}

	public function testForcedConflictOverrideIsAudited(): void
	{
		$manifest = $this->manifest();
		$conflicts = [['site' => '4', 'plugin' => 'optimizer-b', 'action' => 'content.transform.minify.html']];
		$manager = $this->createMock(PluginManager::class);
		$manager->method('getInstalled')->willReturn([
			$manifest->slug => ['manifest' => $manifest, 'path' => '', 'installInfo' => null],
		]);
		$manager->method('getActivationConflicts')->willReturn($conflicts);
		$manager->expects(self::once())->method('activateForAllSites')->with($manifest->slug, true)->willReturn(1);
		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::once())->method('record')->with(
			self::stringContains('despite declared action conflicts'),
			'enabled_plugin',
			'Plugin',
			null,
			null,
			null,
			['plugin' => $manifest->slug, 'conflicts' => $conflicts],
		);
		$processor = $this->processor($manager, $audit);

		$operation = new PluginOperation(slug: $manifest->slug, forceConflicts: true);
		$result = $processor->process($operation, new Post(name: 'admin_plugin_enable'));

		self::assertTrue($result->success);
	}

	public function testPrimaryCategoryConflictReturnsHttp409EvenWithForceConflicts(): void
	{
		$manifest = $this->manifest();
		$manager = $this->createStub(PluginManager::class);
		$manager->method('getInstalled')->willReturn([$manifest->slug => ['manifest' => $manifest, 'path' => '/tmp/opt', 'installInfo' => null]]);
		$manager->method('getActivationConflicts')->willReturn([]);
		$manager->method('activateForAllSites')->willThrowException(
			new \iikiti\CMS\Plugin\Exception\PluginPrimaryCategoryConflictException(
				candidateSlug: $manifest->slug,
				primaryCategory: 'seo',
				conflictingPluginSlug: 'iikiti-content-optimization',
				conflictingPluginName: 'Content Optimization',
			),
		);
		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::never())->method('record');
		$processor = $this->processor($manager, $audit);

		try {
			$processor->process(new PluginOperation(slug: $manifest->slug, forceConflicts: true), new Post(name: 'admin_plugin_enable'));
			self::fail('Expected ConflictHttpException to be thrown.');
		} catch (ConflictHttpException $exception) {
			self::assertSame(409, $exception->getStatusCode());
			$headers = $exception->getHeaders();
			self::assertArrayHasKey('X-Plugin-Primary-Category-Conflict', $headers);
			$decoded = json_decode((string) $headers['X-Plugin-Primary-Category-Conflict'], true, 512, JSON_THROW_ON_ERROR);
			self::assertSame('seo', $decoded['category']);
			self::assertSame('seo', $decoded['primaryCategory']);
			self::assertSame('iikiti-content-optimization', $decoded['plugin']);
		}
	}

	private function processor(PluginManager $manager, AuditRecorder $audit): PluginProcessor
	{
		$admin = self::createStub(User::class);
		$admin->method('getGlobalRoles')->willReturn([new EnumCase('SUPER_ADMIN', 'ROLE_SUPER_ADMIN')]);
		$decision = new \Symfony\Component\Security\Core\Authorization\AccessDecision();
		$decision->isGranted = true;
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($admin);
		$security->method('getAccessDecision')->willReturn($decision);
		$policy = new SiteAccessPolicy(
			self::createStub(SiteRepository::class),
			new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]),
		);

		return new PluginProcessor(
			$manager,
			self::createStub(PluginDownloader::class),
			self::createStub(PluginValidator::class),
			self::createStub(PluginLoader::class),
			$audit,
			new \iikiti\CMS\Security\SudoModeGuard($security),
			$security,
			$policy,
		);
	}

	private function manifest(): PluginManifest
	{
		return new PluginManifest('Optimizer A', 'optimizer-a', 'Acme\\Optimizer', 'Acme\\Optimizer\\Bundle', '1.0.0', '^1.0');
	}
}
