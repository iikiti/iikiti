# Hybrid & Semantic Search (`iikiti-semantic-search`)

`iikiti-semantic-search` is an optional, first-party opt-in plugin (`scope: application`, `activation_mode: opt_in`) that enhances iikiti CMS's PostgreSQL `tsvector` full-text search with `pgvector` semantic similarity search combined via **Reciprocal Rank Fusion (RRF)**.

It allows visitors and administrators to find CMS pages (including published block-editor text) and DAM assets (PDF/text `extracted_text`, titles, alt text, captions, tags, folders, and opt-in AI image captions) conceptually—for example `"team retreat outdoor photos"` or `"refund policy"`.

---

## 1. Architecture Overview

```
Query ──▶ SearchService
            ├── mode=lexical ───────────────────────▶ PostgreSQLSearchEngine (tsvector + GIN)
            └── mode=hybrid|semantic
                  ├── Engine = postgresql_hybrid ──▶ HybridPostgreSQLSearchEngine
                  └── Engine = postgresql (admin) ─▶ HybridSearchSubscriber (SearchEvents::SEARCH)
                        │
                        ▼
                  HybridSearchExecutor
                    ├── Guard checks: plugin active + pgvector ready + provider configured
                    │     (any failure transparently falls back to PostgreSQL lexical FTS)
                    ├── QueryEmbeddingCache ──▶ EmbeddingProviderInterface (OpenAI / Ollama / Gemini)
                    └── Single SQL CTE query:
                          ├── lexical_candidates  (search_{slug}.search_vector @@ tsquery)
                          ├── semantic_candidates (search_embeddings HNSW/halfvec cosine)
                          └── FULL OUTER JOIN + RRF score:
                                w_lex / (k + rank_lex) + w_vec / (k + rank_vec)
```

### Sidecar Storage (`search_embeddings`)
Embeddings are stored in a dedicated `{schema}.search_embeddings` table rather than inside `search_{slug}` lexical tables:
- Rebuilding lexical FTS never discards paid embeddings for unchanged content (`content_hash` skip).
- Switching embedding providers or dimensions does not disrupt lexical search.
- Multi-chunk documents are indexed up to `maxChunksPerObject` and aggregated by minimum cosine distance per object.

---

## 2. Prerequisites & Installation

### Installing `pgvector` on PostgreSQL
Install the `pgvector` package matching your PostgreSQL major version on your database server (for example `pgvector` / `postgresql18-pgvector` on openSUSE/RHEL or `postgresql-18-pgvector` on Debian/Ubuntu).

If `pgvector` is not yet installed, all searches **automatically and transparently fall back** to PostgreSQL lexical full-text search (`degraded: true` in admin diagnostics).

### Enabling the Plugin
```bash
php bin/console iikiti:plugin:enable iikiti-semantic-search
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console cache:clear
```

Initialize the `vector` extension, `search_embeddings` table, and partial HNSW/halfvec index:
```bash
php bin/console iikiti:search:embeddings:init
```

If using local/LAN endpoints (such as Ollama on `127.0.0.1:11434`), ensure `SEMANTIC_SEARCH_ALLOW_PRIVATE_ENDPOINTS=true` is exported in **both** your web/PHP-FPM environment and your async Messenger worker processes. Without it, all public endpoints must use `https://`.

---

## 3. Provider Configuration & Environment Variables

Configure via **Admin → Semantic Search** (`/semantic-search`, requires global `ROLE_SUPER_ADMIN` / `ROLE_SYSTEM`) or environment variables:

| Variable | Default | Description |
|---|---|---|
| `SEMANTIC_SEARCH_PROVIDER` | `openai` | Default provider (`openai`, `ollama`, `gemini`). |
| `SEMANTIC_SEARCH_ENDPOINT` | *(preset)* | Custom base URL (e.g. Azure OpenAI, vLLM, LiteLLM, LM Studio). |
| `SEMANTIC_SEARCH_MODEL` | *(preset)* | Embedding model (`text-embedding-3-small`, `nomic-embed-text`, `gemini-embedding-001`). |
| `SEMANTIC_SEARCH_DIMENSIONS` | *(preset)* | Output vector dimensions (`64`–`4000`; `2001`–`4000` uses `halfvec` HNSW on pgvector >= 0.7). |
| `SEMANTIC_SEARCH_API_KEY` | *(empty)* | Fallback API key when not saved via encrypted `SecretsApi` in Admin UI. |
| `SEMANTIC_SEARCH_TIMEOUT_MS` | `2500` | Query-time embedding request timeout in milliseconds. |
| `SEMANTIC_SEARCH_ALLOW_PRIVATE_ENDPOINTS` | `false` | Set `true` to permit loopback/private/LAN endpoints (e.g., local Ollama on `127.0.0.1:11434`). |

