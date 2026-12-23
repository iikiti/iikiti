# Request Firewall

The request firewall evaluates bounded request data on the main `kernel.request`
event after site initialization and before controller execution. It complements
Symfony's authentication and authorization firewalls; it does not replace them.

The core request signatures detect common SQL injection, cross-site scripting,
and path traversal syntax. These signatures and downloaded rules report findings
by default. A matching rule can explicitly choose `deny`. Site policies are
additive: a site can add checks and deny matching requests, but cannot disable or
downgrade a global/core/plugin rule.

`iikiti.security` is dispatched once for each inspected main request, including
requests with no matches. `FirewallSecurityEvent` contains the sanitized finding
IDs/messages, effective `report`/`deny` action, and method/path/site/client-IP
summary. It never contains request bodies, headers, cookies, or upload contents.
Listeners can observe but cannot mutate the firewall decision. Listener
exceptions are logged and contained.

## Site Policy API

Site managers can read or replace the current site's custom rules:

- `GET /api/site/{siteId}/security/firewall/policy`
- `PUT /api/site/{siteId}/security/firewall/policy`

The caller must have `ROLE_SITE_MANAGER` for the current site; the path site ID
must also match the site selected from the request host. Global administrators
inherit this role. A policy is stored on its `Site` object and is limited to
1000 rules. Site rule IDs are local identifiers; the runtime namespaces them by
site ID so they cannot collide with global or downloaded rule IDs.
Site-authored rules are not evaluated on the firewall policy or global pack
status/activation operations, so a broad deny rule cannot lock administrators
out of correcting or rolling back policy. Core and downloaded global rules
continue to run on those operations.

Example policy:

```json
{
  "siteId": 4,
  "rules": [
    {
      "id": "suspicious-comment",
      "name": "Suspicious comment submission",
      "enabled": true,
      "action": "deny",
      "priority": 100,
      "conditions": {
        "all": [
          {
            "condition": "request.match",
            "options": {"target": "method", "operator": "equals", "value": "POST"}
          },
          {
            "any": [
              {
                "condition": "request.match",
                "options": {"target": "field", "name": "comment", "operator": "regex", "value": "<\\s*script\\b"}
              },
              {
                "condition": "request.match",
                "options": {"target": "upload", "operator": "contains", "value": "<script"}
              }
            ]
          }
        ]
      }
    }
  ]
}
```

Groups contain exactly one non-empty `all` (AND) or `any` (OR) list, and may be
nested to eight levels. Each rule is a top-level match; matching rules produce
findings, and any `deny` finding makes the effective action `deny`. Leaves name
a registered condition and supply data-only options. Rule trees are limited to
256 nodes, groups to 64 children, regexes to 4096 bytes, and the complete policy
to 1000 rules; the merged global and site ruleset is capped at 10,000 condition
nodes. Invalid or unknown conditions/options reject a policy update.

The built-in `request.match` condition supports targets `method`, `path`, `uri`,
`ip`, `header`, `cookie`, `query`, `field`, `body`, `upload`, `upload_name`, and
`upload_type`. Operators are `equals`, `contains`, `starts_with`, `ends_with`,
and `regex`; matching is case-insensitive unless `caseSensitive` is true. Named
targets accept `name`. Optional `transformations` run in order and are limited to
`lowercase`, `urlDecode`, `urlDecodeUni`, `htmlEntityDecode`, `removeNulls`, and
`normalizePath`.

## Two-Stage Pipeline

Each main request passes through two stages in `FirewallRequestSubscriber` (ordered after `RouterListener` and `Initializer`, and before `FirewallListener`):

1. **Stage 1 (metadata gate, no body read).** Runs in this order and short-circuits on the first decision:
   IP rules (`FirewallIpRuleStore`, global required > site > global default) → bot classification
   (`FirewallBotDetector`; `challenge` redirects unless a clearance cookie is valid, `/api/*` never
   receives a challenge) → structural DoS limits (`FirewallDosGuard`, 400/413) → pre-auth rate limits
   (`FirewallRateLimiterManager`, 429 with `X-RateLimit-*` and `Retry-After`) → expensive-route concurrency
   (`FirewallAnomalyDetector`, 429 with `Retry-After: 5` when the cap is enforced).
2. **Stage 2 (body-aware WAF).** Runs unless a verified trusted automation has `bypassWaf` set.

Stage-1 denials dispatch `FirewallSecurityEvent` with bounded `stageMetadata` (`ip_action`, `bot`,
`rate_limit`, `dos_status`, `bypass_waf`, `denied_by`). No raw headers, cookies, or bodies are recorded.

