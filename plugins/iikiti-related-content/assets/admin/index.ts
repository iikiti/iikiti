export { default as RelatedContent } from './RelatedContent.svelte';
export { default as ObjectPicker } from './ObjectPicker.svelte';
import ObjectPicker from './ObjectPicker.svelte';

declare global {
	interface Window {
		iikiti?: {
			editor?: {
				sidebar?: {
					registerFieldControl?: (type: string, component: unknown) => void;
					registerSettingsSection?: (section: {
						id: string;
						label: string;
						targetTypes: string[];
						build: (ctx: { objectId?: number }) => HTMLElement;
					}) => void;
				};
			};
		};
	}
}

export function registerEditorIntegrations() {
	const sidebar = window.iikiti?.editor?.sidebar;
	if (!sidebar) {
		return;
	}
	sidebar.registerFieldControl?.('object_picker', ObjectPicker);
	sidebar.registerSettingsSection?.({
		id: 'related-content',
		label: 'Related content',
		targetTypes: ['page', 'customcontententry'],
		build({ objectId }) {
			const container = document.createElement('div');
			container.className = 'iikiti-related-content-editor-section';
			if (!objectId) {
				container.textContent = 'Save this item to manage related and goes-with links.';
				return container;
			}
			const link = document.createElement('a');
			link.href = `#/related-content?objectId=${encodeURIComponent(String(objectId))}`;
			link.textContent = 'Manage related & goes-with items';
			link.className = 'iikiti-btn iikiti-btn--sm';
			container.appendChild(link);
			return container;
		},
	});
}

if (typeof window !== 'undefined') {
	registerEditorIntegrations();
}
