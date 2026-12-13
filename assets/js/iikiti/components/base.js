/// <reference types="node" />
/**
 * Shared layout component library.
 *
 * These are vanilla-JS enhancement controllers (NOT web components) that attach
 * behaviour + minimal themeable styling to ordinary DOM elements. They run on
 * both the public front-end and the admin SPA because `assets/js/iikiti/` is
 * loaded on every page via `base/layout.twig`.
 *
 * Declarative usage:
 *   <header data-component="header" data-sticky="scroll" data-sticky-toggle="#menu">
 *
 * Imperative usage:
 *   iikiti.components.create('header', el, { sticky: ['scroll'], ... })
 *
 * Theme: components style themselves via neutral CSS custom properties
 * (--ik-panel-bg / --ik-panel-border / --ik-panel-text / --ik-accent). Either
 * theme may override these (public app.css defaults; admin.css palette).
 *
 * Bars standard integration: components that sit on a viewport edge
 * (header/banner → top, footer → bottom; sidebar → left/right rail when the
 * markup opts in) register with the BarsManager
 * (assets/js/iikiti/chrome/bars.js) so theme bars stack with the editor
 * toolbar and any other bar without covering each other. For "stack" bars
 * the manager owns positioning (sticky offsets); the StickyController
 * reveal/hide behaviour keeps working on top of it.
 */

import { StickyController } from './sticky.js';
import { bars } from '../chrome/bars.js';

export const STORAGE_THEME_KEY = 'theme';

function isDarkPreferred() {
  if (typeof window === 'undefined' || !window.matchMedia) return false;
  return window.matchMedia('(prefers-color-scheme: dark)').matches;
}

export function getStoredTheme() {
  if (typeof localStorage === 'undefined') return null;
  return localStorage.getItem(STORAGE_THEME_KEY);
}

export function applyStoredTheme() {
  const el = document.documentElement;
  const stored = getStoredTheme();
  const dark = stored === 'dark' || (stored === null && isDarkPreferred());
  if (dark) el.classList.add('dark'); else el.classList.remove('dark');
}

export function resolveTheme() {
  if (typeof document === 'undefined') return false;
  return document.documentElement.classList.contains('dark');
}

export function toggleTheme() {
  resolveTheme() ? applyTheme('light') : applyTheme('dark');
}

export function applyTheme(theme) {
  const el = document.documentElement;
  if (theme === 'dark') {
    el.classList.add('dark');
    localStorage.setItem(STORAGE_THEME_KEY, 'dark');
  } else {
    el.classList.remove('dark');
    localStorage.setItem(STORAGE_THEME_KEY, 'light');
  }
}

function parseTriggers(value) {
  if (!value) return [];
  if (Array.isArray(value)) return value.filter(Boolean);
  if (typeof value === 'string') return value.split(',').map((s) => s.trim()).filter(Boolean);
  return [];
}

function getNumber(value, fallback) {
  const n = Number(value);
  return Number.isFinite(n) ? n : fallback;
}

const defaultOptions = {
  position: 'static',
  sticky: [],
  triggers: [],
  threshold: 80,
  proximity: 24,
  revealDistance: 80,
  enterDelay: 120,
  exitDelay: 300,
  toggleSelector: null,
  targetSelector: null,
  onShow: null,
  onHide: null,
};

/**
 * Base class for layout components (banner/header/footer/sidebar/panel).
 * Manages: element lifecycle, content swapping, refresh hooks, and the
 * StickyController behaviour layer.
 */
export class LayoutComponent {
  /**
   * @param {HTMLElement} el
   * @param {object} [opts]
   */
  constructor(el, opts = {}) {
    /** @type {HTMLElement} */
    this.el = el;
    this.opts = { ...defaultOptions, ...opts };
    this.opts.triggers = parseTriggers(this.opts.triggers);
    this.opts.sticky = parseTriggers(this.opts.sticky ?? this.opts.triggers);
    if (el) el.dataset.componentReady = 'true';
    this.destroyed = false;
    this._visible = true;
    this._setupAttributes();
    this._initSticky();
  }

  _setupAttributes() {
    const { el, opts } = this;
    if (!el) return;
    el.setAttribute('data-iikiti-component', this.componentName);
    this._registerBar();
    if (this.barRegistration && this.barRegistration.mode === 'stack') {
      // The bars standard owns positioning (sticky offsets) now.
      return;
    }
    if (!opts.position || opts.position === 'static') {
      el.style.position = opts.position === 'absolute' ? 'absolute' : '';
    } else if (opts.position === 'sticky') {
      el.style.position = 'sticky';
      el.style.top = opts.stickyTop ?? '0';
    } else if (opts.position === 'absolute') {
      el.style.position = 'absolute';
    }
  }

