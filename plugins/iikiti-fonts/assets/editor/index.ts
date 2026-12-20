import FontFamilyControl from './FontFamilyControl.svelte';

export function registerFontsEditor(sidebar: any) {
	if (!sidebar?.registerFieldControl) return;
	sidebar.registerFieldControl('fontFamily', FontFamilyControl, { priority: 10 });
}

if (typeof window !== 'undefined') {
	const register = () => registerFontsEditor((window as any).iikiti?.editor?.sidebar);
	if ((window as any).iikiti?.editor?.sidebar) {
		register();
	} else if (typeof (window as any).iikiti?.whenReady === 'function') {
		(window as any).iikiti.whenReady('editor.sidebar').then(register);
	}
}
