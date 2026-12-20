# CDN Provider Plugins

Each CDN provider is packaged as an opt-in, site-scoped first-party plugin under `plugins/`:

| Plugin | Provider key | Tag header | Config / Secret |
|---|---|---|---|
| `iikiti-cdn-cloudflare` | `cloudflare` | `Cache-Tag` | `zoneId` (32-char hex) / Cloudflare API token (*Cache Purge* permission only) |
| `iikiti-cdn-fastly` | `fastly` | `Surrogate-Key` | `serviceId`, `softPurge` / `Fastly-Key` |
| `iikiti-cdn-varnish` | `varnish` | `xkey` | `softPurge`, `secretHeaderName` / optional shared secret; endpoints from `IIKITI_VARNISH_PURGE_ENDPOINTS` env var only |
| `iikiti-cdn-webhook` | `webhook` | configurable | HTTPS `url` (SSRF-validated, no redirects) / Standard Webhooks signing secret |

## Sample Varnish VCL Snippet

```vcl
import xkey;

sub vcl_recv {
    if (req.method == "PURGE") {
        if (req.http.X-Varnish-Purge-Secret != "CHANGE_ME") {
            return (synth(403, "Forbidden"));
        }
        if (req.http.xkey-softpurge) {
            set req.http.n-gone = xkey.softpurge(req.http.xkey-softpurge);
            return (synth(200, "Soft-purged " + req.http.n-gone + " objects"));
        }
        if (req.http.xkey-purge) {
            set req.http.n-gone = xkey.purge(req.http.xkey-purge);
            return (synth(200, "Purged " + req.http.n-gone + " objects"));
        }
        return (purge);
    }
    if (req.http.Cookie ~ "PHPSESSID=" || req.url ~ "^/(admin|api|_editor|_preview)") {
        return (pass);
    }
}

sub vcl_deliver {
    unset resp.http.xkey;
}
```
