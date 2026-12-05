<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\CMS\Telemetry\PluginMetricDefinition;
use iikiti\CMS\Telemetry\PluginMetricType;
use PHPUnit\Framework\TestCase;

final class PluginMetricDefinitionTest extends TestCase
{
	public function testValidDefinitionBuildsFullInstrumentName(): void
	{
		$def = new PluginMetricDefinition(
			pluginSlug: 'iikiti-webhooks',
			name: 'deliveries_total',
			type: PluginMetricType::Counter,
			unit: '{delivery}',
			description: 'Webhook delivery attempts',
			allowedAttributes: ['outcome', 'event_type'],
		);

		self::assertSame('iikiti.plugin.iikiti-webhooks.deliveries_total', $def->getFullInstrumentName());
	}

	public function testRejectsInvalidSlug(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new PluginMetricDefinition(
			pluginSlug: 'Invalid_Slug!',
			name: 'deliveries',
			type: PluginMetricType::Counter,
		);
	}

	public function testRejectsInvalidMetricName(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new PluginMetricDefinition(
			pluginSlug: 'iikiti-webhooks',
			name: 'Bad-Name',
			type: PluginMetricType::Counter,
		);
	}

	public function testRejectsMoreThanFourAllowedAttributes(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new PluginMetricDefinition(
			pluginSlug: 'iikiti-webhooks',
			name: 'deliveries',
			type: PluginMetricType::Counter,
			allowedAttributes: ['a', 'b', 'c', 'd', 'e'],
		);
	}
}
