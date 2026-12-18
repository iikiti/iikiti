export interface BlueprintTourStep {
	target: string;
	placement?: 'top' | 'bottom' | 'left' | 'right';
	title: string;
	content: string;
}

export interface BlueprintTourSummary {
	slug: string;
	name: string;
	adminTourId: string;
	tourStepsAdmin?: BlueprintTourStep[];
}

const COMPLETED_PREFIX = 'iikiti.tour.completed.';
const ALLOWED_PLACEMENTS = new Set(['top', 'bottom', 'left', 'right']);

/** Tracks active unsubscribe callback per tourId so repeated starts never leak listeners. */
const activeSubscriptions = new Map<string, () => void>();

function getTourApi(): any {
	if (typeof window === 'undefined') {
		return null;
	}
	return (window as any).iikiti?.tour ?? null;
}

export function sanitizeTourStep(raw: unknown): BlueprintTourStep | null {
	if (!raw || typeof raw !== 'object') {
		return null;
	}
	const step = raw as Record<string, unknown>;
	const target = typeof step.target === 'string' ? step.target.trim() : '';
	const title = typeof step.title === 'string' ? step.title.trim() : '';
	const content = typeof step.content === 'string' ? step.content.trim() : '';
	if (!target || !title) {
		return null;
	}
	const placement =
		typeof step.placement === 'string' && ALLOWED_PLACEMENTS.has(step.placement)
			? (step.placement as 'top' | 'bottom' | 'left' | 'right')
			: 'bottom';

	// Explicitly allowlist plain-text fields only (never pass through `html`, `before`, or `after`).
	return { target, placement, title, content };
}

export function isTourCompleted(tourId: string): boolean {
	if (typeof window === 'undefined') {
		return false;
	}
	try {
		return window.localStorage.getItem(COMPLETED_PREFIX + tourId) === '1';
	} catch {
		return false;
	}
}

export function markTourCompleted(tourId: string): void {
	if (typeof window === 'undefined') {
		return;
	}
	try {
		window.localStorage.setItem(COMPLETED_PREFIX + tourId, '1');
	} catch {
		/* storage unavailable */
	}
}

export function registerAdminBlueprintActions(): void {
	const tourApi = getTourApi();
	if (!tourApi) {
		return;
	}
	tourApi.registerAction('admin.navigate', (action: { path?: string }) => {
		if (typeof window !== 'undefined' && typeof action?.path === 'string' && action.path.startsWith('/')) {
			window.location.hash = action.path;
		}
	});
}

export function defaultAdminTourSteps(blueprintName: string): BlueprintTourStep[] {
	return [
		{
			target: 'admin.nav.content-pages',
			placement: 'right',
			title: `Welcome to your ${blueprintName} site`,
			content: 'Start in Pages to review and customize your starter landing pages and hierarchy.',
		},
		{
			target: 'admin.nav.content-content-types',
			placement: 'right',
			title: 'Structured Content Types',
			content: 'Your blueprint pre-configured content types and starter entries ready to edit.',
		},
		{
			target: 'admin.nav.content-menus',
			placement: 'right',
			title: 'Navigation Menus',
			content: 'Update primary and footer links that point directly to your starter pages.',
		},
		{
			target: 'admin.nav.plugins',
			placement: 'right',
			title: 'Plugins',
			content: 'Review recommended plugins activated with this blueprint or install more from the store.',
		},
		{
			target: 'admin.nav.settings',
			placement: 'right',
			title: 'Site Settings',
			content: 'Configure domain, locale, and security defaults, then open the Front-End Editor to design visually.',
		},
	];
}

export function registerBlueprintAdminTour(blueprint: BlueprintTourSummary, editorUrl?: string): string {
	const tourId = blueprint.adminTourId || `blueprint:${blueprint.slug}:admin`;
	const tourApi = getTourApi();
	if (!tourApi) {
		return tourId;
	}

	registerAdminBlueprintActions();

	const sanitizedSteps = Array.isArray(blueprint.tourStepsAdmin)
		? blueprint.tourStepsAdmin.map(sanitizeTourStep).filter((s): s is BlueprintTourStep => s !== null)
		: [];
	const baseSteps = sanitizedSteps.length > 0 ? sanitizedSteps : defaultAdminTourSteps(blueprint.name);

	if (editorUrl && /^https?:\/\//i.test(editorUrl) && baseSteps.length > 0) {
		const last = baseSteps[baseSteps.length - 1];
		baseSteps[baseSteps.length - 1] = {
			...last,
			content: `${last.content} Ready for visual editing? Open your site in the Front-End Editor.`,
		};
	}

	tourApi.register({
		id: tourId,
		name: `${blueprint.name} Onboarding`,
		steps: baseSteps,
	});

	return tourId;
}

export function startBlueprintAdminTour(blueprint: BlueprintTourSummary, editorUrl?: string): void {
	const tourApi = getTourApi();
	if (!tourApi) {
		return;
	}
	const tourId = registerBlueprintAdminTour(blueprint, editorUrl);

	// Clean up any previous subscription for this tour before starting again.
	const prevUnsub = activeSubscriptions.get(tourId);
	if (prevUnsub) {
		prevUnsub();
		activeSubscriptions.delete(tourId);
	}

	if (typeof tourApi.on === 'function') {
		let wasActive = false;
		const unsub = tourApi.on((state: { tourId?: string | null } | null) => {
			if (state?.tourId === tourId) {
				wasActive = true;
			} else if (wasActive && (!state || state.tourId !== tourId)) {
				markTourCompleted(tourId);
				unsub();
				activeSubscriptions.delete(tourId);
			}
		});
		if (typeof unsub === 'function') {
			activeSubscriptions.set(tourId, unsub);
		}
	}

	tourApi.start(tourId);
}
