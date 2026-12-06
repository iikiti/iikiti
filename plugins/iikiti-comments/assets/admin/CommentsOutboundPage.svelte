<script lang="ts">
	import { onMount } from 'svelte';
	import { PageHeader, Button, Card, LoadingState } from '@iikiti/ui';
	import type { ApiClient } from '$lib/api';

	interface Props {
		api: ApiClient;
	}

	let { api }: Props = $props();

	let notifications = $state<Array<Record<string, any>>>([]);
	let integrations = $state<Array<Record<string, any>>>([]);
	let providers = $state<Array<{ key: string; label: string }>>([]);
	let loading = $state(true);

	let newNotifName = $state('');
	let newNotifMode = $state('custom_emails');
	let newNotifEmails = $state('');

	let newIntegName = $state('');
	let newIntegProvider = $state('');

	async function loadAll() {
		loading = true;
		try {
			const [nData, iData] = await Promise.all([
				api.get<{ items: Array<Record<string, any>> }>('/api/admin/plugins/iikiti-comments/outbound/notifications'),
				api.get<{ items: Array<Record<string, any>>; providers: Array<{ key: string; label: string }> }>('/api/admin/plugins/iikiti-comments/outbound/integrations'),
			]);
			notifications = nData.items || [];
			integrations = iData.items || [];
			providers = iData.providers || [];
			if (!newIntegProvider && providers.length > 0) {
				newIntegProvider = providers[0].key;
			}
		} finally {
			loading = false;
		}
	}

	async function addNotification() {
		if (!newNotifName.trim()) return;
		const triggerEvents = newNotifMode === 'parent_author'
			? ['comment.reply_created']
			: ['comment.pending', 'comment.approved'];
		await api.post('/api/admin/plugins/iikiti-comments/outbound/notifications', {
			name: newNotifName.trim(),
			recipientMode: newNotifMode,
			recipientEmails: newNotifEmails.split(',').map((s) => s.trim()).filter(Boolean),
			triggerEvents,
		});
		newNotifName = '';
		newNotifEmails = '';
		await loadAll();
	}

	async function deleteNotification(id: number) {
		await api.delete(`/api/admin/plugins/iikiti-comments/outbound/notifications/${id}`);
		await loadAll();
	}

	async function addIntegration() {
		if (!newIntegName.trim() || !newIntegProvider) return;
		await api.post('/api/admin/plugins/iikiti-comments/outbound/integrations', {
			name: newIntegName.trim(),
			providerKey: newIntegProvider,
			triggerEvents: ['comment.approved'],
		});
		newIntegName = '';
		await loadAll();
	}

	async function deleteIntegration(id: number) {
		await api.delete(`/api/admin/plugins/iikiti-comments/outbound/integrations/${id}`);
		await loadAll();
	}

	onMount(() => {
		void loadAll();
	});
</script>

<PageHeader title="Comment Notifications & Integrations" description="Configure email notifications, third-party integrations, and view webhook/Outbound Registry links." />

{#if loading}
	<LoadingState message="Loading outbound channels…" />
{:else}
	<div class="space-y-4">
		<Card>
			<h3 class="font-semibold mb-2">Email Notification Rules</h3>
			<div class="flex flex-wrap gap-2 mb-3">
				<input class="border rounded px-2 py-1" placeholder="Rule name" bind:value={newNotifName} />
				<select class="border rounded px-2 py-1" bind:value={newNotifMode}>
					<option value="custom_emails">Custom emails</option>
					<option value="target_author">Post / Object author</option>
					<option value="parent_author">Parent comment author (approved replies only)</option>
				</select>
				{#if newNotifMode === 'custom_emails'}
					<input class="border rounded px-2 py-1" placeholder="admin@example.com, mod@example.com" bind:value={newNotifEmails} />
				{/if}
				<Button onclick={addNotification}>Add Rule</Button>
			</div>
			<ul class="space-y-2">
				{#each notifications as rule (rule.id)}
					<li class="flex justify-between items-center border-b pb-1">
						<span><strong>{rule.name}</strong> ({rule.recipient_mode})</span>
						<Button size="sm" variant="danger" onclick={() => deleteNotification(rule.id)}>Delete</Button>
					</li>
				{/each}
			</ul>
		</Card>

		<Card>
			<h3 class="font-semibold mb-2">Third-Party Integrations</h3>
			{#if providers.length > 0}
				<div class="flex flex-wrap gap-2 mb-3">
					<input class="border rounded px-2 py-1" placeholder="Integration rule name" bind:value={newIntegName} />
					<select class="border rounded px-2 py-1" bind:value={newIntegProvider}>
						{#each providers as p (p.key)}
							<option value={p.key}>{p.label}</option>
						{/each}
					</select>
					<Button onclick={addIntegration}>Add Integration</Button>
				</div>
			{:else}
				<p class="text-sm opacity-75 mb-2">No form integration providers installed (e.g. Zapier, Constant Contact).</p>
			{/if}
			<ul class="space-y-2">
				{#each integrations as rule (rule.id)}
					<li class="flex justify-between items-center border-b pb-1">
						<span><strong>{rule.name}</strong> ({rule.provider_key})</span>
						<Button size="sm" variant="danger" onclick={() => deleteIntegration(rule.id)}>Delete</Button>
					</li>
				{/each}
			</ul>
		</Card>
	</div>
{/if}
