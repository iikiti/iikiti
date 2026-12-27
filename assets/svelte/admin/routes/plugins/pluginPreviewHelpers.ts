export interface PluginActionConflict {
	site: string | number;
	plugin: string;
	action: string;
}

export interface PluginPreviewState {
	security?: {
		isExternal?: boolean;
		source?: string;
		state?: string;
	};
	conflicts?: PluginActionConflict[];
	primaryCategoryConflict?: {
		plugin: string;
		pluginName: string;
		category: string;
	} | null;
}

export function isExternalPreview(preview: PluginPreviewState | null | undefined): boolean {
	if (!preview) {
		return false;
	}
	return Boolean(
		preview.security?.isExternal ||
			preview.security?.source === 'external_git' ||
			preview.security?.source === 'external_archive' ||
			preview.security?.state === 'unverified_external',
	);
}

export function requiresExternalWarningAck(
	preview: PluginPreviewState | null | undefined,
	mode: 'install' | 'update' | 'enable',
): boolean {
	return mode !== 'enable' && isExternalPreview(preview);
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
	acknowledgeSecurityWarning = false,
	mode: 'install' | 'update' | 'enable' = 'install',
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
	if (requiresExternalWarningAck(preview, mode) && !acknowledgeSecurityWarning) {
		return false;
	}
	return true;
}

export function getConfirmDisabledReason(
	preview: PluginPreviewState | null | undefined,
	effectiveConflicts: PluginActionConflict[],
	forceConflicts: boolean,
	acknowledgeSecurityWarning: boolean,
	mode: 'install' | 'update' | 'enable',
): string | null {
	if (!preview) {
		return null;
	}
	if (preview.primaryCategoryConflict) {
		return 'Blocked by primary category conflict with an installed plugin.';
	}
	if (effectiveConflicts.length > 0 && !forceConflicts) {
		return 'Resolve or explicitly override action conflicts in the Permissions tab to continue.';
	}
	if (requiresExternalWarningAck(preview, mode) && !acknowledgeSecurityWarning) {
		return 'Acknowledge the unmonitored external plugin warning above to continue.';
	}
	return null;
}