`FirewallFeedbackSubscriber` completes the pipeline: post-authentication rate limits (ordered after `FirewallListener`),
rate-limit headers and 4xx error-storm strikes (response), and concurrency-slot release (terminate).

Site-less non-API requests are not evaluated. Site-less `/api/*` traffic uses global rules only.

## Consumer-Mode Protection Policy

In a consumer runtime (`APPLICATION_ROLE=consumer`) the Application and Site tables are not local.
`FirewallProtectionPolicyResolverSelector` therefore delegates to `RemoteFirewallProtectionResolver`,
which calls the API runtime's `POST /api/internal/firewall/resolve`:

- The request body is `{payload, signature}`; `signature` is `HMAC-SHA256(json(payload), kernel.secret)`.
- The API rejects a signature mismatch, a `time` more than 60 seconds from the server clock, or a
  `Host` that is not listed in `IIKITI_CONSUMER_HOSTS`. The response is `Cache-Control: no-store`.
- The API runtime itself uses `LocalFirewallProtectionPolicyResolver` (local stores).

Required setup for a consumer: set `APP_SECRET` to the same value on both runtimes, set
`INTERNAL_API_BASE_URL` to a separate API runtime (targeting the consumer itself returns 503), and list
the consumer host in `IIKITI_CONSUMER_HOSTS` on the API runtime.

## Request-Path Performance

The compiled ruleset is cached in the dedicated `cache.firewall` pool for five
minutes as a safety TTL. Site policy writes invalidate that site's compiled
entries; signed pack activation/rollback clears the compiled pool. Cache misses
validate and compile rules once, so steady-state requests do not query the site
property for firewall rules, read active pack files, sort rules, or revalidate
condition options.
The firewall pool inherits the `cache.app` backend; multi-node deployments
should configure that backend as shared so policy/pack invalidations are visible
to every node. With a local filesystem backend, the five-minute TTL bounds stale
compiled rules on other nodes.

Compiled rules are indexed by request target and named value (for example, a
`header` rule for `x-client-type` is not considered when that header is absent).
Exact equality rules are also checked against a lazy per-request value index,
before a rule becomes an evaluation candidate. Other operators are filtered by
available target/name first. AND/OR short-circuiting remains in effect. Custom
conditions without an index are conservatively retained as candidates; a plugin
may implement `FirewallConditionIndexInterface` to provide safe request-index
keys and a conservative `couldMatchRequest` precheck. An index must never return
false when its condition could still match.

## Request Limits And Responses

The firewall examines the request URL, method, client IP, headers, cookies,
query/form fields, raw non-multipart body, JSON fields, and complete uploaded
file contents. For multipart requests, body conditions include parsed fields
and file contents; PHP does not expose the original multipart framing to this
listener.

Configure deployment limits no higher than the web server/PHP limits:

| Setting | Default | Purpose |
|---------|---------|---------|
| `FIREWALL_ENABLED` | `true` | Enables or disables the entire application-level firewall (Stage 1 and Stage 2 plus feedback). Set `false` for testing or when an external/hardware WAF is in front of the application. When disabled, no firewall events are dispatched and the profiler reports the firewall as disabled |
| `FIREWALL_MAX_INSPECTION_BYTES` | `8388608` | Maximum aggregate bytes inspected per request |
| `FIREWALL_MAX_UPLOADS` | `20` | Maximum files inspected per request |
| `FIREWALL_MAX_INSPECTION_MILLISECONDS` | `5000` | Request inspection and condition-evaluation budget |

JSON bodies larger than 1 MiB, nesting deeper than 32, over 10,000 values, an
unreadable upload, an over-limit request, or exhausted inspection budget are not
passed through: the firewall returns `413`. A rule configured as `deny` returns
`403`. A firewall evaluation/configuration failure returns a generic `503` and
is logged server-side. The firewall runs after PHP has received/spooled uploads;
web-server and PHP request-body limits remain necessary to protect that earlier
stage.

## Plugin Conditions And Events

Services implementing `FirewallConditionInterface` are tagged automatically.
The stable condition name is stored in rule JSON; never store a PHP class name
or expression in a policy. Validate options strictly and respect the shared
inspection deadline during long work:

