import BusinessesLocationsManager from './BusinessesLocationsManager.svelte';

(globalThis as any).window?.iikiti?.admin?.registerComponent?.('BusinessesLocationsManager', BusinessesLocationsManager);

export { BusinessesLocationsManager };
