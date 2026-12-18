<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();
	let loading = $state(true);
	let saving = $state(false);
	let error = $state('');
	let message = $state('');

	let unresolvedPublishPolicy = $state<'off' | 'warn' | 'block'>('warn');
	let notifyMentionsEmail = $state(true);
	let syncReviewTasks = $state(true);
	let autoResolveOnPublish = $state(false);

	async function load() {
		loading = true;
		error = '';
		try {
			const data = await api.request('/admin/plugins/iikiti-editorial-comments/settings');
			unresolvedPublishPolicy = data.unresolvedPublishPolicy ?? 'warn';
			notifyMentionsEmail = Boolean(data.notifyMentionsEmail ?? true);
			syncReviewTasks = Boolean(data.syncReviewTasks ?? true);
			autoResolveOnPublish = Boolean(data.autoResolveOnPublish ?? false);
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to load editorial comments settings.';
		} finally {
			loading = false;
		}
	}

	async function save(event: Event) {
		event.preventDefault();
		saving = true;
		error = '';
		message = '';
		try {
			await api.request('/admin/plugins/iikiti-editorial-comments/settings', {
				method: 'PUT',
				body: JSON.stringify({
					unresolvedPublishPolicy,
					notifyMentionsEmail,
					syncReviewTasks,
					autoResolveOnPublish,
				}),
			});
			message = 'Editorial comments settings saved.';
		} catch (cause) {
			error = cause instanceof Error ? cause.message : 'Unable to save settings.';
		} finally {
			saving = false;
		}
	}

	onMount(() => {
		void load();
	});
</script>

<section class="mx-auto max-w-2xl space-y-6 p-6">
	<header>
		<p class="text-xs uppercase tracking-[0.24em] text-text-muted">Editorial collaboration</p>
		<h1 class="mt-1 text-2xl font-semibold text-text">Editorial comments</h1>
		<p class="mt-1 text-sm text-text-muted">Configure private block-level review threads, @mention alerts, and workflow task synchronization for this site.</p>
	</header>

	{#if error}<div role="alert" class="rounded border border-danger/30 bg-danger/5 px-4 py-3 text-sm text-danger">{error}</div>{/if}
	{#if message}<div role="status" class="rounded border border-success/30 bg-success/5 px-4 py-3 text-sm text-success">{message}</div>{/if}

	{#if loading}
		<p class="text-sm text-text-muted">Loading settings...</p>
	{:else}
		<form class="space-y-5 rounded-lg border border-border bg-surface p-5" onsubmit={save}>
			<div>
				<label for="ec-policy" class="block text-sm font-medium text-text">Unresolved thread policy on approve/publish</label>
				<select id="ec-policy" class="admin-input mt-1 w-full" bind:value={unresolvedPublishPolicy}>
					<option value="off">Off (ignore unresolved threads)</option>
					<option value="warn">Warn (prompt reviewer in editor, allow proceed)</option>
					<option value="block">Block (enforce server-side until all threads are resolved)</option>
				</select>
			</div>

			<label class="flex items-start gap-3">
				<input type="checkbox" class="mt-1" bind:checked={notifyMentionsEmail} />
				<span>
					<span class="block text-sm font-medium text-text">Email @mentions and thread replies</span>
					<span class="block text-xs text-text-muted">Send notifications through the configured Email Sender provider.</span>
				</span>
			</label>

			<label class="flex items-start gap-3">
				<input type="checkbox" class="mt-1" bind:checked={syncReviewTasks} />
				<span>
					<span class="block text-sm font-medium text-text">Sync @mention tasks with Workflow Task Inbox</span>
					<span class="block text-xs text-text-muted">Create supplemental review tasks during <code>in_review</code> and complete them when threads are resolved or leave review.</span>
				</span>
			</label>

			<label class="flex items-start gap-3">
				<input type="checkbox" class="mt-1" bind:checked={autoResolveOnPublish} />
				<span>
					<span class="block text-sm font-medium text-text">Auto-resolve open threads on publish</span>
					<span class="block text-xs text-text-muted">Automatically resolve remaining open threads when content is published.</span>
				</span>
			</label>

			<div class="flex justify-end">
				<button type="submit" class="iikiti-btn iikiti-btn--primary" disabled={saving}>
					{saving ? 'Saving...' : 'Save settings'}
				</button>
			</div>
		</form>
	{/if}
</section>
