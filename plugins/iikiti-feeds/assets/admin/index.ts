import FeedsManager from './FeedsManager.svelte';

(globalThis as any).window?.iikiti?.admin?.registerComponent?.('FeedsManager', FeedsManager);

export { FeedsManager };
