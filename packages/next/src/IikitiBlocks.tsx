import React from 'react';
import type { DeliveryAsset, DeliveryBlock, DeliveryMenu, DeliveryMenuItem } from '@iikiti/sdk';
import { getEditAttributes } from '@iikiti/sdk/bridge';
import { blockElementAttrs, blockStyleToObject, sanitizeHexColor, sanitizeMediaUrl, sanitizeUrl } from '@iikiti/sdk/styles';

export interface IikitiBlocksProps {
	blocks?: DeliveryBlock[];
	assets?: Record<string, DeliveryAsset>;
	menus?: Record<string, DeliveryMenu>;
	components?: Record<string, React.ComponentType<any>>;
	fallback?: React.ComponentType<{ block: DeliveryBlock }>;
	renderIcon?: (icon: { set?: string; name?: string }) => React.ReactNode;
	imageComponent?: React.ComponentType<any>;
	queryItem?: Record<string, unknown> | null;
	region?: string;
	preview?: boolean;
	highlightedBlockId?: string | null;
	onSelectBlock?: (blockId: string, region?: string) => void;
}

export interface IikitiBlockProps {
	block: DeliveryBlock;
	assets?: Record<string, DeliveryAsset>;
	menus?: Record<string, DeliveryMenu>;
	components?: Record<string, React.ComponentType<any>>;
	fallback?: React.ComponentType<{ block: DeliveryBlock }>;
	renderIcon?: (icon: { set?: string; name?: string }) => React.ReactNode;
	imageComponent?: React.ComponentType<any>;
	queryItem?: Record<string, unknown> | null;
	region?: string;
	preview?: boolean;
	highlightedBlockId?: string | null;
	onSelectBlock?: (blockId: string, region?: string) => void;
}

const ALLOWED_INLINE_TAGS = new Set(['span', 'em', 'strong', 'b', 'u', 'i', 'small', 'code', 'mark']);
const ALLOWED_HEADING_TAGS = new Set(['h2', 'h3', 'h4', 'h5', 'h6']);

function safeFocal(val: unknown): number {
	const num = typeof val === 'number' ? val : Number(val);
	return Number.isFinite(num) ? Math.max(0, Math.min(100, num)) : 50;
}

export function IikitiBlocks({ blocks = [], ...rest }: IikitiBlocksProps): React.ReactElement {
	return React.createElement(
		React.Fragment,
		null,
		blocks.map((block, index) =>
			React.createElement(IikitiBlock, {
				key: block.id ?? `${block.type}-${index}`,
				block,
				...rest,
			}),
		),
	);
}

