import FontManager from './FontManager.svelte';

(globalThis as any).window?.iikiti?.admin?.registerComponent?.('FontManager', FontManager);

export { FontManager };
