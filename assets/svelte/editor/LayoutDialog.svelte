<script lang="ts">
	import { layoutDialogOpen, closeLayoutDialog } from './state';
	import { notifications } from '../../js/iikiti/notifications.js';
	import ModalDialog from '$components/ModalDialog.svelte';
	import RuleBuilder from '../shared/RuleBuilder.svelte';

	/**
	 * Layout dialog: lists the global shells (header, footer, sidebars, dialogs)
	 * grouped by role and lets an editor add, edit, enable and delete them.
	 *
	 * Uses the admin shell resource API with the current user's API token.
	 */

	import { apiBase, apiToken, apiSiteHost, apiSiteScheme } from './state';
	const SHELLS_URL = '/admin/shells';

	type Shell = {
		id: number | null;
		name: string;
		role: string;
		priority: number;
		enabled: boolean;
		displayRules: { rule: string; config: Record<string, unknown> }[];
		blocks: unknown[];
	};

	const ROLE_OPTIONS = [
		{ value: 'header', label: 'Header' },
		{ value: 'footer', label: 'Footer' },
		{ value: 'aside', label: 'Sidebar' },
		{ value: 'dialog', label: 'Dialog' },
	];

	let shells = $state<Shell[]>([]);
	let loading = $state(false);
	let saving = $state(false);
	let error = $state('');
	let rulesValid = $state(true);
	let availableRules = $state<{ name: string; label: string }[] | undefined>(undefined);

	/** The shell currently being edited; null when only the list is shown. */
	let editing = $state<Shell | null>(null);
	let rulesText = $state('[]');

	const grouped = $derived(
		ROLE_OPTIONS.map((role) => ({
			...role,
			shells: shells.filter((s) => s.role === role.value).sort((a, b) => a.priority - b.priority),
		})),
	);

	function headers(): HeadersInit {
		return {
			'Content-Type': 'application/json',
			'X-AUTH-TOKEN': $apiToken,
			'X-SITE-HOST': $apiSiteHost,
			'X-SITE-SCHEME': $apiSiteScheme,
			Accept: 'application/json',
		};
	}

	async function load() {
		loading = true;
		error = '';
		try {
			const [res, metaRes] = await Promise.all([
				fetch(`${$apiBase}${SHELLS_URL}`, { credentials: 'include', headers: headers() }),
				fetch(`${$apiBase}/admin/templates/meta`, { credentials: 'include', headers: headers() }).catch(() => null),
			]);
			if (!res.ok) throw new Error(`Load failed (${res.status})`);
			const data = await res.json();
			shells = (data['hydra:member'] ?? data.member ?? data.shells ?? []) as Shell[];
			if (metaRes && metaRes.ok) {
				const meta = await metaRes.json().catch(() => null);
				if (Array.isArray(meta?.rules) && meta.rules.length > 0) {
					availableRules = meta.rules.map((r: { name: string; label?: string }) => ({ name: r.name, label: r.label ?? r.name }));
				}
			}
		} catch (e) {
			error = e instanceof Error ? e.message : 'Load failed';
		} finally {
			loading = false;
		}
	}

	function startNew(role: string) {
		editing = { id: null, name: '', role, priority: 0, enabled: true, displayRules: [], blocks: [] };
		rulesText = '[]';
		rulesValid = true;
	}

	function startEdit(shell: Shell) {
		const snapRules = Array.isArray(shell.displayRules) ? $state.snapshot(shell.displayRules) : [];
		editing = { ...$state.snapshot(shell), displayRules: snapRules };
		rulesText = JSON.stringify(snapRules, null, 2);
		rulesValid = true;
	}

	async function save() {
		if (!editing || saving || !rulesValid) return;
		let rules: Shell['displayRules'];
		try {
			rules = JSON.parse(rulesText);
		} catch {
			error = 'Display rules must be valid JSON.';
			return;
		}
		saving = true;
		error = '';
		try {
			const payload = { ...editing, displayRules: rules };
			const isNew = editing.id === null;
			const url = `${$apiBase}${isNew ? SHELLS_URL : `${SHELLS_URL}/${editing.id}`}`;

			const res = await fetch(url, {
				method: isNew ? 'POST' : 'PUT',
				credentials: 'include',
				headers: headers(),
				body: JSON.stringify(payload),
			});
			if (!res.ok) {
				const body = await res.json().catch(() => ({}));
				if (res.status === 403 && body?.code === 'reauthentication_required' && typeof body?.reauthUrl === 'string' && /^\/(?![/\\])/.test(body.reauthUrl)) {
					window.location.assign(body.reauthUrl);
					return;
				}
				error = (body.error ?? body.detail ?? `Save failed (${res.status})`) as string;
				return;
			}
			editing = null;
			error = '';
			await load();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Save failed';
		} finally {
			saving = false;
		}
	}

	async function remove(shell: Shell) {
		if (shell.id === null || !window.confirm(`Delete layout "${shell.name}"?`)) return;
		try {
			const res = await fetch(`${$apiBase}${SHELLS_URL}/${shell.id}`, {
				method: 'DELETE',
				credentials: 'include',
				headers: headers(),
			});
			if (!res.ok) {
				const body = await res.json().catch(() => ({}));
				if (res.status === 403 && body?.code === 'reauthentication_required' && typeof body?.reauthUrl === 'string' && /^\/(?![/\\])/.test(body.reauthUrl)) {
					window.location.assign(body.reauthUrl);
					return;
				}
				notifications.notify({ message: (body.error ?? 'Delete failed') as string, type: 'error' });
				return;
			}
			await load();
		} catch {
			notifications.notify({ message: 'Delete failed', type: 'error' });
		}
	}

	function handleClose() {
		if (saving) return;
		editing = null;
		error = '';
		closeLayoutDialog();
	}

	$effect(() => {
		if ($layoutDialogOpen) {
			editing = null;
			error = '';
			void load();
		}
	});
