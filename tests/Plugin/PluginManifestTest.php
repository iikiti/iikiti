<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use iikiti\CMS\Plugin\Exception\InvalidManifestException;
use iikiti\CMS\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;

final class PluginManifestTest extends TestCase
{
	/**
	 * @param array<string,mixed> $overrides
	 *
	 * @return array<string,mixed>
	 */
	private function validData(array $overrides = []): array
	{
		return array_merge([
			'name' => 'Acme Blog',
			'slug' => 'acme-blog',
			'namespace' => 'Acme\\Plugin\\Blog',
			'bundle_class' => 'Acme\\Plugin\\Blog\\BlogBundle',
			'version' => '1.2.3',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
		], $overrides);
	}

	public function testParsesValidManifest(): void
	{
		$manifest = PluginManifest::fromArray($this->validData([
			'edition' => PluginManifest::EDITION_PRO,
			'dependencies' => ['acme-core' => '^2.0'],
		]));

		self::assertSame('acme-blog', $manifest->slug);
		self::assertSame('Acme\\Plugin\\Blog', $manifest->namespace);
		self::assertSame('1.2.3', $manifest->version);
		self::assertSame(PluginManifest::EDITION_PRO, $manifest->edition);
		self::assertSame(['acme-core' => '^2.0'], $manifest->dependencies);
		self::assertFalse($manifest->usesReservedVendor());
	}

	public function testParsesAndSerializesActionDeclarations(): void
	{
		$manifest = PluginManifest::fromArray($this->validData([
			'actions' => [
				'claims' => ['security.firewall.inspect.sqli'],
				'conflicts' => ['content.transform.minify.html'],
			],
		]));

		self::assertSame(['security.firewall.inspect.sqli'], $manifest->actions);
		self::assertSame(['content.transform.minify.html'], $manifest->actionConflicts);
		self::assertSame([
			'claims' => ['security.firewall.inspect.sqli'],
			'conflicts' => ['content.transform.minify.html'],
		], $manifest->toArray()['actions']);
	}

	public function testActionDeclarationsDefaultToEmpty(): void
	{
		$manifest = PluginManifest::fromArray($this->validData());

		self::assertSame([], $manifest->actions);
		self::assertSame([], $manifest->actionConflicts);
		self::assertSame(PluginManifest::ACTIVATION_OPT_IN, $manifest->activationMode);
		self::assertSame(PluginManifest::SCOPE_SITE, $manifest->scope);
		self::assertSame([], $manifest->requiredBundles);
	}

	public function testParsesBuiltInLifecycleAndRequiredBundles(): void
	{
		$manifest = PluginManifest::fromArray($this->validData([
			'activation_mode' => PluginManifest::ACTIVATION_DEFAULT_ON,
			'scope' => PluginManifest::SCOPE_BOTH,
			'required_bundles' => ['Acme\\Bundle\\ExtraBundle'],
		]));

		self::assertSame(PluginManifest::ACTIVATION_DEFAULT_ON, $manifest->activationMode);
		self::assertSame(PluginManifest::SCOPE_BOTH, $manifest->scope);
		self::assertSame(['Acme\\Bundle\\ExtraBundle'], $manifest->requiredBundles);
	}

	public function testRejectsInvalidActivationMode(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($this->validData(['activation_mode' => 'always']));
	}

	public function testRejectsInvalidActionDeclarations(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($this->validData([
			'actions' => ['claims' => ['Not.Valid']],
		]));
	}

	public function testRejectsDuplicateActionDeclarations(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($this->validData([
			'actions' => ['claims' => ['content.minify.html', 'content.minify.html']],
		]));
	}

	public function testRejectsUnknownActionDeclarationFields(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($this->validData([
			'actions' => ['claim' => ['content.minify.html']],
		]));
	}

	public function testRejectsMissingRequiredField(): void
	{
		$data = $this->validData();
		unset($data['namespace']);

		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($data);
	}

	public function testRejectsInvalidSlug(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($this->validData(['slug' => 'Not Valid!']));
	}

