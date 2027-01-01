<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ControlPlane;

use iikiti\CMS\ControlPlane\Settings\SiteSettingsProjectionBuilder;
use iikiti\CMS\Settings\Schema\RuntimeVisibility;
use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsSchemaRegistry;
use iikiti\CMS\Settings\SettingsSecretFilter;
use PHPUnit\Framework\TestCase;

final class SiteSettingsProjectionBuilderTest extends TestCase
{
	public function testFailClosedFilteringAndSealedSiteScopedSecrets(): void
	{
		$privateSchema = new SettingsSchema(
			namespace: 'core.private',
			label: 'Private',
			scopes: [SettingsScope::Application],
			fields: [new SettingsField(key: 'secret_note', type: 'string', label: 'Secret Note', default: 'default')],
			runtimeVisibility: RuntimeVisibility::None,
		);

		$sharedSchema = new SettingsSchema(
			namespace: 'core.shared',
			label: 'Shared',
			scopes: [SettingsScope::Application],
			fields: [
				new SettingsField(key: 'brand_name', type: 'string', label: 'Brand', default: 'iikiti'),
				new SettingsField(key: 'api_key', type: 'secret', label: 'API Key', default: '', sensitive: true),
			],
			runtimeVisibility: RuntimeVisibility::SharedReadOnly,
		);

		$secretSchema = new SettingsSchema(
			namespace: 'core.site_secret',
			label: 'Site Secret',
			scopes: [SettingsScope::Application],
			fields: [
				new SettingsField(key: 'token', type: 'secret', label: 'Token', default: '', sensitive: true),
			],
			runtimeVisibility: RuntimeVisibility::SiteScopedSecret,
		);

		$provider = new class([$privateSchema, $sharedSchema, $secretSchema]) implements SettingsSchemaProviderInterface {
			/** @param list<SettingsSchema> $schemas */
			public function __construct(private readonly array $schemas)
			{
			}

			public function getSettingsSchemas(): iterable
			{
				return $this->schemas;
			}
		};

		$builder = new SiteSettingsProjectionBuilder(
			new SettingsSchemaRegistry([$provider]),
			new SettingsSecretFilter(),
		);

		$kp = sodium_crypto_box_keypair();
		$boxPk = base64_encode(sodium_crypto_box_publickey($kp));

		$result = $builder->buildProjection(
			3,
			[
				'core.private' => ['secret_note' => 'must-never-leak'],
				'core.shared' => ['brand_name' => 'Acme', 'api_key' => 'super-secret'],
				'core.site_secret' => ['token' => 'ignored-ungranted'],
			],
			$boxPk,
			[
				'core.site_secret' => [
					'token' => 'granted-site-secret',
					'undeclared_key' => 'must-be-ignored',
				],
			],
		);

		self::assertArrayNotHasKey('core.private', $result);
		self::assertArrayHasKey('core.shared', $result);
		self::assertSame('Acme', $result['core.shared']['payload']['brand_name']);
		self::assertNotSame('super-secret', $result['core.shared']['payload']['api_key'] ?? null);
		self::assertSame([], $result['core.shared']['sealedSecrets']);

		self::assertArrayHasKey('core.site_secret', $result);
		self::assertArrayHasKey('token', $result['core.site_secret']['sealedSecrets']);
		self::assertArrayNotHasKey('undeclared_key', $result['core.site_secret']['sealedSecrets']);
		$ciphertext = base64_decode($result['core.site_secret']['sealedSecrets']['token'], true);
		self::assertIsString($ciphertext);
		self::assertSame('granted-site-secret', sodium_crypto_box_seal_open($ciphertext, $kp));
	}
}
