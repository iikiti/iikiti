export interface DeliverySite {
	id: string;
	name: string;
	defaultLocale: string | null;
	locales: string[];
	homeContentId: string | null;
}

export interface DeliveryAssetSource {
	key: string;
	format: string | null;
	mimeType: string | null;
	width: number | null;
	height: number | null;
	url: string;
}

export interface DeliveryAsset {
	id: string;
	publicToken: string;
	mimeType: string | null;
	width: number | null;
	height: number | null;
	focalPoint: { x?: number; y?: number };
	dominantColor: string | null;
	blurhash: string | null;
	alt: string | null;
	caption: string | null;
	url: string | null;
	sources: DeliveryAssetSource[];
	srcset: string;
	sizes: string;
}

export interface DeliveryTaxonomyTerm {
	id?: string;
	slug?: string;
	name?: string;
	parentId?: string | null;
	[key: string]: unknown;
}

export interface DeliveryTaxonomy {
	slug: string;
	id: string;
	name: string;
	terms: DeliveryTaxonomyTerm[];
}

export interface DeliveryMenuItem {
	id?: string;
	label: string;
	url: string;
	target?: string | null;
	icon?: string | null;
	children?: DeliveryMenuItem[];
	[key: string]: unknown;
}

export interface DeliveryMenu {
	slug: string;
	id: string;
	name: string;
	location: string | null;
	items: DeliveryMenuItem[];
}

export type BlockStyleMap = Record<string, Record<string, string | number | boolean>>;

export interface BlockElementAttrs {
	id?: string;
	cssClass?: string;
}

export interface BaseDeliveryBlock<TType extends string, TProps extends Record<string, unknown>> {
	id: string | null;
	type: TType;
	props: TProps;
	style?: BlockStyleMap;
	element?: BlockElementAttrs;
	bindings?: Record<string, string>;
	children?: DeliveryBlock[];
}

export type ContainerBlock = BaseDeliveryBlock<'container', Record<string, unknown>>;
export type DynamicBlock = BaseDeliveryBlock<'dynamic', { label?: string }>;
export type HeadingBlock = BaseDeliveryBlock<'heading', { text?: string; level?: '2' | '3' | '4' | '5' | '6' }>;
export type InlineTextBlock = BaseDeliveryBlock<'inline_text', { text?: string; tag?: string }>;
export type TextBlock = BaseDeliveryBlock<'text', { content?: string }>;
export type ImageBlock = BaseDeliveryBlock<
	'image',
	{
		source?: { source?: 'asset' | 'url'; assetId?: number | null; url?: string };
		alt?: string;
		decorative?: boolean;
		caption?: string;
		link?: string;
		sizes?: string;
		loading?: 'lazy' | 'eager';
		fetchpriority?: 'auto' | 'high' | 'low';
	}
>;
export type IconBlock = BaseDeliveryBlock<
	'icon',
	{
		name?: string;
		renderer?: 'svg' | 'font';
		icon?: { set?: string; name?: string; renderer?: string; svg?: string | null; class?: string | null; viewBox?: string | null };
	}
>;
export interface QueryBlock extends BaseDeliveryBlock<'query', { source?: string; objectType?: string; limit?: number; layout?: 'list' | 'grid' }> {
	items?: Array<Record<string, unknown>>;
}
export type SyncedComponentBlock = BaseDeliveryBlock<'synced_component', { componentId?: number | null }>;
export type NavigationBlock = BaseDeliveryBlock<
	'navigation',
	{
		menuSlug?: string;
		location?: string;
		orientation?: 'horizontal' | 'vertical';
		maxDepth?: number;
		ariaLabel?: string;
		showIcons?: boolean;
	}
>;

/**
 * Extension point for consumer apps to register custom plugin block types via
 * TypeScript module declaration merging.
 */
// eslint-disable-next-line @typescript-eslint/no-empty-object-type
export interface CustomBlockRegistry {}

export type CustomDeliveryBlock = {
	[K in keyof CustomBlockRegistry]: BaseDeliveryBlock<K & string, CustomBlockRegistry[K] & Record<string, unknown>>;
}[keyof CustomBlockRegistry];

export type CoreDeliveryBlock =
	| ContainerBlock
	| DynamicBlock
	| HeadingBlock
	| InlineTextBlock
	| TextBlock
	| ImageBlock
	| IconBlock
	| QueryBlock
	| SyncedComponentBlock
	| NavigationBlock;

export type UnknownDeliveryBlock = BaseDeliveryBlock<string, Record<string, unknown>>;

export type DeliveryBlock = CoreDeliveryBlock | CustomDeliveryBlock | UnknownDeliveryBlock;

export interface DeliveryContent {
	id: string;
	type: string;
	contentType?: string | null;
	path: string | null;
	locale: string | null;
	availableLocales?: string[];
	title: string;
	properties: Record<string, unknown>;
	blocks: DeliveryBlock[];
	regions?: Record<string, DeliveryBlock[]>;
	seo?: {
		title?: string;
		description?: string;
		canonicalUrl?: string;
		ogImage?: string;
		noindex?: boolean;
		[key: string]: unknown;
	};
	included: {
		assetIds?: number[];
		assets?: Record<string, DeliveryAsset>;
		[key: string]: unknown;
	};
	publishedAt: string | null;
	updatedAt: string | null;
}

export interface DeliveryPreviewMeta {
	mode: 'draft' | 'revision' | 'scheduled' | string;
	objectType: string;
	objectId: number;
	revisionNumber: number | null;
	previewAt: string | null;
	expiresAt: string;
	statusNotice: string | null;
}

export interface DeliveryPreviewResponse {
	content: DeliveryContent;
	preview: DeliveryPreviewMeta;
}

export interface DeliveryListResult<T> {
	items: T[];
	nextCursor: string | null;
}
