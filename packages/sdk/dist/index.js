// packages/sdk/src/client.ts
class IikitiApiError extends Error {
  status;
  body;
  constructor(message, status, body = null) {
    super(message);
    this.name = "IikitiApiError";
    this.status = status;
    this.body = body;
  }
}
var RETRYABLE_STATUSES = new Set([429, 503]);

class IikitiClient {
  baseUrl;
  token;
  siteHost;
  defaultLocale;
  fetchImpl;
  maxRetries;
  constructor(config) {
    if (!config.baseUrl || typeof config.baseUrl !== "string") {
      throw new Error("IikitiClient requires a non-empty baseUrl.");
    }
    this.baseUrl = config.baseUrl.replace(/\/+$/, "");
    this.token = config.token;
    this.siteHost = config.siteHost;
    this.defaultLocale = config.defaultLocale;
    this.fetchImpl = config.fetch ?? globalThis.fetch.bind(globalThis);
    this.maxRetries = Math.max(0, Math.min(3, config.maxRetries ?? 2));
  }
  async getSite(fetchOptions) {
    const { data } = await this.request("/api/delivery/v1/site", {}, fetchOptions);
    return data;
  }
  async getContent(id, params = {}) {
    const { data } = await this.request(`/api/delivery/v1/content/${encodeURIComponent(String(id))}`, {
      locale: params.locale ?? this.defaultLocale,
      include: params.include?.join(",")
    }, params.fetchOptions);
    return data;
  }
  async getContentByPath(path, params = {}) {
    const result = await this.listContent({
      path: path.replace(/^\/+|\/+$/g, ""),
      locale: params.locale,
      include: params.include,
      limit: 1,
      fetchOptions: params.fetchOptions
    });
    return result.items[0] ?? null;
  }
  async listContent(params = {}) {
    const { data, headers } = await this.request("/api/delivery/v1/content", {
      locale: params.locale ?? this.defaultLocale,
      path: params.path,
      type: params.type,
      parent: params.parent !== undefined ? String(params.parent) : undefined,
      term: params.term,
      updatedSince: params.updatedSince,
      cursor: params.cursor,
      limit: params.limit !== undefined ? String(params.limit) : undefined,
      include: params.include?.join(",")
    }, params.fetchOptions);
    const items = Array.isArray(data) ? data : data.member ?? data["hydra:member"] ?? [];
    const nextCursor = headers.get("X-Iikiti-Next-Cursor") || null;
    return { items, nextCursor };
  }
  async* iterateContent(params = {}) {
    let cursor;
    do {
      const page = await this.listContent({ ...params, cursor });
      for (const item of page.items) {
        yield item;
      }
      cursor = page.nextCursor ?? undefined;
    } while (cursor);
  }
  async getAsset(id, fetchOptions) {
    const { data } = await this.request(`/api/delivery/v1/assets/${encodeURIComponent(String(id))}`, {}, fetchOptions);
    return data;
  }
  async getAssets(ids, fetchOptions) {
    const unique = Array.from(new Set(ids.map((id) => String(id).trim()).filter(Boolean)));
    if (unique.length === 0)
      return [];
    const { data } = await this.request("/api/delivery/v1/assets", { ids: unique.join(",") }, fetchOptions);
    return Array.isArray(data) ? data : data.member ?? data["hydra:member"] ?? [];
  }
  async getTaxonomies(fetchOptions) {
    const { data } = await this.request("/api/delivery/v1/taxonomies", {}, fetchOptions);
    return Array.isArray(data) ? data : data.member ?? data["hydra:member"] ?? [];
  }
  async getTaxonomy(slug, fetchOptions) {
    const { data } = await this.request(`/api/delivery/v1/taxonomies/${encodeURIComponent(slug)}`, {}, fetchOptions);
    return data;
  }
  async getMenus(params = {}) {
    const { data } = await this.request("/api/delivery/v1/menus", { locale: params.locale ?? this.defaultLocale }, params.fetchOptions);
    return Array.isArray(data) ? data : data.member ?? data["hydra:member"] ?? [];
  }
  async getMenu(slug, params = {}) {
    const { data } = await this.request(`/api/delivery/v1/menus/${encodeURIComponent(slug)}`, { locale: params.locale ?? this.defaultLocale }, params.fetchOptions);
    return data;
  }
  async getMenuByLocation(location, params = {}) {
    const { data } = await this.request(`/api/delivery/v1/menus/location/${encodeURIComponent(location)}`, { locale: params.locale ?? this.defaultLocale }, params.fetchOptions);
    return data;
  }
  async getPreviewContent(params) {
    const headers = {};
    const query = {
      locale: params.locale ?? this.defaultLocale
    };
    if (params.token) {
      headers["X-Iikiti-Preview-Token"] = params.token;
    } else if (params.tokenId && params.expiration !== undefined && params.hash) {
      query.tokenId = params.tokenId;
      query._expiration = String(params.expiration);
      query._hash = params.hash;
    } else {
      throw new Error("getPreviewContent requires either token (prv_...) or { tokenId, expiration, hash }.");
    }
    const mergedHeaders = new Headers(params.fetchOptions?.headers);
    for (const [k, v] of Object.entries(headers)) {
      mergedHeaders.set(k, v);
    }
    const { data } = await this.request("/api/delivery/v1/preview", query, {
      ...params.fetchOptions,
      cache: "no-store",
      headers: mergedHeaders
    }, false);
    return data;
  }
  async graphql(query, variables, fetchOptions) {
    const headers = this.buildHeaders(fetchOptions?.headers, true);
    headers.set("Content-Type", "application/json");
    const res = await this.fetchImpl(`${this.baseUrl}/api/graphql`, {
      ...fetchOptions,
      method: "POST",
      headers,
      body: JSON.stringify({ query, variables })
    });
    const payload = await res.json().catch(() => null);
    if (!res.ok) {
      throw new IikitiApiError(`GraphQL request failed with HTTP ${res.status}`, res.status, payload);
    }
    if (payload?.errors?.length) {
      throw new IikitiApiError(payload.errors.map((e) => e.message).join("; "), res.status, payload.errors);
    }
    return payload?.data ?? {};
  }
  async request(path, query, fetchOptions, includeAuth = true) {
    const url = new URL(`${this.baseUrl}${path}`);
    for (const [key, value] of Object.entries(query)) {
      if (value !== undefined && value !== "") {
        url.searchParams.set(key, value);
      }
    }
    const method = (fetchOptions?.method ?? "GET").toUpperCase();
    const isIdempotent = method === "GET" || method === "HEAD";
    const headers = this.buildHeaders(fetchOptions?.headers, includeAuth);
    let attempt = 0;
    while (true) {
      const res = await this.fetchImpl(url.toString(), {
        ...fetchOptions,
        method,
        headers
      });
      if (res.ok) {
        const data = await res.json();
        return { data, headers: res.headers };
      }
      if (isIdempotent && RETRYABLE_STATUSES.has(res.status) && attempt < this.maxRetries) {
        attempt += 1;
        const retryAfter = Number(res.headers.get("Retry-After"));
        const delayMs = Number.isFinite(retryAfter) && retryAfter > 0 ? Math.min(retryAfter * 1000, 5000) : 150 * 2 ** (attempt - 1);
        await new Promise((resolve) => setTimeout(resolve, delayMs));
        continue;
      }
      const body = await res.json().catch(() => null);
      throw new IikitiApiError(`Delivery API request failed with HTTP ${res.status}`, res.status, body);
    }
  }
  buildHeaders(existing, includeAuth) {
    const headers = new Headers(existing);
    if (!headers.has("Accept")) {
      headers.set("Accept", "application/json");
    }
    if (includeAuth && this.token && !headers.has("Authorization")) {
      headers.set("Authorization", `Bearer ${this.token}`);
    }
    if (this.siteHost && !headers.has("X-SITE-HOST")) {
      headers.set("X-SITE-HOST", this.siteHost);
    }
    return headers;
  }
}
function createIikitiClient(config) {
  return new IikitiClient(config);
}
export {
  IikitiApiError,
  IikitiClient,
  createIikitiClient
};