export function IikitiBlock({
	block,
	assets = {},
	menus = {},
	components = {},
	fallback,
	renderIcon,
	imageComponent,
	queryItem = null,
	region = 'main',
	preview = false,
	highlightedBlockId = null,
	onSelectBlock,
}: IikitiBlockProps): React.ReactElement | null {
	const CustomComponent = components[block.type];
	const elem = blockElementAttrs(block.element);
	const editAttrs = getEditAttributes(block, { region, enabled: preview });
	const isHighlighted = preview && !!block.id && highlightedBlockId === block.id;
	const styleObj = blockStyleToObject(block.style);
	const commonAttrs: Record<string, unknown> = {
		...(elem.id ? { id: elem.id } : {}),
		...(elem.class ? { className: elem.class } : {}),
		...editAttrs,
		...(isHighlighted ? { 'data-iikiti-highlighted': 'true' } : {}),
		...(Object.keys(styleObj).length > 0 ? { style: styleObj as React.CSSProperties } : {}),
	};

	if (preview && block.id && onSelectBlock) {
		commonAttrs.onClick = (event: React.MouseEvent) => {
			event.stopPropagation();
			onSelectBlock(block.id!, region);
		};
	}

	if (CustomComponent) {
		return React.createElement(CustomComponent, { block, assets, menus, queryItem, region, preview, ...commonAttrs });
	}

	const rawProps = (block.props ?? {}) as Record<string, any>;
	const props: Record<string, any> = { ...rawProps };
	if (queryItem && block.bindings) {
		for (const [propKey, fieldKey] of Object.entries(block.bindings)) {
			if (fieldKey in queryItem && queryItem[fieldKey] !== undefined) {
				props[propKey] = queryItem[fieldKey];
			}
		}
	}

	const renderChildren = (nextQueryItem: Record<string, unknown> | null = queryItem) =>
		React.createElement(IikitiBlocks, {
			blocks: block.children ?? [],
			assets,
			menus,
			components,
			fallback,
			renderIcon,
			imageComponent,
			queryItem: nextQueryItem,
			region,
			preview,
			highlightedBlockId,
			onSelectBlock,
		});

	switch (block.type) {
		case 'container':
		case 'synced_component':
			return React.createElement('div', commonAttrs, renderChildren());
		case 'dynamic':
			return React.createElement('div', commonAttrs);
		case 'heading': {
			const level = String(props.level ?? '2');
			const tag = ALLOWED_HEADING_TAGS.has(`h${level}`) ? `h${level}` : 'h2';
			return React.createElement(tag, commonAttrs, block.children?.length ? renderChildren() : String(props.text ?? ''));
		}
		case 'inline_text': {
			const rawTag = String(props.tag ?? 'plain');
			const text = String(props.text ?? '');
			return ALLOWED_INLINE_TAGS.has(rawTag)
				? React.createElement(rawTag, commonAttrs, text)
				: React.createElement(React.Fragment, null, text);
		}
		case 'text':
			return React.createElement('div', {
				...commonAttrs,
				dangerouslySetInnerHTML: { __html: String(props.content ?? '') },
			});
		case 'image': {
			const source = props.source as { source?: string; assetId?: number | null; url?: string } | undefined;
			const asset = source?.source === 'asset' && source.assetId != null ? assets[String(source.assetId)] ?? null : null;
			const src = asset?.url ? sanitizeMediaUrl(asset.url) : sanitizeMediaUrl(source?.url);
			if (!src) return null;
			const link = sanitizeUrl(props.link);
			const alt = props.decorative ? '' : String(props.alt || asset?.alt || '');
			const focalX = safeFocal(asset?.focalPoint?.x);
			const focalY = safeFocal(asset?.focalPoint?.y);
			const bg = sanitizeHexColor(asset?.dominantColor);
			const sizes = String(props.sizes || asset?.sizes || '100vw');
			const ImgComp = imageComponent ?? 'img';
			const imgEl = React.createElement(ImgComp, {
				src,
				srcSet: asset?.srcset || undefined,
				sizes,
				width: asset?.width ?? undefined,
				height: asset?.height ?? undefined,
				alt,
				loading: props.loading === 'eager' ? 'eager' : 'lazy',
				fetchPriority: props.fetchpriority === 'high' || props.fetchpriority === 'low' ? props.fetchpriority : 'auto',
				style: {
					objectPosition: `${focalX}% ${focalY}%`,
					...(bg ? { backgroundColor: bg } : {}),
				},
			});
			return React.createElement(
				'figure',
				commonAttrs,
				link ? React.createElement('a', { href: link }, imgEl) : imgEl,
				props.caption ? React.createElement('figcaption', null, String(props.caption)) : null,
			);
		}
		case 'icon': {
			const icon = props.icon as { set?: string; name?: string; class?: string | null } | undefined;
			if (renderIcon) {
				return React.createElement(
					'span',
					{ ...commonAttrs, 'aria-hidden': 'true' },
					renderIcon({ set: icon?.set, name: icon?.name ?? String(props.name ?? '') }),
				);
			}
			if (icon?.class) {
				return React.createElement('span', { ...commonAttrs, 'aria-hidden': 'true' }, React.createElement('i', { className: icon.class }));
			}
			return React.createElement('span', { ...commonAttrs, 'aria-hidden': 'true' }, String(props.name ?? ''));
		}
		case 'query': {
			const items = (block as { items?: Array<Record<string, unknown>> }).items ?? [];
			return React.createElement(
				'div',
				commonAttrs,
				items.map((item, idx) =>
					React.createElement(React.Fragment, { key: `q-${idx}` }, renderChildren(item)),
				),
			);
		}
		case 'navigation': {
			const menu = (props.menuSlug && menus[props.menuSlug]) || (props.location && menus[props.location]) || null;
			const navItems: DeliveryMenuItem[] = menu?.items ?? [];
			return React.createElement(
				'nav',
				{
					...commonAttrs,
					'aria-label': props.ariaLabel || 'Navigation',
					'data-orientation': props.orientation ?? 'horizontal',
				},
				navItems.length > 0
					? React.createElement(
						'ul',
						null,
						navItems.map((item, idx) => {
							const href = sanitizeUrl(item.url);
							return React.createElement(
								'li',
								{ key: item.id ?? `${item.label}-${idx}` },
								href
									? React.createElement(
										'a',
										{
											href,
											target: item.target === '_blank' ? '_blank' : undefined,
											rel: item.target === '_blank' ? 'noopener noreferrer' : undefined,
										},
										item.label,
									)
									: React.createElement('span', null, item.label),
							);
						}),
					)
					: null,
			);
		}
		default:
			return fallback ? React.createElement(fallback, { block }) : null;
	}
}