  /**
   * Viewport side this component registers as via the bars standard, or null
   * to not register (Panel never does; Sidebar only when it opts in).
   * @protected
   */
  get defaultBarSide() { return null; }

  /** Default stacking order (lower = closer to the viewport edge). @protected */
  get defaultBarOrder() { return 0; }

  /** @private */
  _registerBar() {
    const { el, opts } = this;
    if (!el || this.barRegistration) return;
    const side = opts.barSide ?? el.dataset.iikitiBar ?? this.defaultBarSide;
    if (!side) return;
    const declaredMode = el.dataset.iikitiBarMode;
    const mode = opts.position === 'fixed' || opts.position === 'absolute'
      ? opts.position
      : (['stack', 'fixed', 'absolute'].includes(declaredMode) ? declaredMode : 'stack');
    this.barRegistration = bars.register(el, {
      id: el.dataset.iikitiBarId,
      side,
      order: Number(opts.barOrder ?? el.dataset.iikitiBarOrder ?? this.defaultBarOrder) || 0,
      mode,
      sticky: opts.position === 'sticky' || el.dataset.iikitiBarSticky === 'true',
      visible: this.opts.sticky.length
        ? (this.opts.initiallyVisible ?? (typeof window === 'undefined' || !window.matchMedia('(max-width: 767px)').matches))
        : !el.classList.contains('iikiti-hidden'),
      resizable: el.dataset.iikitiBarResizable === 'true',
      type: this.componentName,
      collapse: opts.collapse ?? el.dataset.iikitiBarCollapse ?? 'auto',
      frameworkManaged: true,
    });
  }

  _initSticky() {
    if (!this.el) return;
    if (!this.opts.sticky.length) return;
    this.sticky = new StickyController(this.el, {
      triggers: this.opts.sticky,
      threshold: this.opts.threshold,
      proximity: this.opts.proximity,
      revealDistance: this.opts.revealDistance,
      enterDelay: this.opts.enterDelay,
      exitDelay: this.opts.exitDelay,
      toggleSelector: this.opts.toggleSelector,
      targetSelector: this.opts.targetSelector,
      initiallyVisible: this.opts.initiallyVisible ?? (typeof window === 'undefined' || !window.matchMedia('(max-width: 767px)').matches),
      animateVisibility: this.barRegistration?.flowCollapse === true,
      onShow: (reason) => {
        this._visible = true;
        this.barRegistration?.setVisible(true);
        this.onShow?.(reason);
        this.opts.onShow?.(reason);
      },
      onHide: (reason) => {
        this._visible = false;
        this.onHide?.(reason);
        this.opts.onHide?.(reason);
        this.barRegistration?.setVisible(false);
      },
    });
  }

  /** Override in subclass. @param {string} reason */
  onShow(reason) {}
  /** Override in subclass. @param {string} reason */
  onHide(reason) {}

  /**
   * Replaces component content with server-sanitized same-origin HTML.
   * Callers must only pass trusted, server-sanitized HTML.
   *
   * @param {string} html
   */
  setContent(html) {
    if (!this.contentEl) {
      this.contentEl = this.el.querySelector('[data-iikiti-content]');
    }
    if (this.contentEl) {
      this.contentEl.innerHTML = html;
    } else if (this.el) {
      this.el.innerHTML = html;
    }
    return this;
  }

  setContentNode(node) {
    const target = this.contentEl || this.el;
    if (!target) return this;
    if (this.contentEl) {
      this.contentEl.replaceChildren(node);
    } else {
      target.replaceChildren(node);
    }
    return this;
  }

  async refresh() {
    const { el } = this;
    if (!el) return null;
    const source = el.dataset.iikitiSource;
    if (!source) return null;
    try {
      const resolved = new URL(source, window.location.href);
      if (resolved.origin !== window.location.origin) {
        throw new Error(`Refusing cross-origin component refresh: ${resolved.origin}`);
      }
      const res = await fetch(resolved.href, { credentials: 'same-origin' });
      if (!res.ok) throw new Error(`refresh ${res.status}`);
      const html = await res.text();
      this.setContent(html);
      this.onRefresh?.(html);
      return html;
    } catch (e) {
      this.onError?.(e);
      return null;
    }
  }

  destroy() {
    if (this.destroyed) return;
    this.sticky?.destroy();
    // Detach from the bars standard (element stays in the DOM; the manager
    // strips only the styles it applied).
    this.barRegistration?.destroy();
    this.barRegistration = undefined;
    this.onDestroy?.();
    this.destroyed = true;
  }

  get componentName() {
    return this.constructor.name;
  }
}
