import DesignTokenStudio from './DesignTokenStudio.svelte';

(globalThis as any).window?.iikiti?.admin?.registerComponent?.('DesignTokenStudio', DesignTokenStudio);

export { DesignTokenStudio };
