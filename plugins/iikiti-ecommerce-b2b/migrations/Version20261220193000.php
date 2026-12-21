<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class Version20261220193000 extends AbstractMigration
{
	public function getDescription(): string
	{
		return 'Create B2B tables (companies, members, applications, approval requests, order meta, RFQs, invoices, invoice payments, sequences).';
	}

	public function up(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_companies (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						name VARCHAR(191) NOT NULL,
						legal_name VARCHAR(191) DEFAULT NULL,
						code VARCHAR(64) NOT NULL,
						tax_id VARCHAR(64) DEFAULT NULL,
						status VARCHAR(24) NOT NULL DEFAULT 'active',
						account_type_id BIGINT DEFAULT NULL,
						currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
						payment_terms_days INTEGER NOT NULL DEFAULT 30,
						net_terms_enabled BOOLEAN NOT NULL DEFAULT FALSE,
						po_required BOOLEAN NOT NULL DEFAULT FALSE,
						credit_limit_minor BIGINT NOT NULL DEFAULT 0,
						credit_used_minor BIGINT NOT NULL DEFAULT 0,
						default_billing_address_json JSONB DEFAULT NULL,
						default_shipping_address_json JSONB DEFAULT NULL,
						billing_email VARCHAR(191) DEFAULT NULL,
						created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						CONSTRAINT uniq_ecom_b2b_company_site_code UNIQUE (site_id, code),
						CONSTRAINT chk_ecom_b2b_company_status CHECK (status IN ('active', 'suspended', 'pending_review')),
						CONSTRAINT chk_ecom_b2b_company_terms CHECK (payment_terms_days IN (0, 15, 30, 45, 60, 90)),
						CONSTRAINT chk_ecom_b2b_company_credit_limit CHECK (credit_limit_minor >= 0),
						CONSTRAINT chk_ecom_b2b_company_credit_used CHECK (credit_used_minor >= 0)
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_company_site_status ON %s.ecommerce_b2b_companies (site_id, status)', $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_company_members (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						company_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_b2b_companies(id) ON DELETE CASCADE,
						user_id BIGINT NOT NULL,
						role VARCHAR(24) NOT NULL DEFAULT 'buyer',
						spending_limit_per_order_minor BIGINT DEFAULT NULL,
						approval_threshold_minor BIGINT DEFAULT NULL,
						monthly_spending_limit_minor BIGINT DEFAULT NULL,
						can_place_po BOOLEAN NOT NULL DEFAULT TRUE,
						can_request_quote BOOLEAN NOT NULL DEFAULT TRUE,
						status VARCHAR(24) NOT NULL DEFAULT 'active',
						created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						CONSTRAINT uniq_ecom_b2b_member_site_user UNIQUE (site_id, user_id),
						CONSTRAINT chk_ecom_b2b_member_role CHECK (role IN ('admin', 'approver', 'buyer', 'finance')),
						CONSTRAINT chk_ecom_b2b_member_status CHECK (status IN ('active', 'invited', 'disabled'))
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_member_company_role ON %s.ecommerce_b2b_company_members (company_id, role, status)', $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_applications (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						applicant_user_id BIGINT DEFAULT NULL,
						company_name VARCHAR(191) NOT NULL,
						contact_name VARCHAR(191) NOT NULL,
						contact_email VARCHAR(191) NOT NULL,
						phone VARCHAR(64) DEFAULT NULL,
						tax_id VARCHAR(64) DEFAULT NULL,
						business_type VARCHAR(120) DEFAULT NULL,
						requested_account_type_id BIGINT DEFAULT NULL,
						notes TEXT DEFAULT NULL,
						state VARCHAR(24) NOT NULL DEFAULT 'submitted',
						reviewed_by_user_id BIGINT DEFAULT NULL,
						review_note TEXT DEFAULT NULL,
						created_company_id BIGINT DEFAULT NULL REFERENCES %1$s.ecommerce_b2b_companies(id) ON DELETE SET NULL,
						created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_app_site_state ON %s.ecommerce_b2b_applications (site_id, state, created_at)', $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_approval_requests (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						company_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_b2b_companies(id) ON DELETE CASCADE,
						requested_by_user_id BIGINT NOT NULL,
						cart_id BIGINT DEFAULT NULL,
						po_number VARCHAR(100) DEFAULT NULL,
						payment_method_code VARCHAR(32) NOT NULL DEFAULT 'net_terms',
						cart_snapshot_json JSONB NOT NULL,
						estimated_total_minor BIGINT NOT NULL,
						currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
						state VARCHAR(24) NOT NULL DEFAULT 'pending',
						decided_by_user_id BIGINT DEFAULT NULL,
						decided_at TIMESTAMPTZ DEFAULT NULL,
						decision_note TEXT DEFAULT NULL,
						order_id BIGINT DEFAULT NULL,
						expires_at TIMESTAMPTZ NOT NULL,
						created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_approval_company_state ON %s.ecommerce_b2b_approval_requests (site_id, company_id, state, created_at)', $q));
		$this->addSql(sprintf("CREATE UNIQUE INDEX IF NOT EXISTS uniq_ecom_b2b_approval_pending_cart ON %s.ecommerce_b2b_approval_requests (site_id, cart_id) WHERE state = 'pending' AND cart_id IS NOT NULL", $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_order_meta (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						order_id BIGINT NOT NULL,
						company_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_b2b_companies(id) ON DELETE RESTRICT,
						ordered_by_user_id BIGINT NOT NULL,
						approved_by_user_id BIGINT DEFAULT NULL,
						po_number VARCHAR(100) DEFAULT NULL,
						payment_terms_days INTEGER NOT NULL DEFAULT 0,
						rfq_id BIGINT DEFAULT NULL,
						approval_request_id BIGINT DEFAULT NULL,
						created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						CONSTRAINT uniq_ecom_b2b_order_meta_order UNIQUE (site_id, order_id)
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_order_meta_company ON %s.ecommerce_b2b_order_meta (site_id, company_id, created_at DESC)', $q));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_order_meta_po ON %s.ecommerce_b2b_order_meta (site_id, po_number)', $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_rfqs (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						rfq_number VARCHAR(64) NOT NULL,
						company_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_b2b_companies(id) ON DELETE CASCADE,
						requested_by_user_id BIGINT NOT NULL,
						assigned_sales_user_id BIGINT DEFAULT NULL,
						state VARCHAR(32) NOT NULL DEFAULT 'draft',
						currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
						subtotal_minor BIGINT NOT NULL DEFAULT 0,
						discount_minor BIGINT NOT NULL DEFAULT 0,
						tax_minor BIGINT NOT NULL DEFAULT 0,
						shipping_minor BIGINT NOT NULL DEFAULT 0,
						total_minor BIGINT NOT NULL DEFAULT 0,
						shipping_address_json JSONB DEFAULT NULL,
						billing_address_json JSONB DEFAULT NULL,
						po_number VARCHAR(100) DEFAULT NULL,
						buyer_notes TEXT DEFAULT NULL,
						seller_notes TEXT DEFAULT NULL,
						valid_until TIMESTAMPTZ DEFAULT NULL,
						converted_order_id BIGINT DEFAULT NULL,
						created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						CONSTRAINT uniq_ecom_b2b_rfq_site_number UNIQUE (site_id, rfq_number)
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_rfq_company_state ON %s.ecommerce_b2b_rfqs (site_id, company_id, state, created_at DESC)', $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_rfq_items (
						id BIGSERIAL PRIMARY KEY,
						rfq_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_b2b_rfqs(id) ON DELETE CASCADE,
						variant_id BIGINT NOT NULL,
						product_id BIGINT NOT NULL DEFAULT 0,
						sku VARCHAR(96) NOT NULL,
						title VARCHAR(255) NOT NULL,
						quantity INTEGER NOT NULL,
						list_unit_price_minor BIGINT NOT NULL DEFAULT 0,
						requested_unit_price_minor BIGINT DEFAULT NULL,
						quoted_unit_price_minor BIGINT DEFAULT NULL,
						notes TEXT DEFAULT NULL,
						CONSTRAINT chk_ecom_b2b_rfq_item_qty CHECK (quantity > 0)
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_rfq_items_rfq ON %s.ecommerce_b2b_rfq_items (rfq_id)', $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_rfq_messages (
						id BIGSERIAL PRIMARY KEY,
						rfq_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_b2b_rfqs(id) ON DELETE CASCADE,
						author_user_id BIGINT NOT NULL,
						author_side VARCHAR(16) NOT NULL,
						body TEXT NOT NULL,
						is_internal BOOLEAN NOT NULL DEFAULT FALSE,
						created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						CONSTRAINT chk_ecom_b2b_rfq_msg_side CHECK (author_side IN ('buyer', 'seller'))
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_rfq_msg_rfq ON %s.ecommerce_b2b_rfq_messages (rfq_id, created_at)', $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_invoices (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						invoice_number VARCHAR(64) NOT NULL,
						order_id BIGINT NOT NULL,
						company_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_b2b_companies(id) ON DELETE RESTRICT,
						po_number VARCHAR(100) DEFAULT NULL,
						currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
						payment_terms_days INTEGER NOT NULL DEFAULT 30,
						issued_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						due_at TIMESTAMPTZ NOT NULL,
						subtotal_minor BIGINT NOT NULL DEFAULT 0,
						discount_minor BIGINT NOT NULL DEFAULT 0,
						tax_minor BIGINT NOT NULL DEFAULT 0,
						shipping_minor BIGINT NOT NULL DEFAULT 0,
						total_minor BIGINT NOT NULL DEFAULT 0,
						paid_minor BIGINT NOT NULL DEFAULT 0,
						balance_minor BIGINT NOT NULL DEFAULT 0,
						state VARCHAR(24) NOT NULL DEFAULT 'issued',
						last_reminder_sent_at TIMESTAMPTZ DEFAULT NULL,
						reminder_count INTEGER NOT NULL DEFAULT 0,
						created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						CONSTRAINT uniq_ecom_b2b_inv_site_number UNIQUE (site_id, invoice_number),
						CONSTRAINT uniq_ecom_b2b_inv_site_order UNIQUE (site_id, order_id),
						CONSTRAINT chk_ecom_b2b_inv_paid CHECK (paid_minor >= 0),
						CONSTRAINT chk_ecom_b2b_inv_balance CHECK (balance_minor >= 0)
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_inv_company_state ON %s.ecommerce_b2b_invoices (site_id, company_id, state, due_at)', $q));
		$this->addSql(sprintf("CREATE INDEX IF NOT EXISTS idx_ecom_b2b_inv_overdue ON %s.ecommerce_b2b_invoices (due_at) WHERE state IN ('issued', 'partially_paid', 'overdue')", $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_invoice_payments (
						id BIGSERIAL PRIMARY KEY,
						site_id BIGINT NOT NULL,
						invoice_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_b2b_invoices(id) ON DELETE RESTRICT,
						company_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_b2b_companies(id) ON DELETE RESTRICT,
						amount_minor BIGINT NOT NULL,
						currency_code VARCHAR(3) NOT NULL DEFAULT 'USD',
						method VARCHAR(24) NOT NULL,
						reference VARCHAR(120) DEFAULT NULL,
						idempotency_key VARCHAR(128) NOT NULL,
						recorded_by_user_id BIGINT DEFAULT NULL,
						recorded_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
						notes TEXT DEFAULT NULL,
						CONSTRAINT uniq_ecom_b2b_inv_pay_idem UNIQUE (site_id, idempotency_key),
						CONSTRAINT chk_ecom_b2b_inv_pay_amt CHECK (amount_minor > 0),
						CONSTRAINT chk_ecom_b2b_inv_pay_method CHECK (method IN ('ach', 'wire', 'check', 'card', 'manual', 'credit_memo'))
					)
				SQL,
			$q,
		));
		$this->addSql(sprintf('CREATE INDEX IF NOT EXISTS idx_ecom_b2b_inv_pay_invoice ON %s.ecommerce_b2b_invoice_payments (invoice_id, recorded_at)', $q));

		$this->addSql(sprintf(
			<<<'SQL'
					CREATE TABLE IF NOT EXISTS %1$s.ecommerce_b2b_sequences (
						site_id BIGINT NOT NULL,
						sequence_key VARCHAR(32) NOT NULL,
						next_value BIGINT NOT NULL DEFAULT 1000,
						PRIMARY KEY (site_id, sequence_key)
					)
				SQL,
			$q,
		));
	}

	public function down(Schema $schema): void
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));

		$tables = [
			'ecommerce_b2b_sequences',
			'ecommerce_b2b_invoice_payments',
			'ecommerce_b2b_invoices',
			'ecommerce_b2b_rfq_messages',
			'ecommerce_b2b_rfq_items',
			'ecommerce_b2b_rfqs',
			'ecommerce_b2b_order_meta',
			'ecommerce_b2b_approval_requests',
			'ecommerce_b2b_applications',
			'ecommerce_b2b_company_members',
			'ecommerce_b2b_companies',
		];
		foreach ($tables as $table) {
			$this->addSql(sprintf('DROP TABLE IF EXISTS %s.%s', $q, $table));
		}
	}
}
