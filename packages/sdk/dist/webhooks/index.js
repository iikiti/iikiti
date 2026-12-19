// packages/sdk/src/webhooks/index.ts
function bytesToBase64(bytes) {
  let binary = "";
  for (let i = 0;i < bytes.length; i += 1) {
    binary += String.fromCharCode(bytes[i]);
  }
  return btoa(binary);
}
function decodeWebhookSecret(secret) {
  if (secret.startsWith("whsec_")) {
    try {
      const binary = atob(secret.slice(6));
      const out = new Uint8Array(binary.length);
      for (let i = 0;i < binary.length; i += 1) {
        out[i] = binary.charCodeAt(i);
      }
      return out;
    } catch {
      return null;
    }
  }
  return new TextEncoder().encode(secret);
}
function timingSafeEqualString(a, b) {
  if (a.length !== b.length)
    return false;
  let diff = 0;
  for (let i = 0;i < a.length; i += 1) {
    diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
  }
  return diff === 0;
}
function getHeader(headers, name) {
  if (typeof headers.get === "function") {
    return headers.get(name) ?? "";
  }
  const record = headers;
  const lower = name.toLowerCase();
  for (const [k, v] of Object.entries(record)) {
    if (k.toLowerCase() === lower) {
      return Array.isArray(v) ? v[0] ?? "" : v ?? "";
    }
  }
  return "";
}
async function verifyIikitiWebhook(rawBody, headers, secret, toleranceSeconds = 300, nowUnixSeconds = Math.floor(Date.now() / 1000)) {
  const id = getHeader(headers, "webhook-id");
  const ts = getHeader(headers, "webhook-timestamp");
  const sigHeader = getHeader(headers, "webhook-signature");
  if (!id || !ts || !sigHeader || !secret)
    return false;
  if (!/^\d+$/.test(ts))
    return false;
  const timestamp = Number(ts);
  if (!Number.isSafeInteger(timestamp))
    return false;
  if (Math.abs(nowUnixSeconds - timestamp) > toleranceSeconds)
    return false;
  const rawKey = decodeWebhookSecret(secret);
  if (!rawKey || rawKey.length === 0)
    return false;
  try {
    const cryptoKey = await crypto.subtle.importKey("raw", rawKey.buffer, { name: "HMAC", hash: "SHA-256" }, false, ["sign"]);
    const payload = new TextEncoder().encode(`${id}.${ts}.${rawBody}`);
    const signature = new Uint8Array(await crypto.subtle.sign("HMAC", cryptoKey, payload));
    const expected = `v1,${bytesToBase64(signature)}`;
    return sigHeader.split(/\s+/).filter(Boolean).some((token) => timingSafeEqualString(token, expected));
  } catch {
    return false;
  }
}
export {
  verifyIikitiWebhook
};