	public function testRejectsBundleClassOutsideNamespace(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($this->validData([
			'namespace' => 'Acme\\Plugin\\Blog',
			'bundle_class' => 'Other\\Namespace\\BlogBundle',
		]));
	}

	public function testDetectsReservedVendorNamespace(): void
	{
		$manifest = PluginManifest::fromArray($this->validData([
			'namespace' => 'iikiti\\Extension\\Blog',
			'bundle_class' => 'iikiti\\Extension\\Blog\\BlogBundle',
		]));

		self::assertTrue($manifest->usesReservedVendor());
	}

	public function testFromFileReadsJson(): void
	{
		$path = tempnam(sys_get_temp_dir(), 'plugin-').'.json';
		file_put_contents($path, json_encode($this->validData()));

		try {
			$manifest = PluginManifest::fromFile($path);
			self::assertSame('acme-blog', $manifest->slug);
		} finally {
			unlink($path);
		}
	}

	public function testFromFileRejectsInvalidJson(): void
	{
		$path = tempnam(sys_get_temp_dir(), 'plugin-').'.json';
		file_put_contents($path, '{not json');

		try {
			$this->expectException(InvalidManifestException::class);
			PluginManifest::fromFile($path);
		} finally {
			unlink($path);
		}
	}

	public function testDetectsReservedVendorNamespaceCaseInsensitively(): void
	{
		$manifest = PluginManifest::fromArray($this->validData([
			'namespace' => 'Iikiti\\Custom',
			'bundle_class' => 'Iikiti\\Custom\\CustomBundle',
		]));

		self::assertTrue($manifest->usesReservedVendor());
	}

	public function testPatternsRejectTrailingNewlines(): void
	{
		self::assertSame(0, preg_match(PluginManifest::SLUG_PATTERN, "acme-blog\n"));
		self::assertSame(0, preg_match(PluginManifest::NAMESPACE_PATTERN, "Acme\\Blog\n"));
		self::assertSame(0, preg_match(PluginManifest::HIERARCHICAL_CATEGORY_PATTERN, "security.firewall\n"));
	}

	public function testParsesHierarchicalPrimaryAndSecondaryCategories(): void
	{
		$manifest = PluginManifest::fromArray($this->validData([
			'primary_category' => 'Ecommerce.Payment.Stripe',
			'secondary_categories' => ['ecommerce.payment.gateway', 'ecommerce.billing.recurring'],
		]));

		self::assertSame('ecommerce.payment.stripe', $manifest->primaryCategory);
		self::assertSame(['ecommerce.payment.gateway', 'ecommerce.billing.recurring'], $manifest->secondaryCategories);
		self::assertSame('ecommerce', $manifest->category);
		self::assertSame('ecommerce', $manifest->getTopLevelCategory());

		$serialized = $manifest->toArray();
		self::assertSame('ecommerce.payment.stripe', $serialized['primary_category']);
		self::assertSame(['ecommerce.payment.gateway', 'ecommerce.billing.recurring'], $serialized['secondary_categories']);
		self::assertSame('ecommerce', $serialized['category']);
	}

	public function testRejectsMissingPrimaryCategory(): void
	{
		$data = $this->validData();
		unset($data['primary_category']);

		$this->expectException(InvalidManifestException::class);
		$this->expectExceptionMessage('primary_category');
		PluginManifest::fromArray($data);
	}

	public function testRejectsMalformedPrimaryCategory(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($this->validData(['primary_category' => 'security..firewall']));
	}

	public function testRejectsSecondaryCategoryDuplicatingPrimary(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($this->validData([
			'primary_category' => 'security.firewall',
			'secondary_categories' => ['security.monitor', 'security.firewall'],
		]));
	}

	public function testRejectsDuplicateSecondaryCategories(): void
	{
		$this->expectException(InvalidManifestException::class);
		PluginManifest::fromArray($this->validData([
			'primary_category' => 'security.firewall',
			'secondary_categories' => ['security.monitor', 'security.monitor'],
		]));
	}
}
