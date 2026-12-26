<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\WebPush;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsValidator;
use iikiti\Extension\WebPush\ServiceWorker\WebPushServiceWorkerContributor;
use iikiti\Extension\WebPush\Settings\WebPushSettingsSchemaProvider;
use PHPUnit\Framework\TestCase;

final class WebPushServiceWorkerContributorTest extends TestCase
{
	public function testSupportsDependsOnlyOnPluginActivation(): void
	{
		$manifest = PluginManifest::fromArray([
			'name' => 'iikiti Web Push',
			'slug' => 'iikiti-web-push',
			'namespace' => 'iikiti\\Extension\\WebPush',
			'bundle_class' => 'iikiti\\Extension\\WebPush\\WebPushBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'activation_mode' => 'opt_in',
			'scope' => 'site',
			'primary_category' => 'communications.push',
		]);

		$registry = new PluginRegistry();
		$registry->add($manifest);

		$activeSite = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($activeSite, '42');
		$config = new \iikiti\CMS\Service\Configuration([]);
		$config->enablePlugin('iikiti-web-push', false);
		$activeSite->setConfiguration($config);

		$inactiveSite = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($inactiveSite, '43');

		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class));
		$contributor = new WebPushServiceWorkerContributor($checker);

		self::assertFalse($contributor->supports($inactiveSite));
		self::assertTrue($contributor->supports($activeSite));
	}

	public function testFragmentContainsPushHandlersWithoutFetchOrLifecycleCalls(): void
	{
		$checker = new PluginActivationChecker(new PluginRegistry(), self::createStub(SiteRegistry::class));
		$contributor = new WebPushServiceWorkerContributor($checker);
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, '1');

		$fragment = $contributor->contribute($site);
		self::assertFalse($fragment->needsFetchHandler);
		self::assertStringContainsString("addEventListener('push'", $fragment->script);
		self::assertStringContainsString("addEventListener('notificationclick'", $fragment->script);
		self::assertStringContainsString("addEventListener('pushsubscriptionchange'", $fragment->script);
		self::assertStringNotContainsString('skipWaiting', $fragment->script);
		self::assertStringNotContainsString('clients.claim', $fragment->script);
	}

	public function testSettingsSchemaUsesValidFieldTypesForSettingsValidator(): void
	{
		$provider = new WebPushSettingsSchemaProvider();
		$schemas = iterator_to_array($provider->getSettingsSchemas());
		self::assertCount(1, $schemas);
		$schema = $schemas[0];

		self::assertSame('iikiti-web-push', $schema->pluginSlug);

		$validator = new SettingsValidator();
		$result = $validator->validateAndNormalize($schema, SettingsScope::Site, 1, [
			'enabled' => true,
			'promptDelaySeconds' => 10,
			'retentionDays' => 30,
		], []);

		self::assertSame([], $result['errors']);
		self::assertTrue($result['values']['enabled']);
		self::assertSame(10, $result['values']['promptDelaySeconds']);
		self::assertSame(30, $result['values']['retentionDays']);
	}
}