```php
use iikiti\CMS\Security\Firewall\FirewallConditionInterface;
use iikiti\CMS\Security\Firewall\FirewallRequestContext;

final class AcmeRiskCondition implements FirewallConditionInterface
{
    public function getName(): string
    {
        return 'acme.risk';
    }

    public function validateOptions(array $options): void
    {
        if (array_diff(array_keys($options), ['marker']) !== [] || !is_string($options['marker'] ?? null)) {
            throw new InvalidArgumentException('Invalid Acme risk options.');
        }
    }

    public function matches(array $options, FirewallRequestContext $context): bool
    {
        $context->assertWithinBudget();
        foreach ($context->getValues('query') as $value) {
            if (str_contains($value, $options['marker'])) {
                return true;
            }
        }

        return false;
    }
}
```

Plugins may subscribe to the read-only event with a normal Symfony subscriber:

```php
use iikiti\CMS\Security\Firewall\FirewallSecurityEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class SecurityAuditSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [FirewallSecurityEvent::NAME => 'onSecurity'];
    }

    public function onSecurity(FirewallSecurityEvent $event): void
    {
        // Record finding IDs and the effective action; no raw request data is exposed.
    }
}
```

`FirewallRequestContext` exposes `$fromTrustedProxy` (from `$request->isFromTrustedProxy()`). When the optional `iikiti-geo-routing` plugin is enabled, it registers the `geo.match` condition (`countries`, `regions`, `continents`, `isEu`, `negate`, `matchUnknown` default `false`), which honors `$fromTrustedProxy` for CDN geo headers and falls back to local MaxMind GeoLite2 lookups. Geo-routing admin/settings operations are included in `SITE_POLICY_OPERATIONS` so a misconfigured `geo.match` rule cannot lock administrators out.

## Signed Rule Packs

Core and plugins register trusted sources by implementing
`FirewallRulePackSourceInterface`. The interface supplies a stable source key,
display name, fixed HTTPS envelope URL, and base64 Ed25519 public key. URLs are
not accepted from site policy/API data. Redirects are disabled and downloaded
responses have strict time and size limits.

An envelope is UTF-8 JSON with exactly these fields:

```json
{
	"source": "acme-crs",
	"version": "1.2.0",
  "format": "iikiti-json-v1",
  "sha256": "<lowercase SHA-256 of decoded payload bytes>",
  "signature": "<base64 Ed25519 signature>",
  "payload": "<base64 payload bytes>"
}
```

The detached signature covers the exact byte sequence
`iikiti-firewall-pack-v1\n{source}\n{version}\n{format}\n{sha256}\n{payload}`.
The decoded payload is limited to 8 MiB; the envelope is limited to 12 MiB.

`iikiti-json-v1` payloads have `{"schemaVersion":1,"rules":[...]}`. A
`modsecurity-seclang` payloads are syntax-checked using
`stardothosting/modsecurity-parser` and then converted into the same iikiti JSON
condition model. Parsing is not ModSecurity execution: the converter accepts
only the documented subset and rejects the complete pack if any directive,
variable, operator, transformation, action, or rule cannot be represented.
There is no best-effort skip mode and this is not full OWASP CRS compatibility.

Supported SecLang operators are `@rx`, `@contains`, `@streq`, `@beginsWith`, `@endsWith`, and `@ipMatch` (on `REMOTE_ADDR`). Supported variables are `REQUEST_URI`, `REQUEST_FILENAME`,
`REQUEST_METHOD`, `REMOTE_ADDR`, `REQUEST_HEADERS[:name]`,
`REQUEST_COOKIES[:name]`, `ARGS` (query and form fields), `ARGS_GET`,
`ARGS_POST`, `REQUEST_BODY`, and `FILES_TMP_CONTENT`. Multiple variables are OR
conditions; chained rules are AND conditions; independent rules remain
independent matches. Supported transformations are `t:none`, `t:lowercase`,
`t:urlDecode`, `t:urlDecodeUni`, `t:htmlDecode`, `t:removeNulls`, and
`t:normalizePath`. Supported metadata/actions are `id`, `phase` (1 or 2),
`msg`, `severity`, `tag`, `log`, `nolog`, `pass`, and explicit `deny` with
`chain`. SecLang `block` is rejected because its meaning depends on
`SecDefaultAction`. Includes, `SecAction`, default actions, response phases,
negated/count-based variables, stateful actions, and unsupported syntax reject
the whole pack.

Valid packs are converted and written as immutable version files before a
single atomic active pointer is switched. Invalid signatures, checksums,
versions, syntax, conversion, or IDs leave the prior active version unchanged.
Scheduled refresh accepts semantic versions and refuses automatic downgrades;
the explicit admin activation operation is the rollback path.
Previous versions remain in the protected `var/firewall/rule-packs/` directory.
Global administrators can reactivate a previously validated version with
`POST /api/admin/security/firewall/packs/{key}/activate` and body
`{"key":"acme-crs","version":"1.1.0"}`. Only content previously accepted
from a registered signed provider may be activated.

