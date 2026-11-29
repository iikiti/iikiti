<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\Lifecycle\PluginLifecycleHandler;
use iikiti\CMS\Plugin\PluginActionMatcher;
use iikiti\CMS\Plugin\PluginContainerRebuilder;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Query\DatabasePlatform\DatabasePlatformRegistry;
use iikiti\CMS\Query\DatabasePlatform\PostgreSQL\PostgreSQLPlatformStrategy;
use iikiti\CMS\Query\QueryBuilderFactory;
use iikiti\CMS\Service\Configuration;
use PHPUnit\Framework\TestCase;

final class PluginManagerApplicationScopeTest extends TestCase
{
	public function testActivateAndDisableForAllSitesPersistsApplicationScope(): void
	{
		$manifest = new PluginManifest(
			'Semantic Search',
			'iikiti-semantic-search',
			'iikiti\\Extension\\SemanticSearch',
			'iikiti\\Extension\\SemanticSearch\\SemanticSearchBundle',
			'1.0.0',
			'>=1.0.0',
			activationMode: PluginManifest::ACTIVATION_OPT_IN,
			scope: PluginManifest::SCOPE_APPLICATION,
		);

		$application = new Application();
		$application->setConfiguration(new Configuration([]));

		$site = new Site();
		$siteId = new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id');
		$siteId->setValue($site, 1);
		$site->setConfiguration(new Configuration([]));

		$siteQuery = $this->createStub(Query::class);
		$siteQuery->method('setParameters')->willReturnSelf();
		$siteQuery->method('setFirstResult')->willReturnSelf();
		$siteQuery->method('setMaxResults')->willReturnSelf();
		$siteQuery->method('getResult')->willReturn([$site]);

		$appQuery = $this->createStub(Query::class);
		$appQuery->method('setParameters')->willReturnSelf();
		$appQuery->method('setFirstResult')->willReturnSelf();
		$appQuery->method('setMaxResults')->willReturnSelf();
		$appQuery->method('getResult')->willReturn([$application]);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('find')->willReturn($site);
		$em->method('createQuery')->willReturnCallback(static function (string $dql) use ($siteQuery, $appQuery): Query {
			return str_contains($dql, Application::class) ? $appQuery : $siteQuery;
		});

		$loader = $this->createStub(PluginLoader::class);
		$loader->method('discoverBundled')->willReturn([[
			'manifest' => $manifest,
			'path' => '/tmp/iikiti-semantic-search',
			'installInfo' => null,
		]]);
		$loader->method('getInstalledPath')->willReturn('/tmp/nonexistent-installed');

		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$factory = new QueryBuilderFactory(
			$connection,
			new DatabasePlatformRegistry([new PostgreSQLPlatformStrategy()], PostgreSQLPlatformStrategy::NAME),
			true,
		);

		$manager = new PluginManager(
			$loader,
			$this->createStub(PluginValidator::class),
			new PluginRegistry(),
			new PluginActionMatcher(),
			$this->createStub(PluginLifecycleHandler::class),
			$this->createStub(PluginContainerRebuilder::class),
			$factory,
			$em,
			'test',
		);

		$activated = $manager->activateForAllSites('iikiti-semantic-search');
		self::assertSame(1, $activated);
		self::assertContains('iikiti-semantic-search', $application->getConfiguration()->getActivePlugins());

		$disabled = $manager->disableForSites('iikiti-semantic-search', ['1']);
		self::assertSame(1, $disabled);
		self::assertNotContains('iikiti-semantic-search', $application->getConfiguration()->getActivePlugins());

		$reActivated = $manager->activateForSites('iikiti-semantic-search', ['1']);
		self::assertSame(1, $reActivated);
		self::assertContains('iikiti-semantic-search', $application->getConfiguration()->getActivePlugins());

		$disabledAll = $manager->disableForAllSites('iikiti-semantic-search');
		self::assertSame(1, $disabledAll);
		self::assertNotContains('iikiti-semantic-search', $application->getConfiguration()->getActivePlugins());
	}

	public function testActivateForSingleSiteDoesNotEnableBothScopedPluginAtApplicationLevel(): void
	{
		$manifest = new PluginManifest(
			'Both Scoped Plugin',
			'both-plugin',
			'App\\BothPlugin',
			'App\\BothPlugin\\Bundle',
			'1.0.0',
			'>=1.0.0',
			activationMode: PluginManifest::ACTIVATION_OPT_IN,
			scope: PluginManifest::SCOPE_BOTH,
		);

		$application = new Application();
		$application->setConfiguration(new Configuration([]));

		$site = new Site();
		$siteId = new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id');
		$siteId->setValue($site, 1);
		$site->setConfiguration(new Configuration([]));

		$siteQuery = $this->createStub(Query::class);
		$siteQuery->method('setParameters')->willReturnSelf();
		$siteQuery->method('setFirstResult')->willReturnSelf();
		$siteQuery->method('setMaxResults')->willReturnSelf();
		$siteQuery->method('getResult')->willReturn([$site]);

		$appQuery = $this->createStub(Query::class);
		$appQuery->method('setParameters')->willReturnSelf();
		$appQuery->method('setFirstResult')->willReturnSelf();
		$appQuery->method('setMaxResults')->willReturnSelf();
		$appQuery->method('getResult')->willReturn([$application]);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('find')->willReturn($site);
		$em->method('createQuery')->willReturnCallback(static function (string $dql) use ($siteQuery, $appQuery): Query {
			return str_contains($dql, Application::class) ? $appQuery : $siteQuery;
		});

		$loader = $this->createStub(PluginLoader::class);
		$loader->method('discoverBundled')->willReturn([[
			'manifest' => $manifest,
			'path' => '/tmp/both-plugin',
			'installInfo' => null,
		]]);
		$loader->method('getInstalledPath')->willReturn('/tmp/nonexistent-installed');

		$connection = $this->createStub(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$factory = new QueryBuilderFactory(
			$connection,
			new DatabasePlatformRegistry([new PostgreSQLPlatformStrategy()], PostgreSQLPlatformStrategy::NAME),
			true,
		);

		$manager = new PluginManager(
			$loader,
			$this->createStub(PluginValidator::class),
			new PluginRegistry(),
			new PluginActionMatcher(),
			$this->createStub(PluginLifecycleHandler::class),
			$this->createStub(PluginContainerRebuilder::class),
			$factory,
			$em,
			'test',
		);

		$count = $manager->activateForSites('both-plugin', ['1']);
		self::assertSame(1, $count);
		self::assertContains('both-plugin', $site->getConfiguration()->getActivePlugins());
		self::assertNotContains('both-plugin', $application->getConfiguration()->getActivePlugins());
	}
}