API keys saved in the Admin UI are encrypted at rest through `SecretsApi` (`plugin.iikiti-semantic-search.api_key`) and never returned in API responses. All outbound HTTP requests disable HTTP redirects (`max_redirects = 0`) and enforce SSRF host/IP/DNS validation.

---

## 4. Privacy & Opt-In DAM Visual Captioning

- **Private / Sensitive Exclusions:** Sensitive CMS object types (`user`, `apitoken`, `site`, `application`) are always excluded from external embedding payloads. Frontend indexes never embed private or expired `make_private` DAM assets; internal/admin indexes skip private assets by default unless **Allow embedding text from private/expired DAM assets** (`embedPrivateAssets`) is explicitly enabled.
- **Metadata-First DAM Indexing:** By default, DAM assets are embedded using **local metadata and extracted text only** (`asset_title`, `asset_original_name`, `default_alt`, `default_caption`, `description`, `tags`, folder name, and `extracted_text`). No image bytes ever leave your server.

If you want conceptual search over untagged photos:
1. Enable **Opt-In DAM Image Captioning** in **Admin → Semantic Search** (requires Sudo Mode / `ROLE_SUPER_ADMIN`, and enable the `semantic-image-caption` workflow seeded by migration `Version20261129010000`).
2. Private and expired `make_private` assets are still skipped unless **Also send private/expired DAM images** (`captionPrivateAssets`) is explicitly enabled.
3. The processor prefers a generated raster thumbnail variant (JPEG/PNG/WebP/GIF, `<= 1024px`, `<= 2 MB`), falling back to the source raster image (`<= 2 MB`) when no thumbnail exists (such as external assets), stores a concise factual description in `ai_visual_caption`, and triggers async re-embedding.

---

## 5. HTTP Query APIs

| Endpoint | Auth | Description |
|---|---|---|
| `GET /api/search` | Public / Guest token (rate-limited: 30 req/min/IP) | Site-scoped search (`q`, `mode=hybrid\|lexical\|semantic`, `limit`, `offset`, `highlight`, allowlisted `filters[...]`). |
| `GET /api/search/autocomplete` | Public / Guest token | Site-scoped prefix suggestions (`q`, `limit`). |
| `GET /api/admin/search/query` | `ROLE_ADMIN` | Admin search (`q`, `slug`, `mode`, `debug=1` for RRF/lexical/semantic scores; `degradedReason` is returned to global admins only; site-scoped for site admins, cross-site for global admins). |
| `GET/PUT /api/admin/plugins/iikiti-semantic-search/config` | Global Admin (`PUT` requires Sudo Mode) | Read/update semantic search configuration and per-index embedding coverage. |
| `POST /api/admin/plugins/iikiti-semantic-search/test` | Global Admin + Sudo Mode | Probe `pgvector` and execute a live embedding health check. |
| `POST /api/admin/plugins/iikiti-semantic-search/backfill` | Global Admin + Sudo Mode | Initialize vector schema, optionally prune stale model chunks, and queue async embedding backfill. |

---

## 6. CLI Commands & Async Queue

Background embedding jobs use the `semantic_search` Messenger transport. Run a worker in production:
```bash
php bin/console messenger:consume semantic_search --time-limit=3600
```

CLI management commands:
```bash
# Inspect pgvector state, provider config, and per-index coverage
php bin/console iikiti:search:embeddings:status

# Create vector extension, search_embeddings table, and partial HNSW index
php bin/console iikiti:search:embeddings:init

# Queue async embedding backfill (or pass --sync for inline CLI execution)
php bin/console iikiti:search:embeddings:backfill frontend
php bin/console iikiti:search:embeddings:backfill --sync --batch-size=25

# Remove orphaned embeddings (and optionally embeddings from old models)
php bin/console iikiti:search:embeddings:prune --all-models
```

---

## 7. Query Merchandising Integration

`iikiti-semantic-search` automatically honors core **Search Query Merchandising Rules** configured under **Admin → Search → Merchandising** on non-admin indexes:

- **Typo overrides:** Applied before calling `QueryEmbeddingCache::getQueryEmbedding()` so embeddings match the canonical query.
- **Synonyms:** Lexical `tsquery` expansion applies in `hybrid` mode (and semantic headline highlighting when `highlight=true`); one-way target terms are appended to `semanticQuery` (capped at 500 chars). In pure `semantic` mode with `highlight=false`, lexical `tsquery` parameters are omitted cleanly.
- **Boost / demote / hide / pin:** Multipliers apply directly to final `rrf_score` (hybrid) and `sem_score` (semantic); hidden and eligible pinned targets are excluded in both `lexical_candidates` and `semantic_candidates` CTEs via the shared security/filter clause.
- **Graceful fallback:** When hybrid/semantic execution degrades to lexical FTS, the active merchandising plan is preserved automatically.