The core scheduled provider key is `security.firewall.pack_refresh`. Create a
**global** schedule from the Schedules admin screen with options
`{"sources":["acme-crs"]}`; omit/empty `sources` to refresh all registered
providers. Global schedules require a super/system administrator. Plugin source
providers are discovered after plugin activation and container rebuild. Pack
status is available to global admins at `GET /api/admin/security/firewall/packs`.

## Verification And Operations

Run focused tests with:

```sh
vendor/bin/phpunit tests/Security/Firewall
```

After adding/removing providers, rebuild the container and confirm the pack
source appears in the admin status API. Set initial custom actions to `report`,
inspect event findings, and only then opt individual site rules into `deny`.

## Two-Stage Protection Pipeline (IP, Rate Limiting, L7 DoS & Bots/AI)

Incoming requests pass through Stage 1 **before** `FirewallRequestContextFactory`
reads bodies or spools uploads, and Stage 2 evaluates WAF rules only for
requests that clear Stage 1 (unless bypassed by a verified trusted automation):

1. **IP Rules & Active Bans (`FirewallIpRule`, `FirewallIpBan`)**:
   - Canonical IPv4/IPv6 CIDR matching (`IpCidrNormalizer`, `FirewallIpMatcher`, and the `ip.cidr` WAF condition).
   - Strict precedence: `global (required)` > `site` > `global (default)`.
   - Active temporary bans (`firewall_ip_bans`) are mirrored into `cache.firewall` at priority `-1000`.
2. **Bots, AI & Trusted Automations (`FirewallBotCatalog`, `FirewallBotVerifier`, `FirewallBotDetector`)**:
   - Categorizes `search_engine`, `ai_training`, `ai_agent`, `monitoring`, `social_preview`, and `malicious_scanner` user agents with Application (`default`/`required`) and Site overrides (`allow`, `throttle`, `report`, `challenge`, `block`).
   - Defaults allow verified search engines, monitoring, social previews, and user-triggered AI agents, while blocking `ai_training` crawlers and `malicious_scanner` tools.
   - Verifies claimed bot identity via signed bot CIDR feeds (`FirewallBotCidrFeedStore` / `FirewallBotCidrProviderInterface`) and optional bounded cached FCrDNS (`fcrdnsEnabled`, opt-in), flagging unverified impersonators when an active verification source exists.
   - Supports custom trusted automations (`FirewallTrustedAutomation`) via CIDR, constant-time header secret, HMAC-SHA256, or Ed25519 HTTP signature, with HMAC secrets wrapped by `FirewallAutomationKeyring` (`XChaCha20-Poly1305`, supporting legacy secretbox fallback and `iikiti:security:keys:rotate` via `FirewallAutomationKeyRotator`) and header secrets stored as SHA-256 hashes (`FirewallAutomationSecretCipher`). Secrets are never returned in API responses.
   - Supports `FirewallChallengeProviderInterface` and the built-in `CoreProofOfWorkChallengeProvider` (`POST /_firewall/challenge/verify` issuing an IP/UA-bound `iikiti_fw_clearance` cookie) for suspicious HTML browser routes while downgrading `challenge` to `block` on `/api/*`.
3. **Layer 7 DoS & Anomaly Guards (`FirewallDosGuard`, `FirewallAnomalyDetector`, `FirewallAutoBanManager`)**:
   - Pre-inspection bounds on header count/bytes, URI length, query parameters, cookie count/bytes, and route-group `Content-Length` caps (including unexpected bodies on `GET`/`HEAD`).
   - Response-phase 4xx error-storm detection (`401`/`403`/`404`/`422`), bounded expensive-route concurrency slots released on `KernelEvents::TERMINATE`, and strike-based escalating auto-bans (defaulting to `report` mode initially).
4. **Rate Limiting (`FirewallRateLimiterManager`)**:
   - Built with Symfony 8.2 `RateLimiterBuilder` backed by `cache.firewall_ratelimit` and optional `symfony/lock` (`sliding_window`, `token_bucket`, `fixed_window`) across `ip`, `subnet`, `user`, `token`, `ip_and_route`, `bot_identity`, and `site` keys, emitting `X-RateLimit-*` and `Retry-After` headers.
   - Auth/MFA defaults (`/api/auth/login`, `/api/auth/mfa/*`, `/api/auth/session-token`) enforce `throttle` (`429`); broader defaults (`/api/forms/*`, anonymous `/api/*`) ship in `report` mode.
