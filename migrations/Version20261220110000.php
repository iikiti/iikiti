<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

/**
 * Hardens the Notification Center schema:
 * - Adds `in_app_visible` to `notifications` so `in_app = off` backing rows
 *   never leak into the inbox or unread badge count.
 * - Updates `idx_notifications_recipient_unread` predicate to require `in_app_visible = TRUE`.
 * - Adds partial index on `notifications.actor_user_id` to prevent seq scans on user deletion.
 * - Adds `attempt_count` and `last_error` to `notification_digest_items` for bounded retries.
 */
final class Version20261220110000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add in_app_visible, actor_user_id partial index, and digest retry tracking columns';
	}

	public function up(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('ALTER TABLE %1$s.notifications ADD COLUMN IF NOT EXISTS in_app_visible BOOLEAN DEFAULT TRUE NOT NULL', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %1$s.idx_notifications_recipient_unread', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_notifications_recipient_unread ON %1$s.notifications (recipient_user_id, created_at DESC) WHERE in_app_visible = TRUE AND read_at IS NULL AND archived_at IS NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_notifications_actor_user_id ON %1$s.notifications (actor_user_id) WHERE actor_user_id IS NOT NULL', $q));

		$this->addSql(sprintf('ALTER TABLE %1$s.notification_digest_items ADD COLUMN IF NOT EXISTS attempt_count SMALLINT DEFAULT 0 NOT NULL', $q));
		$this->addSql(sprintf('ALTER TABLE %1$s.notification_digest_items ADD COLUMN IF NOT EXISTS last_error TEXT DEFAULT NULL', $q));
	}

	public function down(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('ALTER TABLE %1$s.notification_digest_items DROP COLUMN IF EXISTS last_error', $q));
		$this->addSql(sprintf('ALTER TABLE %1$s.notification_digest_items DROP COLUMN IF EXISTS attempt_count', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %1$s.idx_notifications_actor_user_id', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %1$s.idx_notifications_recipient_unread', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_notifications_recipient_unread ON %1$s.notifications (recipient_user_id, created_at DESC) WHERE read_at IS NULL AND archived_at IS NULL', $q));
		$this->addSql(sprintf('ALTER TABLE %1$s.notifications DROP COLUMN IF EXISTS in_app_visible', $q));
	}
}
