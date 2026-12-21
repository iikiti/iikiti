# `iikiti-ecommerce-b2b` — B2B Accounts, RFQ, Net Terms & PO Checkout

Adds organization/company accounts with multi-buyer roles (`admin`, `approver`, `buyer`, `finance`), spending and approval thresholds, wholesaler onboarding applications, Request-for-Quote (RFQ) workflows convertible to orders, Net-30/60 AR invoicing with PO numbers, and a bounded synchronous quick-order SKU/CSV pad.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`
- **Dependencies:** `iikiti-ecommerce-core`, `iikiti-ecommerce-catalog`, `iikiti-ecommerce-promotions`, `iikiti-ecommerce-checkout`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-b2b --site=<site-id>
```

## Key Features & Workflows

- **Company & Multi-Buyer Accounts**: Buyers inherit their active `B2bCompany`'s B2B-eligible `AccountType` (`segment` `b2b` or `any`). Each user belongs to at most one company per site (`uniq_ecom_b2b_member_site_user`).
- **Pre-Order Approval Thresholds**: Orders exceeding a buyer's `approval_threshold_minor` or `monthly_spending_limit_minor` are held as a pending `B2bPurchaseApproval` (HTTP `202`) *before* `Order` creation or inventory reservation. Approvals honor frozen snapshot pricing until `expires_at` and prohibit buyer self-approval.
- **RFQ Workflow**: Supports draft, submit, seller quoting (`quoted_unit_price_minor`), revision requests, internal seller-only notes (`is_internal = true`), buyer acceptance, and atomic single conversion to an order using locked quoted prices.
- **Net-30/60 Terms & AR Ledger**: Guarded SQL credit debit fails closed on credit exhaustion (`409 credit_limit_exceeded`). Net-Terms orders enter `awaiting_payment` with a `B2B-INV-` invoice. Partial/full payments are idempotent, reject overpayments, and settle `Order::$paidAt` independently of fulfillment state (`confirm_payment` fires only when `order.state === 'awaiting_payment'`).
- **Quick-Order SKU/CSV Pad**: Prefix SKU lookup (`/quick-order/sku-lookup`), UTF-8 CSV validation (max 512 KB, 500 rows, formula-injection neutralized), and synchronous batch submit to cart or RFQ.
- **Customer Portal Integration**: Detected at runtime via `PortalCapabilityResolver::resolve()['ecommerceB2b']` with blocks `portal_b2b_company`, `portal_b2b_approvals`, `portal_b2b_rfqs`, `portal_b2b_invoices`, and `portal_b2b_quick_order`.

## Visual Pipelines & Webhooks

Registered triggers (`B2bPipelineProvider` / `B2bWebhookEventProvider`):
`ecommerce.b2b.company_approved`, `ecommerce.b2b.approval_requested`, `ecommerce.b2b.approval_decided`, `ecommerce.b2b.rfq_submitted`, `ecommerce.b2b.rfq_quoted`, `ecommerce.b2b.rfq_converted`, `ecommerce.b2b.invoice_issued`, `ecommerce.b2b.invoice_overdue`, `ecommerce.b2b.invoice_paid`.

Action: `ecommerce.b2b.send_invoice_reminder`.
