/**
 * Barrel export for the core admin component library.
 *
 * This module is aliased as `@iikiti/admin` in the webpack configuration so
 * that plugins can import core components in their own UI bundles:
 *
 * ```ts
 * import { DataTable, PageHeader } from '@iikiti/admin';
 * ```
 */

export { default as AdminLayout } from './AdminLayout.svelte';
export { default as Icon } from './Icon.svelte';
export { default as DataTable } from './DataTable.svelte';
export { default as PageHeader } from './PageHeader.svelte';
export { default as LoadingState } from './LoadingState.svelte';
export { default as Fragment } from './Fragment.svelte';
export { default as ErrorBoundary } from './ErrorBoundary.svelte';
export { default as EmptyState } from './EmptyState.svelte';
export { default as Button } from './Button.svelte';
export { default as Badge } from './Badge.svelte';
export { default as Tabs } from './Tabs.svelte';
export { default as Breadcrumb } from './Breadcrumb.svelte';
export { default as Pagination } from './Pagination.svelte';
export { default as SearchForm } from './SearchForm.svelte';
export { default as Dialog } from './Dialog.svelte';
export { default as ModalDialog } from './ModalDialog.svelte';
// Deprecated alias for plugin backward compatibility (FloatingPanel → Dialog).
export { default as FloatingPanel } from './Dialog.svelte';
export { default as DetailView } from './DetailView.svelte';
export { default as Card } from './Card.svelte';
export { default as Form } from './Form.svelte';
export { default as FormField } from './FormField.svelte';
export { default as TextInput } from './TextInput.svelte';
export { default as TextareaInput } from './TextareaInput.svelte';
export { default as SelectInput } from './SelectInput.svelte';
export { default as SearchableSelect } from './SearchableSelect.svelte';
export {
	filterSearchableOptions,
	groupSearchableOptions,
	type SearchableSelectOption,
	type GroupedSearchableOptions,
} from '../lib/searchableSelect.ts';
export { default as CheckboxInput } from './CheckboxInput.svelte';
export { default as ToggleInput } from './ToggleInput.svelte';
export { default as Popover } from './Popover.svelte';
export { default as TourPopover } from './TourPopover.svelte';
export { default as Toast } from './Toast.svelte';
export { default as Tooltip } from './Tooltip.svelte';
export { default as NotificationCenter } from './NotificationCenter.svelte';
export { default as BatchProgress } from './BatchProgress.svelte';
export { default as MediaPickerModal } from './MediaPickerModal.svelte';
export { default as PipelineLinkCard } from './PipelineLinkCard.svelte';
export { default as ImpactGraphModal } from './ImpactGraphModal.svelte';
export { default as BrokenReferencesBanner } from './BrokenReferencesBanner.svelte';
export { default as UsedByBadge } from './UsedByBadge.svelte';
export { default as NodeGraphCanvas } from './NodeGraphCanvas.svelte';
export type {
	SocketDefinition,
	SocketTypeDescriptor,
	NodeLocks,
	GraphNode,
	GraphEdge,
	NodeGraphData,
	PipelineGraphData,
	CatalogEntry,
} from '../lib/nodeGraph.ts';
export {
	normalizeMediaValue,
	buildAssetMediaValue,
	buildUrlMediaValue,
	resolvePreviewUrl,
	formatObjectPosition,
} from '../lib/mediaHelpers.js';
