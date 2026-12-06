<script lang="ts">
	import { onMount } from 'svelte';
	import { PageHeader, Button, Card, LoadingState } from '@iikiti/ui';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	let settings = $state<Record<string, any> | null>(null);
	let objectTypes = $state<Array<{ type: string; label: string; category: string }>>([]);
	let blockedKeywordsText = $state('');
	let loading = $state(true);
	let saving = $state(false);
	let message = $state<string | null>(null);

	async function loadSettings() {
		loading = true;
		try {
			const data = await api.get<{
				settings: Record<string, any>;
				availableObjectTypes: Array<{ type: string; label: string; category: string }>;
			}>('/api/admin/plugins/iikiti-comments/settings');
			settings = data.settings;
			objectTypes = data.availableObjectTypes || [];
			blockedKeywordsText = Array.isArray(data.settings?.blockedKeywords) ? data.settings.blockedKeywords.join(', ') : '';
		} finally {
			loading = false;
		}
	}

	function toggleObjectType(type: string) {
		if (!settings) return;
		const list: string[] = Array.isArray(settings.allowedObjectTypes) ? [...settings.allowedObjectTypes] : [];
		const idx = list.indexOf(type);
		if (idx >= 0) list.splice(idx, 1);
		else list.push(type);
		settings.allowedObjectTypes = list;
	}

	async function save() {
		if (!settings) return;
		saving = true;
		message = null;
		try {
			const payload = {
				...settings,
				blockedKeywords: blockedKeywordsText.split(',').map((s) => s.trim()).filter(Boolean),
			};
			const res = await api.put<{ ok: boolean; settings: Record<string, any> }>('/api/admin/plugins/iikiti-comments/settings', payload);
			if (res.settings) settings = res.settings;
			message = 'Settings saved.';
		} catch (e) {
			message = e instanceof Error ? e.message : 'Failed to save settings.';
		} finally {
			saving = false;
		}
	}

	onMount(() => {
		void loadSettings();
	});
</script>

<PageHeader title="Comment Settings" description="Configure allowed object types, moderation rules, and form/spam/CAPTCHA protections." />

{#if loading || !settings}
	<LoadingState message="Loading settings…" />
{:else}
	<div class="space-y-4">
		<Card>
			<h3 class="font-semibold mb-2">Allowed Object Types</h3>
			<div class="flex flex-wrap gap-3">
				{#each objectTypes as ot (ot.type)}
					<label class="flex items-center gap-1.5">
						<input
							type="checkbox"
							checked={settings.allowedObjectTypes?.includes(ot.type)}
							onchange={() => toggleObjectType(ot.type)}
						/>
						<span>{ot.label} ({ot.type})</span>
					</label>
				{/each}
			</div>
		</Card>

		<Card>
			<h3 class="font-semibold mb-2">Access, Auto-Close & Moderation</h3>
			<div class="grid gap-3">
				<label class="flex items-center gap-2">
					<input type="checkbox" bind:checked={settings.requireLogin} />
					<span>Require login to comment</span>
				</label>
				<label class="flex items-center gap-2">
					<span>Auto-close comments after (days, blank = never):</span>
					<input type="number" min="0" class="border rounded px-2 py-1 w-24" bind:value={settings.autoCloseAfterDays} />
				</label>
				<label class="flex items-center gap-2">
					<span>Moderation Mode:</span>
					<select class="border rounded px-2 py-1" bind:value={settings.moderationMode}>
						<option value="moderate_all">Moderate all comments</option>
						<option value="require_prior_approval">Require prior approved comment (by user or email)</option>
						<option value="auto_approve">Auto-approve (unless flagged as spam)</option>
					</select>
				</label>
				<label class="flex items-center gap-2">
					<input type="checkbox" bind:checked={settings.threadingEnabled} />
					<span>Enable threaded replies</span>
				</label>
				<label class="flex items-center gap-2">
					<span>Max thread depth (0–6):</span>
					<input type="number" min="0" max="6" class="border rounded px-2 py-1 w-20" bind:value={settings.maxThreadDepth} />
				</label>
				<label class="flex items-center gap-2">
					<input type="checkbox" bind:checked={settings.allowAuthorUrl} />
					<span>Allow commenter website URL</span>
				</label>
				<label class="flex items-center gap-2">
					<span>Max body length (characters):</span>
					<input type="number" min="100" max="20000" class="border rounded px-2 py-1 w-28" bind:value={settings.maxBodyLength} />
				</label>
				<label class="flex items-center gap-2">
					<input type="checkbox" bind:checked={settings.allowUserDelete} />
					<span>Allow logged-in users to delete their own comments</span>
				</label>
				<label class="flex items-center gap-2">
					<input type="checkbox" bind:checked={settings.allowUserEdit} />
					<span>Allow logged-in users to edit their own comments</span>
				</label>
				{#if settings.allowUserEdit}
					<label class="flex items-center gap-2">
						<span>Edit window (minutes):</span>
						<input type="number" min="1" max="1440" class="border rounded px-2 py-1 w-24" bind:value={settings.userEditWindowMinutes} />
					</label>
					<label class="flex items-center gap-2">
						<input type="checkbox" bind:checked={settings.remoderateOnEdit} />
						<span>Re-moderate edited comments</span>
					</label>
				{/if}
			</div>
		</Card>

		<Card>
			<h3 class="font-semibold mb-2">Form & Spam Protection (iikiti-forms & iikiti-captcha)</h3>
			<div class="grid gap-2">
				<label class="flex items-center gap-2"><input type="checkbox" bind:checked={settings.honeypotEnabled} /> <span>Honeypot field</span></label>
				<label class="flex items-center gap-2"><input type="checkbox" bind:checked={settings.timeTrapEnabled} /> <span>Signed form timing check</span></label>
				<label class="flex items-center gap-2"><input type="checkbox" bind:checked={settings.duplicateCheckEnabled} /> <span>Duplicate burst protection</span></label>
				<label class="flex items-center gap-2"><input type="checkbox" bind:checked={settings.contentHeuristicsEnabled} /> <span>Content heuristics (max links &amp; blocked keywords)</span></label>
				{#if settings.contentHeuristicsEnabled}
					<label class="flex items-center gap-2">
						<span>Max links:</span>
						<input type="number" min="0" max="50" class="border rounded px-2 py-1 w-20" bind:value={settings.maxLinks} />
					</label>
					<label class="flex items-center gap-2">
						<span>Blocked keywords (comma-separated):</span>
						<input type="text" class="border rounded px-2 py-1 flex-1" bind:value={blockedKeywordsText} />
					</label>
				{/if}
				<label class="flex items-center gap-2"><input type="checkbox" bind:checked={settings.captchaEnabled} /> <span>CAPTCHA / reCAPTCHA integration (when iikiti-captcha is active)</span></label>
				<label class="flex items-center gap-2"><input type="checkbox" bind:checked={settings.rateLimitEnabled} /> <span>Submission rate limiting</span></label>
				<label class="flex items-center gap-2"><input type="checkbox" bind:checked={settings.firewallStrikesEnabled} /> <span>Security Firewall auto-ban strikes</span></label>
				<label class="flex items-center gap-2">
					<span>Spam score threshold:</span>
					<input type="number" min="1" max="200" class="border rounded px-2 py-1 w-24" bind:value={settings.spamThreshold} />
				</label>
			</div>
		</Card>

		<div class="flex items-center gap-3">
			<Button onclick={save} disabled={saving}>{saving ? 'Saving…' : 'Save Settings'}</Button>
			{#if message}<span>{message}</span>{/if}
		</div>
	</div>
{/if}
