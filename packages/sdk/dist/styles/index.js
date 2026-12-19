// packages/sdk/src/styles/index.ts
var SAFE_WEB_SCHEMES = new Set(["http:", "https:", "mailto:", "tel:"]);
var SAFE_MEDIA_SCHEMES = new Set(["http:", "https:"]);
var CONTROL_OR_BACKSLASH = /[\x00-\x1f\x7f\\]/;
var UNSAFE_CSS_VALUE = /(?:[;{}\\"']|url\s*\(|expression\s*\()/i;
var SAFE_COLOR = /^#[0-9a-fA-F]{3,8}$/;
var CSS_PROPERTY_MAP = {
  display: "display",
  layout: "display",
  flexDirection: "flex-direction",
  justifyContent: "justify-content",
  alignItems: "align-items",
  align: "text-align",
  width: "width",
  height: "height",
  minWidth: "min-width",
  maxWidth: "max-width",
  minHeight: "min-height",
  maxHeight: "max-height",
  aspectRatio: "aspect-ratio",
  margin: "margin",
  padding: "padding",
  gap: "gap",
  rowGap: "row-gap",
  columnGap: "column-gap",
  color: "color",
  fontSize: "font-size",
  fontWeight: "font-weight",
  lineHeight: "line-height",
  textAlign: "text-align",
  backgroundColor: "background-color",
  borderRadius: "border-radius",
  borderWidth: "border-width",
  borderColor: "border-color",
  opacity: "opacity"
};
var REACT_PROPERTY_MAP = {
  display: "display",
  layout: "display",
  flexDirection: "flexDirection",
  justifyContent: "justifyContent",
  alignItems: "alignItems",
  align: "textAlign",
  width: "width",
  height: "height",
  minWidth: "minWidth",
  maxWidth: "maxWidth",
  minHeight: "minHeight",
  maxHeight: "maxHeight",
  aspectRatio: "aspectRatio",
  margin: "margin",
  padding: "padding",
  gap: "gap",
  rowGap: "rowGap",
  columnGap: "columnGap",
  color: "color",
  fontSize: "fontSize",
  fontWeight: "fontWeight",
  lineHeight: "lineHeight",
  textAlign: "textAlign",
  backgroundColor: "backgroundColor",
  borderRadius: "borderRadius",
  borderWidth: "borderWidth",
  borderColor: "borderColor",
  opacity: "opacity"
};
function sanitizeUrl(raw) {
  return sanitizeWithSchemes(raw, SAFE_WEB_SCHEMES, true);
}
function sanitizeMediaUrl(raw) {
  return sanitizeWithSchemes(raw, SAFE_MEDIA_SCHEMES, false);
}
function sanitizeWithSchemes(raw, schemes, allowHash) {
  if (!raw || typeof raw !== "string")
    return "";
  const trimmed = raw.trim();
  if (trimmed === "" || CONTROL_OR_BACKSLASH.test(trimmed))
    return "";
  if (trimmed.startsWith("/") && !trimmed.startsWith("//"))
    return trimmed;
  if (allowHash && trimmed.startsWith("#"))
    return trimmed;
  try {
    const parsed = new URL(trimmed);
    return schemes.has(parsed.protocol.toLowerCase()) ? trimmed : "";
  } catch {
    return "";
  }
}
function sanitizeHexColor(raw) {
  if (!raw || typeof raw !== "string")
    return "";
  const trimmed = raw.trim();
  return SAFE_COLOR.test(trimmed) ? trimmed : "";
}
function blockStyleToCss(style) {
  const base = style?.base;
  if (!base || typeof base !== "object")
    return "";
  const declarations = [];
  for (const [key, rawValue] of Object.entries(base)) {
    const cssProp = CSS_PROPERTY_MAP[key];
    if (!cssProp || rawValue === undefined || rawValue === null)
      continue;
    const value = String(rawValue).trim();
    if (value === "" || UNSAFE_CSS_VALUE.test(value))
      continue;
    if (cssProp === "aspect-ratio" && /^\d+:\d+$/.test(value)) {
      declarations.push(`${cssProp}: ${value.replace(":", " / ")}`);
    } else {
      declarations.push(`${cssProp}: ${value}`);
    }
  }
  return declarations.join("; ");
}
function blockStyleToObject(style) {
  const base = style?.base;
  if (!base || typeof base !== "object")
    return {};
  const out = {};
  for (const [key, rawValue] of Object.entries(base)) {
    const reactProp = REACT_PROPERTY_MAP[key];
    if (!reactProp || typeof rawValue !== "string" && typeof rawValue !== "number")
      continue;
    const valueStr = String(rawValue).trim();
    if (valueStr === "" || UNSAFE_CSS_VALUE.test(valueStr))
      continue;
    out[reactProp] = reactProp === "aspectRatio" && /^\d+:\d+$/.test(valueStr) ? valueStr.replace(":", " / ") : rawValue;
  }
  return out;
}
function blockElementAttrs(element) {
  if (!element || typeof element !== "object")
    return {};
  const attrs = {};
  if (typeof element.id === "string" && element.id.trim() !== "") {
    attrs.id = element.id.trim();
  }
  if (typeof element.cssClass === "string" && element.cssClass.trim() !== "") {
    attrs.class = element.cssClass.trim();
  }
  return attrs;
}
export {
  blockElementAttrs,
  blockStyleToCss,
  blockStyleToObject,
  sanitizeHexColor,
  sanitizeMediaUrl,
  sanitizeUrl
};
