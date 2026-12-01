<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Scaffold;

use iikiti\CMS\Plugin\Scaffold\PluginScaffoldNaming;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PluginScaffoldNamingTest extends TestCase
{
	public function testValidatesSlugAndStripsIikitiPrefixForBundled(): void
	{
		self::assertSame('iikiti-custom-css', PluginScaffoldNaming::validateSlug('iikiti-custom-css'));
		self::assertSame('CustomCss', PluginScaffoldNaming::toPascalName('iikiti-custom-css', PluginScaffoldNaming::TARGET_BUNDLED));
		self::assertSame('AcmeBlog', PluginScaffoldNaming::toPascalName('acme-blog', PluginScaffoldNaming::TARGET_BUNDLED));
		self::assertSame('IikitiStyle', PluginScaffoldNaming::toPascalName('iikiti-style', PluginScaffoldNaming::TARGET_DEVELOPER));
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function invalidSlugProvider(): iterable
	{
		yield 'empty' => [''];
		yield 'uppercase' => ['Acme-Blog'];
		yield 'underscore' => ['acme_blog'];
		yield 'leading dash' => ['-acme-blog'];
		yield 'spaces' => ['acme blog'];
		yield 'path traversal' => ['../evil'];
		yield 'too long' => [str_repeat('a', 65)];
	}

	#[DataProvider('invalidSlugProvider')]
	public function testRejectsInvalidSlugs(string $slug): void
	{
		$this->expectException(\InvalidArgumentException::class);
		PluginScaffoldNaming::validateSlug($slug);
	}

	public function testAcceptsMaxLengthSlug(): void
	{
		$slug = str_repeat('a', 64);
		self::assertSame($slug, PluginScaffoldNaming::validateSlug($slug));
	}

	public function testRejectsDigitLeadingPascalName(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('digit');

		PluginScaffoldNaming::toPascalName('2026-theme', PluginScaffoldNaming::TARGET_BUNDLED);
	}

	public function testRejectsDigitLeadingPascalNameAfterStrippingIikitiPrefix(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('digit');

		PluginScaffoldNaming::toPascalName('iikiti-2fa', PluginScaffoldNaming::TARGET_BUNDLED);
	}

	public function testRejectsBareIikitiPrefixForBundled(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		PluginScaffoldNaming::toPascalName('iikiti-', PluginScaffoldNaming::TARGET_BUNDLED);
	}

	public function testDerivesSnakeCaseAndAuditActionName(): void
	{
		self::assertSame('acme_blog', PluginScaffoldNaming::toSnakeCase('acme-blog'));
		self::assertSame('acme_blog_updated', PluginScaffoldNaming::toAuditActionName('acme-blog'));

		$longAction = PluginScaffoldNaming::toAuditActionName('very-long-plugin-slug-that-exceeds-thirty-two-characters');
		self::assertLessThanOrEqual(32, strlen($longAction));
		self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{1,31}$/D', $longAction);

		$digitLeadingAction = PluginScaffoldNaming::toAuditActionName('99-problems');
		self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{1,31}$/D', $digitLeadingAction);
	}

	public function testDerivesNamespacesAndBundleClass(): void
	{
		self::assertSame(
			'iikiti\\Extension\\CustomCss',
			PluginScaffoldNaming::defaultNamespace('iikiti-custom-css', PluginScaffoldNaming::TARGET_BUNDLED),
		);
		self::assertSame(
			'Acme\\AcmeBlog',
			PluginScaffoldNaming::defaultNamespace('acme-blog', PluginScaffoldNaming::TARGET_DEVELOPER, 'Acme'),
		);
		self::assertSame(
			'Acme\\AcmeBlog\\AcmeBlogBundle',
			PluginScaffoldNaming::bundleClass('Acme\\AcmeBlog', 'AcmeBlog'),
		);
		self::assertSame(
			'iikiti\\CMS\\Tests\\Plugin\\CustomCss',
			PluginScaffoldNaming::bundledTestNamespace('CustomCss'),
		);
		self::assertSame(
			'Acme\\AcmeBlog\\Tests',
			PluginScaffoldNaming::developerTestNamespace('Acme\\AcmeBlog'),
		);
	}

	public function testDerivesDefaultHumanName(): void
	{
		self::assertSame('Acme Blog', PluginScaffoldNaming::defaultHumanName('acme-blog'));
		self::assertSame('iikiti Custom Css', PluginScaffoldNaming::defaultHumanName('iikiti-custom-css'));
	}

	public function testDetectsReservedVendorCaseInsensitively(): void
	{
		self::assertTrue(PluginScaffoldNaming::isReservedVendor('iikiti'));
		self::assertTrue(PluginScaffoldNaming::isReservedVendor('IIKITI'));
		self::assertTrue(PluginScaffoldNaming::isReservedVendor('IiKiTi\\Blog'));
		self::assertFalse(PluginScaffoldNaming::isReservedVendor('Acme\\Blog'));
		self::assertFalse(PluginScaffoldNaming::isReservedVendor('iikitiLabs\\Blog'));
	}
}
