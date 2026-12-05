# Production Telemetry (`iikiti-telemetry`)

`iikiti-telemetry` is an **opt-in**, application-scoped plugin (`activation_mode: opt_in`) that serves two independent purposes:

1. **Installer-owned production observability (OTLP push):** Exports production equivalents of the dev Web Profiler signals (Fiber, Business API, WAF, Response Composition, Cache), Messenger throughput/queue depth, and plugin-contributed runtime metrics over **OTLP/HTTP** (delta temporality, protobuf) to a local OpenTelemetry Collector.
2. **Opt-in anonymous product telemetry (periodic report):** Sends a daily (or weekly) anonymous installation and coarse runtime-health summary to a remote iikiti server when explicitly enabled by an administrator in the Admin UI.

Both purposes are **disabled by default** and operate independently.

---

## Installation & Requirements

The OpenTelemetry packages (`open-telemetry/sdk`, `open-telemetry/exporter-otlp`, `nyholm/psr7`) are included in the root `composer.json`. For higher throughput in production, installing the `ext-protobuf` PHP extension is recommended (falls back to pure-PHP `google/protobuf` otherwise).

Enable the plugin and run its database migration (API runtime):

```bash
php bin/console iikiti:plugin:enable iikiti-telemetry
php bin/console doctrine:migrations:migrate
```

---

## Purpose 1: OTLP Metrics Export

### Configuration (Environment Variables)

| Variable | Default | Description |
|---|---|---|
| `TELEMETRY_ENABLED` | `false` | Master kill switch. On DB-free `consumer` nodes, this alone controls OTLP export; on `api` nodes, both `TELEMETRY_ENABLED=true` and plugin activation are required. |
| `TELEMETRY_OTLP_ENDPOINT` | `http://127.0.0.1:4318` | Base OTLP/HTTP endpoint (`/v1/metrics` is appended automatically). Must be `http(s)` with a host and no userinfo, query, or fragment. |
| `TELEMETRY_OTLP_HEADERS` | *(empty)* | Optional comma-separated `Key=Value` headers for authenticated Collectors. Never logged or returned by the API. Rejected over plain `http://` to non-loopback hosts. |
| `TELEMETRY_EXPORT_TIMEOUT_MS` | `250` | Hard per-request export timeout (`50`–`5000` ms) with `0` retries and `0` redirects. |
| `TELEMETRY_QUEUE_SAMPLE_INTERVAL` | `30` | Seconds between Messenger queue-depth samples (`5`–`3600` s), throttled per host on non-consumer nodes. |
| `TELEMETRY_WORKER_FLUSH_INTERVAL` | `15` | Seconds between CLI Messenger worker metric flushes (`5`–`300` s). |
| `TELEMETRY_SITE_ATTRIBUTE` | `false` | Opt-in to include `iikiti.site_id` on HTTP server and firewall metrics. |

### Metric Catalogue

| Instrument | Type | Unit | Attributes |
|---|---|---|---|
| `http.server.request.duration` | Histogram | `s` | `http.request.method`, `http.route`, `http.response.status_code`, optional `iikiti.site_id` |
| `iikiti.business_api.request.duration` | Histogram | `s` | `http.request.method`, `iikiti.api.route`, `http.response.status_code`, `error.type` |
| `iikiti.fiber.http.request.duration` | Histogram | `s` | `http.request.method`, `iikiti.http.target` (`internal` \| `external`), `http.response.status_code` |
| `iikiti.fiber.group.saturation` | Histogram | `1` | *(none)* |
| `iikiti.fiber.group.work.duration` | Histogram | `s` | *(none)* |
| `iikiti.fiber.group.wait.duration` | Histogram | `s` | *(none)* |
| `iikiti.fiber.task.failures` | Counter | `{task}` | *(none)* |
| `iikiti.cache.lookups` | Counter | `{lookup}` | `iikiti.cache.name` (`rendered_fragments` \| `database_query`), `iikiti.cache.result` (`hit` \| `miss`) |
| `iikiti.response.compositions` | Counter | `{composition}` | `iikiti.composition.format` |
| `iikiti.response.composition.fragments` | Histogram | `{fragment}` | `iikiti.composition.format` |
| `iikiti.firewall.evaluations` | Counter | `{evaluation}` | `iikiti.firewall.result` (`pass` \| `report` \| `deny`), `iikiti.firewall.reason`, optional `iikiti.site_id` |
| `messaging.queue.depth` | Gauge | `{message}` | `messaging.destination.name` |
| `iikiti.messenger.messages` | Counter | `{message}` | `messaging.destination.name`, `outcome` (`handled` \| `failed`) |
| `iikiti.messenger.handling.duration` | Histogram | `s` | `messaging.destination.name`, `outcome` (`handled` \| `failed`) |

