<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Audit;

use iikiti\CMS\Audit\AuditLogger;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Query\Exception\UnregisteredTableException;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableRegistry;
use PHPUnit\Framework\TestCase;

final class NonDbObjectAuditTest extends TestCase
{
	public function testRecordTableActionRedactsSensitiveFieldsCapsSizeAndHandlesNonNumericIds(): void
	{
		$table = new TableDefinition(
			name: 'plugin_secrets',
			owner: 'my-plugin',
			columns: [
				new TableColumnDefinition(name: 'id', type: 'string'),
				new TableColumnDefinition(name: 'custom_pin', type: 'string', sensitive: true),
				new TableColumnDefinition(name: 'notes', type: 'text'),
			],
		);
		$registry = TableRegistry::fromDefinitions([$table]);

		$captured = null;
		$logger = self::createMock(AuditLogger::class);
		$logger->expects(self::once())->
			method('log')->
			willReturnCallback(static function (string $action, string $objectType, mixed $objectId, ?array $before, ?array $after, string $actorType, array $extra) use (&$captured): void {
				$captured = compact('action', 'objectType', 'objectId', 'before', 'after', 'extra');
			});

		$recorder = new AuditRecorder($logger, null, $registry);
		$recorder->recordTableAction(
			'plugin_secrets',
			'updated',
			'Updated plugin secret record',
			'uuid-abc-123',
			['custom_pin' => '1234', 'nested' => ['api_key' => 'leaked']],
			['custom_pin' => '5678', 'notes' => str_repeat('x', 5000)],
		);

		self::assertNotNull($captured);
		self::assertIsArray($captured['before']);
		self::assertIsArray($captured['after']);
		self::assertNull($captured['objectId']);
		self::assertSame('uuid-abc-123', $captured['extra']['details']['record_key']);
		self::assertSame('[REDACTED]', $captured['before']['custom_pin']);
		self::assertSame('[REDACTED]', $captured['before']['nested']['api_key']);
		self::assertSame('[REDACTED]', $captured['after']['custom_pin']);
		self::assertStringEndsWith('...[truncated]', $captured['after']['notes']);
	}

	public function testRecordTableActionRejectsUnregisteredTable(): void
	{
		$registry = TableRegistry::fromDefinitions([]);
		$recorder = new AuditRecorder(self::createStub(AuditLogger::class), null, $registry);

		$this->expectException(UnregisteredTableException::class);
		$recorder->recordTableAction('unknown_table', 'updated', 'Should fail');
	}
}
