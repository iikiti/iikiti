<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsDiffer;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Settings\SettingsSecretFilter;
use iikiti\CMS\Settings\SettingsValidator;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeOverride;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use PHPUnit\Framework\TestCase;

final class SettingsPlatformUnitTest extends TestCase
{
	private function sampleSchema(): SettingsSchema
	{
		return new SettingsSchema(
			namespace: 'plugin.test-plugin',
			label: 'Test Plugin',
			scopes: [SettingsScope::Site],
			fields: [
				new SettingsField(key: 'enabled', type: 'bool', label: 'Enabled', default: true),
				new SettingsField(key: 'maxItems', type: 'int', label: 'Max Items', default: 10, min: 1, max: 100),
				new SettingsField(key: 'apiKey', type: 'secret', label: 'API Key', sensitive: true),
			],
			pluginSlug: 'test-plugin',
		);
	}

	public function testSecretFilterRedactsStripsAndPreservesWithoutDoubleEncrypting(): void
	{
		$schema = $this->sampleSchema();
		$filter = new SettingsSecretFilter();

		$live = ['enabled' => true, 'maxItems' => 20, 'apiKey' => 'enc:v1:ciphertext_blob'];
		$redacted = $filter->redactForSnapshot($schema, $live);
		self::assertSame(['__redacted' => true, 'configured' => true], $redacted['apiKey']);

		$collab = $filter->stripForCollab($schema, $live);
		self::assertArrayNotHasKey('apiKey', $collab);
		self::assertTrue($collab['enabled']);

		// Rollback / save with redacted marker preserves live ciphertext verbatim
		$merged = $filter->mergePreservingSecrets($schema, $redacted, $live);
		self::assertSame('enc:v1:ciphertext_blob', $merged['merged']['apiKey']);
		self::assertSame([], $merged['rotatedKeys']);

		// Explicit rotation updates secret
		$rotated = $filter->mergePreservingSecrets($schema, ['enabled' => false, 'apiKey' => 'new-plain-secret'], $live);
		self::assertSame('new-plain-secret', $rotated['merged']['apiKey']);
		self::assertSame(['apiKey'], $rotated['rotatedKeys']);

		// Explicit clear removes secret
		$cleared = $filter->mergePreservingSecrets($schema, ['enabled' => false], $live, ['apiKey']);
		self::assertNull($cleared['merged']['apiKey']);
		self::assertSame(['apiKey'], $cleared['clearedKeys']);
	}

	public function testValidatorEnforcesBoundsAndRejectsUnknownKeys(): void
	{
		$schema = $this->sampleSchema();
		$validator = new SettingsValidator();

		$bad = $validator->validateAndNormalize($schema, SettingsScope::Site, 1, ['maxItems' => 999, 'unknown' => 'x']);
		self::assertNotEmpty($bad['errors']);

		$ok = $validator->validateAndNormalize($schema, SettingsScope::Site, 1, ['enabled' => false, 'maxItems' => 50, 'apiKey' => ['__redacted' => true, 'configured' => true]]);
		self::assertSame([], $ok['errors']);
		self::assertFalse($ok['values']['enabled']);
		self::assertSame(50, $ok['values']['maxItems']);
		self::assertSame(['__redacted' => true, 'configured' => true], $ok['values']['apiKey']);
	}

	public function testDifferMasksSensitiveFields(): void
	{
		$schema = $this->sampleSchema();
		$differ = new SettingsDiffer();

		$diff = $differ->diff(
			$schema,
			['enabled' => true, 'maxItems' => 10, 'apiKey' => ['__redacted' => true, 'configured' => false]],
			['enabled' => false, 'maxItems' => 10, 'apiKey' => ['__redacted' => true, 'configured' => true]],
		);

		self::assertArrayHasKey('enabled', $diff['changed']);
		self::assertSame(['from' => '[redacted]', 'to' => '[redacted]'], $diff['changed']['apiKey']);
		self::assertArrayNotHasKey('maxItems', $diff['changed']);
	}

	public function testIfMatchVersionParsingAndEditingModeOverride(): void
	{
		self::assertSame(7, SettingsManager::parseIfMatchVersion('W/"settings-site-1-plugin.test-v7-e2"'));
		self::assertSame(12, SettingsManager::parseIfMatchVersion('12'));
		self::assertNull(SettingsManager::parseIfMatchVersion(''));

		$resolver = new EditingModeResolver();
		$exclusive = $resolver->resolveForOverride(EditingModeOverride::Exclusive, null, null);
		self::assertSame(EditingMode::Exclusive, $exclusive->effectiveMode);
		self::assertSame('target', $exclusive->source);

		$inherited = $resolver->resolveForOverride(EditingModeOverride::Inherit, null, null);
		self::assertSame(EditingMode::Collaborative, $inherited->effectiveMode);
	}
}
