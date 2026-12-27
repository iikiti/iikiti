<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261227150100 extends AbstractMigration
{
	#[\Override]
	public function getDescription(): string
	{
		return 'Add foreign-key indexes for ecommerce_loyalty_* tables.';
	}

	#[\Override]
	public function up(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_tiers_group ON %s.ecommerce_loyalty_tiers (user_group_id) WHERE user_group_id IS NOT NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_acc_user ON %s.ecommerce_loyalty_accounts (user_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_acc_tier ON %s.ecommerce_loyalty_accounts (current_tier_id) WHERE current_tier_id IS NOT NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_ledger_account ON %s.ecommerce_loyalty_ledger (account_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_th_from ON %s.ecommerce_loyalty_tier_history (from_tier_id) WHERE from_tier_id IS NOT NULL', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_loyalty_th_to ON %s.ecommerce_loyalty_tier_history (to_tier_id) WHERE to_tier_id IS NOT NULL', $q));
	}

	#[\Override]
	public function down(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_loyalty_th_to', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_loyalty_th_from', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_loyalty_ledger_account', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_loyalty_acc_tier', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_loyalty_acc_user', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_loyalty_tiers_group', $q));
	}
}
