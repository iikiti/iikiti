<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;
use iikiti\CMS\Audit\AuditActionRegistry;
use iikiti\CMS\Audit\AuditLogger;
use iikiti\CMS\Audit\AuditRecorder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AuditRecorderTest extends TestCase
{
	public function testStrictEnvironmentThrowsOnInvalidActionFormat(): void
	{
		$logger = $this->createMock(AuditLogger::class);
		$logger->expects($this->never())->method('log');

		$recorder = new AuditRecorder($logger, new AuditActionRegistry(), null, null, 'test');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid audit action');
		$recorder->record('Dotted action', 'plugin.bad_action', 'Page', 1);
	}

	public function testStrictEnvironmentThrowsOnUnregisteredAction(): void
	{
		$logger = $this->createMock(AuditLogger::class);
		$logger->expects($this->never())->method('log');

		$recorder = new AuditRecorder($logger, new AuditActionRegistry(), null, null, 'dev');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Unregistered audit action');
		$recorder->record('Unregistered action', 'totally_unregistered_action', 'Page', 1);
	}

	public function testProdEnvironmentWarnsAndSanitizesLongInvalidAction(): void
	{
		$logger = $this->createMock(AuditLogger::class);
		$logger->expects($this->once())->
			method('log')->
			with(
				self::callback(static fn (string $action): bool => strlen($action) <= 32 && 1 === preg_match('/^[a-z][a-z0-9_]{1,31}$/', $action)),
				'Page',
				1,
				null,
				null,
				'user',
				self::isArray(),
				true,
				'Bad action in prod',
			);

		$psrLogger = $this->createMock(LoggerInterface::class);
		$psrLogger->expects($this->once())->method('warning');

		$recorder = new AuditRecorder($logger, new AuditActionRegistry(), null, $psrLogger, 'prod');
		$recorder->record('Bad action in prod', 'connected_account.site_link_created_overflow', 'Page', 1);
	}

	public function testSupportsPluginRegisteredActionSiteIdActorTypeAndNonNumericObjectId(): void
	{
		$provider = new class implements AuditActionProviderInterface {
			public function getAuditActions(): array
			{
				return ['custom_plugin_action'];
			}
		};

		$logger = $this->createMock(AuditLogger::class);
		$logger->expects($this->once())->
			method('log')->
			with(
				'custom_plugin_action',
				'PluginItem',
				null,
				null,
				null,
				'system',
				self::callback(static fn (array $ctx): bool => 42 === ($ctx['site_id'] ?? null) &&
					'abc-slug' === ($ctx['details']['record_key'] ?? null)),
				false,
				'Ran plugin action',
			);

		$recorder = new AuditRecorder($logger, new AuditActionRegistry([$provider]), null, null, 'test');
		$recorder->record(
			summary: 'Ran plugin action',
			action: 'custom_plugin_action',
			objectType: 'PluginItem',
			objectId: 'abc-slug',
			siteId: 42,
			actorType: 'system',
			flush: false,
		);
	}
}
