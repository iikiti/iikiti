<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Scaffold;

use iikiti\CMS\Plugin\Exception\NamespaceViolationException;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PluginScaffoldRequestTest extends TestCase
{
	public function testBuildsBundledRequestWithDefaults(): void
	{
		$request = new PluginScaffoldRequest(slug: 'iikiti-sample-widget');

		self::assertSame(PluginScaffoldRequest::TARGET_BUNDLED, $request->target);
		self::assertSame('iikiti-sample-widget', $request->slug);
		self::assertSame('SampleWidget', $request->pascalName);
		self::assertSame('iikiti Sample Widget', $request->name);
		self::assertSame('iikiti', $request->vendor);
		self::assertSame('iikiti\\Extension\\SampleWidget', $request->namespace);
		self::assertSame('iikiti\\Extension\\SampleWidget\\SampleWidgetBundle', $request->bundleClass);
		self::assertSame('', $request->description);
		self::assertSame(PluginManifest::ACTIVATION_OPT_IN, $request->activationMode);
		self::assertSame(PluginManifest::SCOPE_SITE, $request->scope);
		self::assertSame([], $request->ui);
		self::assertSame([], $request->with);
		self::assertFalse($request->noWire);
		self::assertFalse($request->enable);
		self::assertFalse($request->dryRun);
	}

	public function testBuildsDeveloperRequestAndDeduplicatesUiAndWith(): void
	{
		$request = new PluginScaffoldRequest(
			slug: 'acme-blog',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
			name: 'Acme Blog',
			vendor: 'Acme',
			namespace: '\\Acme\\Blog\\',
			description: 'Blog plugin',
			activationMode: PluginManifest::ACTIVATION_DEFAULT_ON,
			scope: PluginManifest::SCOPE_BOTH,
			ui: ['Editor', 'admin', 'editor'],
			with: ['csp', 'admin', 'CSP'],
			noWire: false,
			enable: true,
			dryRun: true,
		);

		self::assertSame(PluginScaffoldRequest::TARGET_DEVELOPER, $request->target);
		self::assertSame('AcmeBlog', $request->pascalName);
		self::assertSame('Acme\\Blog', $request->namespace);
		self::assertSame('Acme\\Blog\\AcmeBlogBundle', $request->bundleClass);
		self::assertSame(['editor', 'admin'], $request->ui);
		self::assertSame(['csp', 'admin'], $request->with);
		self::assertTrue($request->enable);
		self::assertTrue($request->dryRun);
	}

	public function testRejectsDeveloperTargetWithoutVendor(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('vendor');

		new PluginScaffoldRequest(
			slug: 'acme-blog',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
		);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function reservedVendorProvider(): iterable
	{
		yield 'lowercase' => ['iikiti'];
		yield 'uppercase' => ['IIKITI'];
		yield 'mixed case' => ['IiKiTi'];
	}

	#[DataProvider('reservedVendorProvider')]
	public function testRejectsReservedVendorOnDeveloperTarget(string $vendor): void
	{
		$this->expectException(NamespaceViolationException::class);

		new PluginScaffoldRequest(
			slug: 'acme-blog',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
			vendor: $vendor,
		);
	}

	#[DataProvider('reservedVendorProvider')]
	public function testRejectsReservedNamespacePrefixOnDeveloperTarget(string $vendor): void
	{
		$this->expectException(NamespaceViolationException::class);

		new PluginScaffoldRequest(
			slug: 'acme-blog',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
			vendor: 'Acme',
			namespace: $vendor.'\\Blog',
		);
	}

	public function testRejectsInvalidTarget(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new PluginScaffoldRequest(slug: 'acme-blog', target: 'marketplace');
	}

	public function testRejectsInvalidNamespace(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new PluginScaffoldRequest(
			slug: 'acme-blog',
			target: PluginScaffoldRequest::TARGET_DEVELOPER,
			vendor: 'Acme',
			namespace: 'Acme\\123Bad',
		);
	}

	public function testRejectsInvalidActivationMode(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new PluginScaffoldRequest(slug: 'acme-blog', activationMode: 'always');
	}

	public function testRejectsInvalidScope(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new PluginScaffoldRequest(slug: 'acme-blog', scope: 'global');
	}

	public function testRejectsUnknownUiKey(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('mobile');

		new PluginScaffoldRequest(slug: 'acme-blog', ui: ['mobile']);
	}

	public function testRejectsUnknownContractStubKey(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('nonexistent-stub');

		new PluginScaffoldRequest(slug: 'acme-blog', with: ['nonexistent-stub']);
	}
}
