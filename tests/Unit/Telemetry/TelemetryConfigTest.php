<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Telemetry;

use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use PHPUnit\Framework\TestCase;

final class TelemetryConfigTest extends TestCase
{
	public function testDefaultsAndRedaction(): void
	{
		$config = new TelemetryConfig(
			enabled: true,
			otlpEndpoint: 'http://127.0.0.1:4318',
			otlpHeadersRaw: 'Authorization=Bearer secret,X-Team=core',
			exportTimeoutMs: 250,
			queueSampleIntervalSeconds: 30,
			workerFlushIntervalSeconds: 15,
			siteAttributeEnabled: false,
			remoteReportEndpoint: '',
		);

		self::assertTrue($config->enabled);
		self::assertSame('http://127.0.0.1:4318/v1/metrics', $config->getOtlpMetricsEndpoint());
		self::assertSame('http://127.0.0.1:4318', $config->getRedactedOtlpEndpoint());
		self::assertSame([
			'Authorization' => 'Bearer secret',
			'X-Team' => 'core',
		], $config->getOtlpHeaders());
		self::assertNull($config->getValidatedRemoteReportEndpoint());
	}

	public function testRejectsUserinfoOrInvalidSchemeInOtlpEndpoint(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new TelemetryConfig(
			enabled: true,
			otlpEndpoint: 'http://user:pass@collector.internal:4318',
		);
	}

	public function testRejectsOtlpHeadersOverPlainHttpToNonLoopbackHost(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new TelemetryConfig(
			enabled: true,
			otlpEndpoint: 'http://collector.example.com:4318',
			otlpHeadersRaw: 'Authorization=Bearer secret',
		);
	}

	public function testRejectsNonHttpsRemoteReportEndpointOnNonLoopback(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new TelemetryConfig(
			enabled: false,
			remoteReportEndpoint: 'http://telemetry.iikiti.com/v1/report',
		);
	}

	public function testBoundsNumericParameters(): void
	{
		$config = new TelemetryConfig(
			enabled: true,
			exportTimeoutMs: 999999,
			queueSampleIntervalSeconds: 1,
			workerFlushIntervalSeconds: 9999,
		);

		self::assertSame(5000, $config->exportTimeoutMs);
		self::assertSame(5, $config->queueSampleIntervalSeconds);
		self::assertSame(300, $config->workerFlushIntervalSeconds);
	}
}
