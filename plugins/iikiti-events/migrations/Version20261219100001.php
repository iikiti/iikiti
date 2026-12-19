<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261219100001 extends AbstractMigration
{
	/** @var list<string> */
	private const array STI_COLUMNS = [
		'evt_slug',
		'evt_timezone',
		'evt_start_at',
		'evt_end_at',
		'evt_rrule',
		'evt_attendance_mode',
		'evt_status',
		'evt_venue_name',
		'evt_online_url',
		'evt_featured_asset_id',
		'evt_capacity_total',
		'evt_is_featured',
		'evt_res_slug',
		'evt_res_kind',
		'evt_res_timezone',
		'evt_res_slot_duration_min',
		'evt_res_buffer_before_min',
		'evt_res_buffer_after_min',
		'evt_res_capacity',
		'evt_res_price_minor',
		'evt_res_deposit_minor',
		'evt_res_currency',
		'evt_res_ecommerce_variant_id',
		'evt_res_enabled',
	];

	public function getDescription(): string
	{
		return 'Add Event and BookableResource STI columns to objects (refreshing object_lookup view) and create iikiti-events operational tables.';
	}

	public function up(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$qSchema = $this->connection->quoteSingleIdentifier($schemaName);

		// Event STI columns
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_slug VARCHAR(191) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_timezone VARCHAR(64) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_start_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_end_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_rrule VARCHAR(512) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_attendance_mode VARCHAR(32) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_status VARCHAR(32) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_venue_name VARCHAR(255) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_online_url VARCHAR(512) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_featured_asset_id BIGINT DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_capacity_total INTEGER DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_is_featured BOOLEAN DEFAULT NULL', $qSchema));

		// BookableResource STI columns
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_slug VARCHAR(191) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_kind VARCHAR(32) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_timezone VARCHAR(64) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_slot_duration_min INTEGER DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_buffer_before_min INTEGER DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_buffer_after_min INTEGER DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_capacity INTEGER DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_price_minor BIGINT DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_deposit_minor BIGINT DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_currency VARCHAR(3) DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_ecommerce_variant_id BIGINT DEFAULT NULL', $qSchema));
		$this->addSql(sprintf('ALTER TABLE %s.objects ADD COLUMN IF NOT EXISTS evt_res_enabled BOOLEAN DEFAULT NULL', $qSchema));

		// Partial non-unique indexes on partitioned objects table
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_objects_evt_start_status ON %s.objects (site_id, evt_start_at, evt_status) WHERE evt_start_at IS NOT NULL', $qSchema));

		// Refresh object_lookup view & INSTEAD OF triggers
		$columns = $viewBuilder->fetchObjectColumns($this->connection, $schemaName);
		foreach (self::STI_COLUMNS as $col) {
			if (!in_array($col, $columns, true)) {
				$columns[] = $col;
			}
		}
		foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns) as $sql) {
			$this->addSql($sql);
		}

		// 1. events_slug_registry
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_slug_registry (
					site_id BIGINT NOT NULL,
					slug VARCHAR(191) NOT NULL,
					event_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					PRIMARY KEY (site_id, slug)
				)
			SQL, $qSchema));

		// 2. events_resource_slug_registry
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_resource_slug_registry (
					site_id BIGINT NOT NULL,
					slug VARCHAR(191) NOT NULL,
					resource_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					PRIMARY KEY (site_id, slug)
				)
			SQL, $qSchema));

		// 3. events_occurrences
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_occurrences (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					event_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					occurrence_key VARCHAR(32) NOT NULL,
					start_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					end_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					status VARCHAR(32) NOT NULL DEFAULT 'scheduled',
					is_override BOOLEAN NOT NULL DEFAULT FALSE,
					capacity_override INTEGER DEFAULT NULL,
					online_url_override VARCHAR(512) DEFAULT NULL,
					venue_override VARCHAR(255) DEFAULT NULL,
					CONSTRAINT uniq_evt_occ_event_key UNIQUE (event_id, occurrence_key)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_occ_site_start_status ON %s.events_occurrences (site_id, start_at, status)', $qSchema));

		// 4. events_ticket_tiers
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_ticket_tiers (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					event_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					code VARCHAR(64) NOT NULL,
					name VARCHAR(191) NOT NULL,
					tier_kind VARCHAR(16) NOT NULL DEFAULT 'free',
					price_minor BIGINT NOT NULL DEFAULT 0,
					deposit_minor BIGINT DEFAULT NULL,
					currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
					issue_tickets_on_deposit BOOLEAN NOT NULL DEFAULT FALSE,
					capacity INTEGER DEFAULT NULL,
					min_per_order INTEGER NOT NULL DEFAULT 1,
					max_per_order INTEGER NOT NULL DEFAULT 10,
					sale_start_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					sale_end_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					tax_class_code VARCHAR(64) NOT NULL DEFAULT 'standard',
					ecommerce_variant_id BIGINT DEFAULT NULL,
					ecommerce_deposit_variant_id BIGINT DEFAULT NULL,
					ecommerce_balance_variant_id BIGINT DEFAULT NULL,
					position INTEGER NOT NULL DEFAULT 0,
					enabled BOOLEAN NOT NULL DEFAULT TRUE,
					CONSTRAINT uniq_evt_tier_event_code UNIQUE (event_id, code)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_tier_site_event ON %s.events_ticket_tiers (site_id, event_id)', $qSchema));

		// 5. events_occurrence_tier_stock
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_occurrence_tier_stock (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					occurrence_id BIGINT NOT NULL REFERENCES %1$s.events_occurrences(id) ON DELETE CASCADE,
					tier_id BIGINT NOT NULL REFERENCES %1$s.events_ticket_tiers(id) ON DELETE CASCADE,
					capacity INTEGER DEFAULT NULL,
					reserved_count INTEGER NOT NULL DEFAULT 0,
					sold_count INTEGER NOT NULL DEFAULT 0,
					CONSTRAINT uniq_evt_stock_occ_tier UNIQUE (occurrence_id, tier_id)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_stock_site_occ ON %s.events_occurrence_tier_stock (site_id, occurrence_id)', $qSchema));

		// 6. events_resource_availability
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_resource_availability (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					resource_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					day_of_week SMALLINT NOT NULL,
					start_time VARCHAR(5) NOT NULL,
					end_time VARCHAR(5) NOT NULL,
					min_notice_min INTEGER NOT NULL DEFAULT 60,
					max_advance_days INTEGER NOT NULL DEFAULT 90,
					enabled BOOLEAN NOT NULL DEFAULT TRUE
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_res_avail_lookup ON %s.events_resource_availability (site_id, resource_id, day_of_week)', $qSchema));

		// 7. events_resource_blackouts
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_resource_blackouts (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					resource_id BIGINT NOT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					start_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					end_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					reason VARCHAR(255) DEFAULT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_res_blackout_range ON %s.events_resource_blackouts (site_id, resource_id, start_at, end_at)', $qSchema));

		// 8. events_bookings
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_bookings (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					booking_number VARCHAR(64) NOT NULL,
					booking_kind VARCHAR(32) NOT NULL,
					event_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE SET NULL,
					occurrence_id BIGINT DEFAULT NULL REFERENCES %1$s.events_occurrences(id) ON DELETE SET NULL,
					resource_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE SET NULL,
					slot_start_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					slot_end_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					user_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE SET NULL,
					attendee_name VARCHAR(191) NOT NULL,
					attendee_email VARCHAR(191) NOT NULL,
					attendee_phone VARCHAR(64) DEFAULT NULL,
					state VARCHAR(32) NOT NULL DEFAULT 'draft',
					total_minor BIGINT NOT NULL DEFAULT 0,
					deposit_due_minor BIGINT NOT NULL DEFAULT 0,
					amount_paid_minor BIGINT NOT NULL DEFAULT 0,
					currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
					ecommerce_order_id BIGINT DEFAULT NULL,
					balance_order_id BIGINT DEFAULT NULL,
					guest_access_token_hash VARCHAR(64) DEFAULT NULL,
					guest_access_token_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					custom_answers_json JSON DEFAULT NULL,
					notes TEXT DEFAULT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_evt_booking_site_number UNIQUE (site_id, booking_number)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_booking_site_state ON %s.events_bookings (site_id, state, created_at)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_booking_site_email ON %s.events_bookings (site_id, attendee_email)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_booking_occ ON %s.events_bookings (site_id, occurrence_id)', $qSchema));

		// 9. events_capacity_holds
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_capacity_holds (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					hold_kind VARCHAR(32) NOT NULL,
					occurrence_id BIGINT DEFAULT NULL REFERENCES %1$s.events_occurrences(id) ON DELETE CASCADE,
					tier_id BIGINT DEFAULT NULL REFERENCES %1$s.events_ticket_tiers(id) ON DELETE CASCADE,
					resource_id BIGINT DEFAULT NULL REFERENCES %1$s.object_identity(id) ON DELETE CASCADE,
					slot_start_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					slot_end_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					quantity INTEGER NOT NULL DEFAULT 1,
					owner_token_hash VARCHAR(64) NOT NULL,
					booking_id BIGINT DEFAULT NULL REFERENCES %1$s.events_bookings(id) ON DELETE SET NULL,
					status VARCHAR(16) NOT NULL DEFAULT 'active',
					expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_holds_status_expires ON %s.events_capacity_holds (status, expires_at)', $qSchema));
		$this->addSql(sprintf("CREATE INDEX IF NOT EXISTS idx_evt_holds_resource_slot ON %s.events_capacity_holds (site_id, resource_id, slot_start_at, slot_end_at) WHERE status IN ('active', 'committed')", $qSchema));

		// 10. events_order_links
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_order_links (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					cart_id BIGINT NOT NULL,
					order_id BIGINT DEFAULT NULL,
					booking_id BIGINT NOT NULL REFERENCES %1$s.events_bookings(id) ON DELETE CASCADE,
					payment_purpose VARCHAR(16) NOT NULL,
					expected_variant_id BIGINT NOT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					linked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					CONSTRAINT uniq_evt_order_link_booking_purpose UNIQUE (site_id, booking_id, payment_purpose)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_order_link_cart ON %s.events_order_links (site_id, cart_id)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_order_link_order ON %s.events_order_links (site_id, order_id)', $qSchema));

		// 11. events_tickets
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_tickets (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					booking_id BIGINT NOT NULL REFERENCES %1$s.events_bookings(id) ON DELETE CASCADE,
					event_id BIGINT NOT NULL,
					occurrence_id BIGINT NOT NULL,
					tier_id BIGINT NOT NULL,
					ticket_code VARCHAR(32) NOT NULL,
					holder_name VARCHAR(191) NOT NULL,
					holder_email VARCHAR(191) NOT NULL,
					checkin_token_hash VARCHAR(64) NOT NULL,
					status VARCHAR(24) NOT NULL DEFAULT 'issued',
					checked_in_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
					checked_in_by_user_id BIGINT DEFAULT NULL,
					created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_evt_ticket_site_code UNIQUE (site_id, ticket_code),
					CONSTRAINT uniq_evt_ticket_site_token_hash UNIQUE (site_id, checkin_token_hash)
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_ticket_site_occ ON %s.events_tickets (site_id, occurrence_id)', $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_ticket_booking ON %s.events_tickets (booking_id)', $qSchema));

		// 12. events_checkin_logs
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_checkin_logs (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					ticket_id BIGINT DEFAULT NULL REFERENCES %1$s.events_tickets(id) ON DELETE SET NULL,
					occurrence_id BIGINT DEFAULT NULL,
					scanned_by_user_id BIGINT DEFAULT NULL,
					outcome VARCHAR(32) NOT NULL,
					device_label VARCHAR(128) DEFAULT NULL,
					scanned_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
				)
			SQL, $qSchema));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_evt_checkin_site_occ_time ON %s.events_checkin_logs (site_id, occurrence_id, scanned_at)', $qSchema));

		// 13. events_reminders
		$this->addSql(sprintf(<<<'SQL'
				CREATE TABLE IF NOT EXISTS %1$s.events_reminders (
					id BIGSERIAL PRIMARY KEY,
					site_id BIGINT NOT NULL,
					booking_id BIGINT NOT NULL REFERENCES %1$s.events_bookings(id) ON DELETE CASCADE,
					reminder_type VARCHAR(32) NOT NULL,
					sent_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
					CONSTRAINT uniq_evt_reminder_booking_type UNIQUE (booking_id, reminder_type)
				)
			SQL, $qSchema));
	}

	public function down(Schema $schema): void
	{
		$viewBuilder = new ObjectLookupViewBuilder();
		$schemaName = $viewBuilder->resolveSchemaName($this->connection);
		$qSchema = $this->connection->quoteSingleIdentifier($schemaName);

		$tables = [
			'events_reminders',
			'events_checkin_logs',
			'events_tickets',
			'events_order_links',
			'events_capacity_holds',
			'events_bookings',
			'events_resource_blackouts',
			'events_resource_availability',
			'events_occurrence_tier_stock',
			'events_ticket_tiers',
			'events_occurrences',
			'events_resource_slug_registry',
			'events_slug_registry',
		];
		foreach ($tables as $table) {
			$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s CASCADE', $qSchema, $table));
		}

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_objects_evt_start_status', $qSchema));

		$columns = array_values(array_diff(
			$viewBuilder->fetchObjectColumns($this->connection, $schemaName),
			self::STI_COLUMNS,
		));
		foreach ($viewBuilder->buildRefreshSql($this->connection, $schemaName, $columns) as $sql) {
			$this->addSql($sql);
		}

		foreach (self::STI_COLUMNS as $col) {
			$this->addSql(sprintf('ALTER TABLE %s.objects DROP COLUMN IF EXISTS %s', $qSchema, $col));
		}
	}
}
