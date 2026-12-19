<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceBopis;

use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\Extension\EcommerceBopis\Pipeline\BopisPipelineTriggerProvider;
use iikiti\Extension\EcommerceBopis\Service\BopisFulfillmentProvider;
use iikiti\Extension\EcommerceBopis\Table\BopisTableProvider;
use PHPUnit\Framework\TestCase;

final class BopisPickupCodeAndGuardTest extends TestCase
{
	public function testPickupCodeGenerationAndNormalization(): void
	{
		$code = BopisFulfillmentProvider::generatePickupCode();
		self::assertSame(8, strlen($code));
		self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{8}$/', $code);
		self::assertSame($code, BopisFulfillmentProvider::normalizePickupCode(strtolower(substr($code, 0, 4).'-'.substr($code, 4))));
	}

	public function testPipelineTriggersNeverEmitPickupCodesOrHashes(): void
	{
		$provider = new BopisPipelineTriggerProvider();
		foreach ($provider->getTriggers() as $trigger) {
			foreach ($trigger->outputSockets as $socket) {
				self::assertStringNotContainsString('pickup_code', strtolower($socket->name), 'Trigger must not leak pickup codes.');
				self::assertStringNotContainsString('hash', strtolower($socket->name), 'Trigger must not leak hashes.');
				self::assertStringNotContainsString('secret', strtolower($socket->name), 'Trigger must not leak secrets.');
			}
		}
	}

	public function testTableProviderExcludesTransactionalTablesAndMarksPiiSensitive(): void
	{
		$tables = [];
		foreach (BopisTableProvider::getTables() as $table) {
			$tables[$table->name] = $table;
		}

		self::assertSame(TableExportPolicy::EXCLUDED, $tables['ecommerce_bopis_pickups']->exportPolicy);
		self::assertSame(TableExportPolicy::EXCLUDED, $tables['ecommerce_pos_sessions']->exportPolicy);
		self::assertSame(TableExportPolicy::EXCLUDED, $tables['ecommerce_pos_terminal_checkouts']->exportPolicy);

		$sensitiveCols = [];
		foreach ($tables['ecommerce_bopis_pickups']->columns as $col) {
			if ($col->sensitive) {
				$sensitiveCols[] = $col->name;
			}
		}
		self::assertContains('pickup_code_hash', $sensitiveCols);
		self::assertContains('pickup_person_name', $sensitiveCols);
		self::assertContains('pickup_person_email', $sensitiveCols);
	}
}
