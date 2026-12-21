<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261220200000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Add secondary lookup indexes for B2B monthly spend, account types, applications, and invoice payments.';
	}

	public function up(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_order_meta_member_month ON %s.ecommerce_b2b_order_meta (site_id, company_id, ordered_by_user_id, created_at DESC)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_company_acct_type ON %s.ecommerce_b2b_companies (site_id, account_type_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_app_company ON %s.ecommerce_b2b_applications (created_company_id)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_inv_pay_company ON %s.ecommerce_b2b_invoice_payments (company_id)', $q));
	}

	public function down(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_b2b_inv_pay_company', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_b2b_app_company', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_b2b_company_acct_type', $q));
		$this->addSql(sprintf('DROP INDEX IF EXISTS %s.idx_ecom_b2b_order_meta_member_month', $q));
	}
}
