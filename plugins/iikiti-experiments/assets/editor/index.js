export function registerExperimentsEditor(sidebar) {
	if (!sidebar?.registerSettingsSection) return;

	sidebar.registerSettingsSection({
		id: 'iikiti-experiments-page',
		label: 'Experiments',
		icon: 'flask-conical',
		order: 68,
		targetTypes: ['page', 'site_home'],
		build: () => [
			{
				kind: 'info',
				text: 'Manage active A/B tests and personalization rules for this page in Admin → Experiments.',
			},
		],
	});
}

if (typeof window !== 'undefined') {
	const register = () => registerExperimentsEditor(window.iikiti?.editor?.sidebar);
	if (window.iikiti?.editor?.sidebar?.registerSettingsSection) {
		register();
	} else if (typeof window.iikiti?.whenReady === 'function') {
		window.iikiti.whenReady('editor.sidebar').then(register);
	}
}
