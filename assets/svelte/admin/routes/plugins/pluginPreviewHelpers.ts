export interface PluginActionConflict {
	site: string | number;
	plugin: string;
	action: string;
}

export interface PluginPreviewState {
	conflicts?: PluginActionConflict[];
	primaryCategoryConflict?: {
		plugin: string;
		pluginName: string;
		category: string;
	} | null;
}

export function computeEffectiveConflicts(
	preview: PluginPreviewState | null | undefined,
	mode: 'install' | 'update' | 'enable',
	activateAfterInstall: boolean,
	selectedSiteIds: string[],
): PluginActionConflict[] {
	const all = preview?.conflicts ?? [];
	if (mode === 'install' && !activateAfterInstall) {
		return [];
	}
	if (selectedSiteIds.length > 0) {
		return all.filter((c) => selectedSiteIds.includes(String(c.site)));
	}
	return all;
}

export function canConfirmPluginAction(
	preview: PluginPreviewState | null | undefined,
	effectiveConflicts: PluginActionConflict[],
	forceConflicts: boolean,
	loading: boolean,
	submitting: boolean,
): boolean {
	if (loading || submitting || !preview) {
		return false;
	}
	if (preview.primaryCategoryConflict) {
		return false;
	}
	if (effectiveConflicts.length > 0 && !forceConflicts) {
		return false;
	}
	return true;
}
