<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261219100002 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add expected_quantity/expected_amount_minor to events_order_links and hot indexes for capacity holds and reminders.';
	}

	public function up(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$qSchema = $this->connection->quoteSingleIdentifier($schemaName);

		$this->addSql(sprintf('ALTER TABLE %s.events_order_links ADD COLUMN IF NOT EXISTS expected_quantity INTEGER NOT NULL DEFAULT 1', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.events_order_links ADD COLUMN IF NOT EXISTS expected_amount_minor BIGINT NOT NULL DEFAULT 0', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_holds_site_booking ON %s.events_capacity_holds (site_id, booking_id)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_bookings_state_slot_start ON %s.events_bookings (state, slot_start_at)', $qSchema));
	}

	public function down(Schema $schema): void
	{
		$schemaName = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$qSchema = $this->connection->quoteSingleIdentifier($schemaName);

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_evt_bookings_state_slot_start', $qSchema));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_evt_holds_site_booking', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.events_order_links DROP COLUMN IF EXISTS expected_amount_minor', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.events_order_links DROP COLUMN IF EXISTS expected_quantity', $qSchema));
	}
}