</script>

{#if $layoutDialogOpen}
	<ModalDialog title="Layout" closeable={!saving} onClose={handleClose}>
		{#if error}<p class="iikiti-layout__error" role="alert">{error}</p>{/if}
		{#if loading}<p>Loading…</p>{/if}

		{#if editing}
			<form class="iikiti-layout__form" onsubmit={(e) => { e.preventDefault(); void save(); }}>
				<label>Name <input bind:value={editing.name} required /></label>
				<label>
					Role
					<select bind:value={editing.role}>
						{#each ROLE_OPTIONS as role (role.value)}
							<option value={role.value}>{role.label}</option>
						{/each}
					</select>
				</label>
				<label>Priority <input type="number" bind:value={editing.priority} /></label>
				<label><input type="checkbox" bind:checked={editing.enabled} /> Enabled</label>
				<div>
					<strong>Display rules</strong>
					{#key editing.id ?? 'new'}
						<RuleBuilder
							rules={editing.displayRules}
							{availableRules}
							showPriority={false}
							onchange={(next) => {
								if (editing) {
									editing.displayRules = next;
									rulesText = JSON.stringify(next, null, 2);
								}
							}}
							onvaliditychange={(valid) => (rulesValid = valid)}
						/>
					{/key}
				</div>
				<div class="iikiti-layout__actions">
					<button type="button" onclick={() => (editing = null)} disabled={saving}>Cancel</button>
					<button type="submit" disabled={saving || !rulesValid}>{saving ? 'Saving…' : 'Save'}</button>
				</div>
			</form>
		{:else}
			{#each grouped as group (group.value)}
				<section class="iikiti-layout__group" data-shell-role={group.value}>
					<header>
						<h3>{group.label}</h3>
						<button type="button" onclick={() => startNew(group.value)}>+ Add</button>
					</header>
					{#if group.shells.length === 0}
						<p class="iikiti-layout__empty">No {group.label.toLowerCase()} shells.</p>
					{:else}
						<ul>
							{#each group.shells as shell (shell.id)}
								<li>
									<button type="button" onclick={() => startEdit(shell)}>
										{shell.name || '(unnamed)'} <small>priority {shell.priority}{shell.enabled ? '' : ' · disabled'}</small>
									</button>
									<button type="button" aria-label="Delete {shell.name}" onclick={() => remove(shell)}>Delete</button>
								</li>
							{/each}
						</ul>
					{/if}
				</section>
			{/each}
		{/if}
	</ModalDialog>
{/if}

<style>
	.iikiti-layout__group { margin-bottom: 1rem; }
	.iikiti-layout__group header { display: flex; justify-content: space-between; align-items: center; }
	.iikiti-layout__group ul { list-style: none; padding: 0; margin: 0.25rem 0 0; }
	.iikiti-layout__group li { display: flex; gap: 0.5rem; align-items: center; margin-bottom: 0.25rem; }
	.iikiti-layout__empty { opacity: 0.7; font-size: 1rem; }
	.iikiti-layout__form { display: grid; gap: 0.6rem; }
	.iikiti-layout__form label { display: grid; gap: 0.25rem; font-size: 1rem; }
	.iikiti-layout__actions { display: flex; justify-content: flex-end; gap: 0.5rem; }
	.iikiti-layout__error { color: #b42318; font-size: 1rem; }
	.iikiti-layout__hint { font-size: 1rem; opacity: 0.75; }
</style>