5. **Listener Ordering, Sudo Mode & Lock Serialization**:
   - `FirewallRequestSubscriber` and `FirewallFeedbackSubscriber` use relative `#[AsEventListener]` ordering (`after: RouterListener::class, Initializer::class`, `before: FirewallListener::class`).
   - All firewall mutation APIs (application/site policies, IP rules/imports, bans, trusted automations, and rule-pack activation) enforce Symfony 8.2 Sudo Mode (`IS_AUTHENTICATED_RECENTLY`) via `SudoModeGuard`; rule-pack activation acquires a non-blocking `LockFactory` lock (`409 Conflict` if already in progress).
6. **Consumer Mode & CLI Recovery**:
   - Consumer runtimes resolve policies and IP verdicts via `RemoteFirewallProtectionResolver` -> `POST /api/internal/firewall/resolve` when shared cache is absent.
   - Emergency CLI commands: `iikiti:firewall:ip-allow`, `iikiti:firewall:ip-block`, `iikiti:firewall:ip-list`, `iikiti:firewall:unban`, and `iikiti:firewall:status`.
   - Scheduled maintenance provider `security.firewall.maintenance` purges expired bans and IP rules.

### Protection Management APIs

- **Application Policy (`ROLE_ADMIN`)**: `GET/PUT /api/admin/applications/{applicationId}/firewall/policy`
- **Site Protection (`ROLE_SITE_MANAGER`)**: `GET/PUT /api/site/{siteId}/security/firewall/protection`
- **IP Rules & Bulk Import**: `GET/POST/PUT/DELETE /api/admin/security/firewall/ip-rules*`, `POST /api/admin/security/firewall/ip-rules/import`, `GET/POST/PUT/DELETE /api/site/{siteId}/security/firewall/ip-rules*`
- **Active Bans**: `GET/POST /api/admin/security/firewall/bans`, `DELETE /api/admin/security/firewall/bans/{id}`, `GET/DELETE /api/site/{siteId}/security/firewall/bans*`
- **Bots & Trusted Automations**: `GET /api/admin/security/firewall/bots/catalog`, `GET/POST/PUT/DELETE /api/admin/security/firewall/automations*`, `GET/POST/PUT/DELETE /api/site/{siteId}/security/firewall/automations*`
- **Events & Dry-Run Simulator**: `GET /api/admin/security/firewall/events`, `GET /api/site/{siteId}/security/firewall/events`, `POST /api/admin/security/firewall/simulate`, `POST /api/site/{siteId}/security/firewall/simulate`


## Visitor IP Logging & Background Hostname Resolution

The firewall tracks aggregated visitor IP records per `(site_id, ip_address)` in `firewall_visitors` (including forwarded IP chains up to 8 canonical addresses) and resolves reverse-DNS (PTR) hostnames asynchronously so page rendering is never blocked:

- **Visit-time event (`iikiti.firewall.visitor_seen`, `FirewallVisitorSeenEvent`):** Dispatched synchronously in Stage 1 after static IP blocklist checks, carrying the normalized client IP, IP chain, route metadata, and any previously cached PTR hostname from `cache.firewall_ratelimit`. Listeners can monotonically call `deny()`, `challenge()`, or `recordStrike()`.
- **Post-response persistence (`kernel.terminate`):** `FirewallFeedbackSubscriber` invokes `FirewallVisitorTracker::recordAndScheduleResolution()` after the HTTP response is flushed, using 30-second write-coalescing in `cache.firewall_ratelimit` to prevent L7 flood DB amplification. Non-public IPs are marked `unresolved` without queuing DNS.
- **Background DNS resolution (`firewall_dns` Messenger transport):** `ResolveFirewallVisitorHostnameHandler` performs reverse-DNS (`DnsLookupInterface::reverseLookup()`) and forward confirmation (`forwardLookup()`), updates `firewall_visitors` across all matching IP rows, caches the result in `cache.firewall_ratelimit` (6h resolved / 1h unresolved), and dispatches `iikiti.firewall.hostname_resolved` (`FirewallHostnameResolvedEvent`). Listeners can call `requestBan()` or `requestStrike()` to block malicious hostnames on subsequent visits.
- **Admin API & UI:** `GET /api/admin/security/firewall/visitors` (`ROLE_ADMIN`) and `GET /api/site/{siteId}/security/firewall/visitors` (`ROLE_SITE_MANAGER`) support pagination, search, status filtering, and multi-column `?sort=`, surfaced in the Firewall **Visitors** tab.
