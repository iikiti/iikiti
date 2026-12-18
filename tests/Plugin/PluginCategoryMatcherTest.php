<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use iikiti\CMS\Plugin\PluginCategoryMatcher;
use iikiti\CMS\Plugin\PluginCategoryOverlap;
use iikiti\CMS\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;

final class PluginCategoryMatcherTest extends TestCase
{
	private PluginCategoryMatcher $matcher;

	protected function setUp(): void
	{
		$this->matcher = new PluginCategoryMatcher();
	}

	public function testMatchesExactAndSegmentBoundaryPrefix(): void
	{
		self::assertTrue($this->matcher->matches('security.firewall', 'security.firewall', false));
		self::assertFalse($this->matcher->matches('security.firewall', 'security', false));
		self::assertTrue($this->matcher->matches('security.firewall', 'security', true));
		self::assertTrue($this->matcher->matches('ecommerce.payment.stripe', 'ecommerce.payment', true));
		self::assertFalse($this->matcher->matches('security-extra', 'security', true));
		self::assertFalse($this->matcher->matches('', 'security', true));
		self::assertFalse($this->matcher->matches('security', '', true));
	}

	public function testFindPrimaryConflictUsesExactMatchAndSkipsSelf(): void
	{
		$core = $this->manifest('ecommerce-core', 'ecommerce');
		$stripe = $this->manifest('ecommerce-stripe', 'ecommerce.payment.stripe');
		$duplicate = $this->manifest('other-stripe', 'ecommerce.payment.stripe');

		// Updating same plugin slug does not conflict with itself.
		self::assertNull($this->matcher->findPrimaryConflict($stripe, [$core, $stripe]));
		// Hierarchy parent/child do not conflict.
		self::assertNull($this->matcher->findPrimaryConflict($stripe, [$core]));

		$conflict = $this->matcher->findPrimaryConflict($duplicate, [$core, $stripe]);
		self::assertInstanceOf(PluginCategoryOverlap::class, $conflict);
		self::assertSame('ecommerce-stripe', $conflict->pluginSlug);
		self::assertSame('ecommerce.payment.stripe', $conflict->category);
		self::assertSame(PluginCategoryOverlap::ROLE_PRIMARY, $conflict->candidateRole);
		self::assertSame(PluginCategoryOverlap::ROLE_PRIMARY, $conflict->existingRole);
	}

	public function testFindSecondaryOverlapsDetectsAllThreeWarningPairs(): void
	{
		$firewall = $this->manifest('firewall', 'security.firewall', ['security.monitor', 'security.logging']);
		$csp = $this->manifest('csp', 'security.csp', ['security.monitor']);
		$logger = $this->manifest('sec-log', 'security.logging', ['observability.audit']);
		$monitorExtra = $this->manifest('extra', 'ops.extra', ['security.firewall']);

		$overlaps = $this->matcher->findSecondaryOverlaps($firewall, [$firewall, $csp, $logger, $monitorExtra]);
		self::assertCount(3, $overlaps);

		$byKey = [];
		foreach ($overlaps as $overlap) {
			$byKey[$overlap->pluginSlug.':'.$overlap->category] = [$overlap->candidateRole, $overlap->existingRole];
		}

		self::assertSame(['secondary', 'secondary'], $byKey['csp:security.monitor']);
		self::assertSame(['secondary', 'primary'], $byKey['sec-log:security.logging']);
		self::assertSame(['primary', 'secondary'], $byKey['extra:security.firewall']);
	}

	public function testFindByCategoryRespectsRoleAndSubcategories(): void
	{
		$firewall = $this->manifest('firewall', 'security.firewall', ['security.monitor', 'security.logging']);
		$csp = $this->manifest('csp', 'security.csp', ['security.monitor']);
		$telemetry = $this->manifest('telemetry', 'telemetry', ['observability.metrics']);

		$allSecurity = $this->matcher->findByCategory([$firewall, $csp, $telemetry], 'security', true, 'all');
		self::assertSame(['csp', 'firewall'], array_map(static fn (PluginManifest $m): string => $m->slug, $allSecurity));

		$primaryOnly = $this->matcher->findByCategory([$firewall, $csp, $telemetry], 'security.monitor', false, 'primary');
		self::assertSame([], $primaryOnly);

		$secondaryOnly = $this->matcher->findByCategory([$firewall, $csp, $telemetry], 'security.monitor', false, 'secondary');
		self::assertSame(['csp', 'firewall'], array_map(static fn (PluginManifest $m): string => $m->slug, $secondaryOnly));
	}

	/**
	 * @param list<string> $secondary
	 */
	private function manifest(string $slug, string $primary, array $secondary = []): PluginManifest
	{
		return PluginManifest::fromArray([
			'name' => ucfirst($slug),
			'slug' => $slug,
			'namespace' => 'Acme\\'.str_replace('-', '', ucwords($slug, '-')),
			'bundle_class' => 'Acme\\'.str_replace('-', '', ucwords($slug, '-')).'\\Bundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => $primary,
			'secondary_categories' => $secondary,
		]);
	}
}
