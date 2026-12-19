import type { DeliveryContent, IikitiClient } from '@iikiti/sdk';

export interface AstroStaticPathsOptions {
	types?: string[];
	locales?: string[];
	include?: string[];
}

/**
 * Generates Astro `getStaticPaths()` entries from iikiti's cursor-paginated
 * Delivery API across configured content types and locales.
 */
export async function createAstroStaticPaths(
	client: IikitiClient,
	options: AstroStaticPathsOptions = {},
): Promise<Array<{ params: { slug: string | undefined; locale?: string }; props: { content: DeliveryContent } }>> {
	const types = options.types ?? ['page'];
	const locales = options.locales ?? [undefined];
	const paths: Array<{ params: { slug: string | undefined; locale?: string }; props: { content: DeliveryContent } }> = [];

	for (const locale of locales) {
		for (const type of types) {
			for await (const content of client.iterateContent({ type, locale, include: options.include })) {
				const normalized = (content.path ?? '').replace(/^\/+|\/+$/g, '');
				paths.push({
					params: {
						slug: normalized === '' ? undefined : normalized,
						...(locale ? { locale } : {}),
					},
					props: { content },
				});
			}
		}
	}

	return paths;
}