**Database cache caveats:** `MeteredResultCachePool` wraps only `DoctrineResultCacheStrategy::setResultCache()`, so shared `cache.database` traffic (generation keys, presence, audit, embeds) is excluded. Note that DBAL can hit a cache item while missing its inner key, and queries using the global ORM `result_cache_driver` without `setResultCache()` are not metered.

### Stream Identity & Sample OpenTelemetry Collector Config

Each PHP-FPM worker emits a distinct monotonic delta stream using `service.instance.id = "{hostname}:{pid}"`. The Collector converts delta streams into cumulative Prometheus series via `deltatocumulative`. Note that this creates one series set per active worker × host (recycled by `pm.max_requests`), bounded by `max_stale` / `metric_expiration`.

```yaml
receivers:
  otlp:
    protocols:
      http:
        endpoint: 127.0.0.1:4318

processors:
  deltatocumulative:
    max_stale: 5m
  batch:
    timeout: 5s

exporters:
  prometheus:
    endpoint: 0.0.0.0:9464
    metric_expiration: 5m

service:
  pipelines:
    metrics:
      receivers: [otlp]
      processors: [deltatocumulative, batch]
      exporters: [prometheus]
```

**Example PromQL queries** (aggregate `without(service_instance_id)`):
- **WAF block rate:** `sum without(service_instance_id)(rate(iikiti_firewall_evaluations_total{iikiti_firewall_result="deny"}[5m])) / sum without(service_instance_id)(rate(http_server_request_duration_seconds_count[5m]))`
- **Cache hit ratio:** `sum without(service_instance_id)(rate(iikiti_cache_lookups_total{iikiti_cache_result="hit"}[5m])) / sum without(service_instance_id)(rate(iikiti_cache_lookups_total[5m]))`
- **Queue depth:** `max by (messaging_destination_name)(last_over_time(messaging_queue_depth[1m]))`

Verify connectivity with:

```bash
php bin/console iikiti:telemetry:check
```

**Collector outage runbook:** Export runs post-response (`kernel.terminate` priority `-2048`) with `0` retries and a `250 ms` timeout, and logs at most one warning per minute per process. During a prolonged Collector outage, lower `TELEMETRY_EXPORT_TIMEOUT_MS` (down to `50`) or set `TELEMETRY_ENABLED=false`.

---

## Purpose 2: Opt-In Anonymous Product Telemetry

Administrators can opt in from **Settings → Telemetry** (`/settings/telemetry`) or via `PUT /api/admin/telemetry/settings` (`ROLE_ADMIN`).

- **Payload contents:** random UUIDv4 `install_id`, `iikiti_version`, `php_version`, `db_platform`, `os_family`, active plugin slugs, coarse entity counts (`sites`, `pages`, `users`), 24h/7d bucketed latency/count summaries from `telemetry_daily_rollups`, and sanitized plugin contributions. **Never** includes hostnames, URLs, paths, IPs, emails, site names, or user IDs.
- **Transparency:** Inspect the exact payload before sending via `GET /api/admin/telemetry/report-preview` or:

```bash
php bin/console iikiti:telemetry:report --dry-run
```

- **Remote endpoint:** Configured via `TELEMETRY_REMOTE_REPORT_ENDPOINT` (HTTPS required for non-loopback hosts). If unset, scheduled and manual sends return `skipped_no_endpoint` cleanly.
- **Schedule:** Toggling anonymous reporting ON in Settings upserts global `BatchSchedule` entries (`telemetry.anonymous_report` and `telemetry.prune_rollups` with 14-day retention), which run automatically via `DefaultScheduleProvider` (`scheduler_default`) and `BackgroundQueueRunner`.

---

## Plugin Telemetry API (for Other Plugins)

Other plugins can contribute telemetry using core `iikiti\CMS\Telemetry\*` contracts with zero dependency on `iikiti-telemetry` or the OpenTelemetry SDK:

1. **Runtime metrics (OTLP):** Implement `iikiti\CMS\Telemetry\PluginMetricProviderInterface` (`#[AutoconfigureTag('iikiti.telemetry.metric_provider')]`) returning `PluginMetricDefinition`s (`iikiti.plugin.<slug>.<name>`, max 16 metrics/plugin, max 4 attributes/metric), and inject `iikiti\CMS\Telemetry\RuntimeMetrics` to call `recordPluginCounter()` / `recordPluginHistogram()`. Unregistered attributes and PII/IPs/URLs are stripped/collapsed by `AttributeSanitizer`.
2. **Anonymous report stats:** Implement `iikiti\CMS\Telemetry\AnonymousTelemetryContributorInterface` (`#[AutoconfigureTag('iikiti.telemetry.anonymous_contributor')]`) returning a flat key-value map (`<= 20` scalar keys, no nested arrays or PII).
