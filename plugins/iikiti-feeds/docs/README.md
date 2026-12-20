# iikiti RSS & Podcast Feeds (`iikiti-feeds`)

The `iikiti-feeds` plugin (`activation_mode: default_on`, `scope: site`) provides standards-compliant RSS 2.0, Atom 1.0, and Apple Podcasts / Podcasting 2.0 feeds with flexible content mapping.

## Public Endpoints (Fixed Prefixes)
- `GET/HEAD /feed.xml`: Default site RSS 2.0 feed (`application/rss+xml; charset=UTF-8`).
- `GET/HEAD /atom.xml`: Default site Atom 1.0 feed (`application/atom+xml; charset=UTF-8`).
- `GET/HEAD /feeds/{slug}.xml`: Named `FeedDefinition` (RSS 2.0 or Atom 1.0).
- `GET/HEAD /podcasts/{slug}.xml`: Named `PodcastShow` with `xmlns:itunes` and `xmlns:podcast` tags, audio enclosures, and built-in Apple Podcasts validation.

## Head Autodiscovery & Admin
- `FeedsPageRenderContributor` emits `<link rel="alternate" type="application/rss+xml">` and `application/atom+xml` tags in `<head>` when active.
- Admin screen available at `/admin/feeds` (`FeedsManager`).
