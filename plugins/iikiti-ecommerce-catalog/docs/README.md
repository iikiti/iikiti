# `iikiti-ecommerce-catalog` — iikiti E-Commerce Catalog

Product DbObject subtype (simple, configurable, virtual/downloadable, bundle), purchasable SKU variants, typed attributes, core Taxonomy integration, faceted filtering, and storefront Twig templates.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-catalog --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`

## Capabilities

- `services`
- `routes`
- `doctrine_mappings`

## Related Documentation

- [E-Commerce Suite Guide](../../iikiti-ecommerce-core/docs/README.md)

## Cross-Entity Dependency & Impact Graph

Registers `ProductReferenceContributor` and `ProductEntityDescriptorResolver` (`sourceType`/`targetType`: `product`) to track featured DAM assets, description links, and `/products/{slug}` resolution. The Admin UI exposes a **Used By** inspection trigger using `ImpactGraphModal` from `@iikiti/ui`. See `docs/dependency-impact-graph.md`.
