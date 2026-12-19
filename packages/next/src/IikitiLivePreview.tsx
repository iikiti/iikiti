'use client';

import React, { useEffect, useRef, useState } from 'react';
import type { DeliveryAsset, DeliveryBlock, DeliveryContent, DeliveryMenu } from '@iikiti/sdk';
import { createVisualEditingBridge, mountStandaloneOverlay } from '@iikiti/sdk/bridge';
import type { VisualEditingBridge } from '@iikiti/sdk/bridge';
import { IikitiBlocks } from './IikitiBlocks.tsx';

export interface IikitiLivePreviewProps {
	initialContent: DeliveryContent;
	allowedOrigin: string;
	cmsOrigin?: string;
	menus?: Record<string, DeliveryMenu>;
	components?: Record<string, React.ComponentType<any>>;
	fallback?: React.ComponentType<{ block: DeliveryBlock }>;
	renderIcon?: (icon: { set?: string; name?: string }) => React.ReactNode;
	imageComponent?: React.ComponentType<any>;
	region?: string;
}

/**
 * Client island wrapping initial RSC DeliveryContent to enable instant live
 * draft updates and click-to-edit highlighting inside iikiti Studio's iframe.
 */
export function IikitiLivePreview({
	initialContent,
	allowedOrigin,
	cmsOrigin = allowedOrigin,
	menus,
	components,
	fallback,
	renderIcon,
	imageComponent,
	region = 'main',
}: IikitiLivePreviewProps): React.ReactElement {
	const [content, setContent] = useState<DeliveryContent>(initialContent);
	const [assets, setAssets] = useState<Record<string, DeliveryAsset>>(initialContent.included?.assets ?? {});
	const [highlightedBlockId, setHighlightedBlockId] = useState<string | null>(null);
	const bridgeRef = useRef<VisualEditingBridge | null>(null);

	useEffect(() => {
		setContent(initialContent);
		setAssets(initialContent.included?.assets ?? {});
	}, [initialContent]);

	useEffect(() => {
		const bridge = createVisualEditingBridge({
			allowedOrigin,
			path: initialContent.path ?? undefined,
			locale: initialContent.locale,
			onContentUpdate: (payload) => {
				// Merge partial live draft updates so title, path, seo, properties, and included remain intact.
				setContent((prev) => ({
					...prev,
					...payload.content,
					included: payload.content.included ?? prev.included,
				}));
				if (payload.assets) {
					setAssets(payload.assets);
				}
			},
			onBlockHighlight: (blockId) => setHighlightedBlockId(blockId),
		});
		bridgeRef.current = bridge;

		const cleanupOverlay = typeof window !== 'undefined' && window.self === window.top
			? mountStandaloneOverlay({ cmsOrigin, path: initialContent.path ?? undefined })
			: () => {};

		return () => {
			bridge.destroy();
			cleanupOverlay();
		};
	}, [allowedOrigin, cmsOrigin, initialContent.path, initialContent.locale]);

	const blocks = content.regions?.[region] ?? content.blocks ?? [];

	return React.createElement(IikitiBlocks, {
		blocks,
		assets,
		menus,
		components,
		fallback,
		renderIcon,
		imageComponent,
		region,
		preview: true,
		highlightedBlockId,
		onSelectBlock: (blockId, blockRegion) => bridgeRef.current?.selectBlock(blockId, blockRegion),
	});
}
