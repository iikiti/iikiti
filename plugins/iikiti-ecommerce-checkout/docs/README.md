# `iikiti-ecommerce-checkout` — iikiti E-Commerce Checkout & Orders

Persistent user & guest carts, step-based checkout, jurisdiction tax engine, orders, ecommerce_order & ecommerce_rma Symfony Workflows, async invoices/PDFs, refunds, credit memos, and re-ordering.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-checkout --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`
- `iikiti-ecommerce-catalog`
- `iikiti-ecommerce-inventory`
- `iikiti-ecommerce-promotions`
- `iikiti-ecommerce-payments`
- `iikiti-ecommerce-shipping`

## Capabilities

- `services`
- `routes`
- `doctrine_mappings`

## Privacy & External Endpoints

**Cookies:**
- `iikiti_cart` — Maintains anonymous shopping cart session across page loads.

## Related Documentation

- [E-Commerce Suite Guide](../../iikiti-ecommerce-core/docs/README.md)
