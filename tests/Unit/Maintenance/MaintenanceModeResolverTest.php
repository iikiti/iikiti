<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Maintenance;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Maintenance\Mode\MaintenanceMode;
use iikiti\CMS\Maintenance\Mode\MaintenanceModeResolver;
use iikiti\CMS\Maintenance\Mode\MaintenancePolicy;
use iikiti\CMS\Maintenance\Mode\MaintenanceStateStore;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

final class MaintenanceModeResolverTest extends TestCase
{
	protected function tearDown(): void
	{
		while (SiteRegistry::hasCurrent()) {
			SiteRegistry::popSite();
		}
	}

	public function testSiteMaintenanceCannotBypassGlobalReadOnlyFreeze(): void
	{
		$site = $this->makeSite(1, [
			'mode' => 'maintenance',
			'allowlistedCidrs' => ['192.0.2.10/32'],
			'bypassAdmins' => true,
		]);
		$app = $this->makeApp([
			'mode' => 'read_only',
			'allowlistedCidrs' => [],
			'bypassAdmins' => false,
		]);
		SiteRegistry::pushSite($site);

		$resolver = $this->makeResolver($app, $site, null, isGlobalAdmin: false, canManageSite: false);

		// Mutating request from site-allowlisted IP must STILL be blocked by global read_only!
		$postReq = Request::create('/api/pages', 'POST', [], [], [], ['REMOTE_ADDR' => '192.0.2.10']);
		$decision = $resolver->evaluate($postReq);
		self::assertTrue($decision->blocked);
		self::assertSame('global', $decision->scope);
		self::assertSame(MaintenanceMode::ReadOnly, $decision->mode);

		// Safe GET from site-allowlisted IP passes both global read_only (safe method) and site maintenance (allowlisted IP).
		$getReq = Request::create('/about', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.10']);
		self::assertFalse($resolver->evaluate($getReq)->blocked);
	}

	public function testSiteScopedAdminCannotBypassGlobalMaintenance(): void
	{
		$site = $this->makeSite(1, null);
		$app = $this->makeApp(['mode' => 'maintenance', 'bypassAdmins' => true]);
		SiteRegistry::pushSite($site);

		$user = new User();
		$resolver = $this->makeResolver($app, $site, $user, isGlobalAdmin: false, canManageSite: true);

		$decision = $resolver->evaluate(Request::create('/about', 'GET'));
		self::assertTrue($decision->blocked);
		self::assertSame('global', $decision->scope);
	}

	public function testGlobalAdminBypassesGlobalMaintenanceAndSiteManagerBypassesSiteMaintenance(): void
	{
		$site = $this->makeSite(1, ['mode' => 'maintenance', 'bypassAdmins' => true]);
		$app = $this->makeApp(['mode' => 'normal']);
		SiteRegistry::pushSite($site);

		$user = new User();
		$siteManagerResolver = $this->makeResolver($app, $site, $user, isGlobalAdmin: false, canManageSite: true);
		self::assertFalse($siteManagerResolver->evaluate(Request::create('/about', 'GET'))->blocked);

		$globalApp = $this->makeApp(['mode' => 'maintenance', 'bypassAdmins' => true]);
		$globalAdminResolver = $this->makeResolver($globalApp, $site, $user, isGlobalAdmin: true, canManageSite: true);
		self::assertFalse($globalAdminResolver->evaluate(Request::create('/about', 'GET'))->blocked);
	}

	public function testAntiLockoutAndNarrowedInternalExemptions(): void
	{
		$app = $this->makeApp(['mode' => 'maintenance', 'bypassAdmins' => false]);
		$resolver = $this->makeResolver($app, null, null, isGlobalAdmin: false, canManageSite: false);

		self::assertTrue($resolver->isAlwaysExemptPath('/healthz'));
		self::assertTrue($resolver->isAlwaysExemptPath('/readyz'));
		self::assertTrue($resolver->isAlwaysExemptPath('/login'));
		self::assertTrue($resolver->isAlwaysExemptPath('/admin'));
		self::assertTrue($resolver->isAlwaysExemptPath('/admin/ops'));
		self::assertTrue($resolver->isAlwaysExemptPath('/api/admin/ops/maintenance/global'));
		self::assertTrue($resolver->isAlwaysExemptPath('/api/internal/response-headers/resolve'));
		self::assertTrue($resolver->isAlwaysExemptPath('/api/internal/firewall/resolve'));
		// Mutating internal worker endpoints must NOT be exempt!
		self::assertFalse($resolver->isAlwaysExemptPath('/api/internal/scheduler/run-due'));
		self::assertFalse($resolver->isAlwaysExemptPath('/api/internal/background-queue/run'));
	}

	/**
	 * @param array<string,mixed>|null $maintenance
	 */
	private function makeSite(int $id, ?array $maintenance): Site
	{
		$site = new Site();
		new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id')->setValue($site, $id);
		if (null !== $maintenance) {
			$config = $site->getConfiguration();
			$config->set(MaintenanceStateStore::CONFIG_KEY, $maintenance);
			$site->setConfiguration($config);
		}

		return $site;
	}

	/**
	 * @param array<string,mixed>|null $maintenance
	 */
	private function makeApp(?array $maintenance): Application
	{
		$app = new Application();
		new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id')->setValue($app, 1);
		if (null !== $maintenance) {
			$config = $app->getConfiguration();
			$config->set(MaintenanceStateStore::CONFIG_KEY, $maintenance);
			$app->setConfiguration($config);
		}

		return $app;
	}

	private function makeResolver(Application $app, ?Site $site, ?User $user, bool $isGlobalAdmin, bool $canManageSite): MaintenanceModeResolver
	{
		$em = self::createStub(EntityManagerInterface::class);
		$apps = self::createStub(ApplicationRepository::class);
		$apps->method('findFirstWithProperties')->willReturn($app);
		$sites = self::createStub(SiteRepository::class);
		$sites->method('getApplicationBySite')->willReturn($app);

		$store = new MaintenanceStateStore($em, $apps, $sites, 0, 'prod');

		$effectiveUser = $user;
		if (null !== $user) {
			$effectiveUser = self::createStub(User::class);
			$effectiveUser->method('getGlobalRoles')->willReturn($isGlobalAdmin ? [\iikiti\CMS\Enum\UserRoleEnum::from('ROLE_SUPER_ADMIN')] : []);
			$effectiveUser->method('getRegistrationRoles')->willReturn($canManageSite ? [\iikiti\CMS\Enum\UserRoleEnum::from('ROLE_ADMIN')] : []);
		}

		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($effectiveUser);

		$roleHierarchy = new \Symfony\Component\Security\Core\Role\RoleHierarchy([
			'ROLE_SUPER_ADMIN' => ['ROLE_ADMIN'],
			'ROLE_ADMIN' => ['ROLE_SITE_MANAGER'],
		]);
		$policy = new SiteAccessPolicy($sites, $roleHierarchy);

		return new MaintenanceModeResolver($store, $security, $policy, 'prod');
	}
}
