import { register, start } from '$framework/tour.js';

const BLUEPRINT_LABELS: Record<string, string> = {
	blog: 'Publication & Blog',
	corporate: 'Corporate & Marketing',
	intranet: 'Company Intranet',
	storefront: 'E-Commerce Storefront',
	'docs-portal': 'Documentation Portal',
};

const BLUEPRINT_PARAM_PATTERN = /^blueprint:([a-z0-9-]{1,64})$/;

export function buildEditorBlueprintTour(slug: string) {
	if (!Object.hasOwn(BLUEPRINT_LABELS, slug)) {
		return null;
	}
	const label = BLUEPRINT_LABELS[slug];

	return {
		id: `blueprint:${slug}:editor`,
		name: `${label} Editor Tour`,
		steps: [
			{
				target: 'editor.canvas',
				placement: 'bottom',
				title: `Edit your ${label} layout`,
				content: 'Click any block on the canvas to edit text, media, and spacing directly in place.',
			},
			{
				target: 'toolbar.add',
				placement: 'bottom',
				title: 'Add Blocks',
				content: 'Insert new sections, callouts, and reusable blocks from your starter blueprint.',
			},
			{
				target: 'toolbar.layers',
				placement: 'bottom',
				title: 'Layers & Structure',
				content: 'Inspect and reorder your page hierarchy and nested regions.',
			},
			{
				target: 'editor.settings',
				placement: 'right',
				title: 'Block & Page Settings',
				content: 'Fine-tune styling, layout options, and SEO metadata for the selected element.',
			},
			{
				target: 'toolbar.theme',
				placement: 'bottom',
				title: 'Light & Dark Preview',
				content: 'Switch between light and dark preview modes to check how your page looks in each theme.',
			},
			{
				target: 'toolbar.publish',
				placement: 'bottom',
				title: 'Publish When Ready',
				content: 'Save drafts anytime and publish your updated starter page when it is ready for visitors.',
			},
		],
	};
}

/**
 * Checks `?tour=blueprint:<slug>` on editor load, starts the matching tour,
 * strips the query parameter, and returns a cleanup callback for `onDestroy`.
 */
export function registerAndMaybeStartEditorBlueprintTour(): (() => void) | null {
	if (typeof window === 'undefined') {
		return null;
	}

	const url = new URL(window.location.href);
	const raw = url.searchParams.get('tour') ?? '';
	const match = BLUEPRINT_PARAM_PATTERN.exec(raw);
	if (!match) {
		return null;
	}

	const slug = match[1];
	const tourDef = buildEditorBlueprintTour(slug);
	if (!tourDef) {
		return null;
	}

	register(tourDef);

	// Strip the tour query parameter so refreshing does not replay the tour.
	url.searchParams.delete('tour');
	const nextUrl = url.pathname + (url.search ? url.search : '') + url.hash;
	window.history.replaceState({}, '', nextUrl);

	const timer = setTimeout(() => {
		start(tourDef.id);
	}, 250);

	return () => clearTimeout(timer);
}
