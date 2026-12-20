<script lang="ts">
	import { onMount } from 'svelte';

	interface Props {
		api: any;
		onNavigate?: (path: string) => void;
	}

	let { api, onNavigate }: Props = $props();

	let loading = $state(true);
	let saving = $state(false);
	let message = $state('');
	let error = $state('');
	let siteId = $state(0);
	let timeZone = $state('UTC');
	let digestHourLocal = $state(9);
	let digestDayOfWeek = $state(1);
	let channels = $state<Array<{ key: string; label: string; supportsDigest: boolean }>>([]);
	let categories = $state<Array<{
		key: string;
		label: string;
		description: string;
		group: string;
		channels: Record<string, string>;
	}>>([]);

	const DAYS = [
		{ value: 1, label: 'Monday' },
		{ value: 2, label: 'Tuesday' },
		{ value: 3, label: 'Wednesday' },
		{ value: 4, label: 'Thursday' },
		{ value: 5, label: 'Friday' },
		{ value: 6, label: 'Saturday' },
		{ value: 7, label: 'Sunday' },
	];

	async function load(): Promise<void> {
		loading = true;
		error = '';
		try {
			const data = await api.request('/admin/notifications/preferences');
			siteId = Number(data?.siteId ?? 0);
			timeZone = data?.timeZone ?? 'UTC';
			digestHourLocal = Number(data?.digestHourLocal ?? 9);
			digestDayOfWeek = Number(data?.digestDayOfWeek ?? 1);
			channels = Array.isArray(data?.channels) ? data.channels : [];
			categories = Array.isArray(data?.categories) ? data.categories : [];
		} catch (e: any) {
			error = e?.message ?? 'Failed to load notification preferences.';
		} finally {
			loading = false;
		}
	}

	async function save(): Promise<void> {
		saving = true;
		message = '';
		error = '';
		try {
			const clampedHour = Math.max(0, Math.min(23, Math.floor(Number(digestHourLocal) || 0)));
			digestHourLocal = clampedHour;
			const preferences: Array<{ category: string; channel: string; cadence: string }> = [];
			for (const cat of categories) {
				for (const ch of channels) {
					preferences.push({
						category: cat.key,
						channel: ch.key,
						cadence: cat.channels[ch.key] ?? 'off',
					});
				}
			}
			await api.request('/admin/notifications/preferences', {
				method: 'PUT',
				body: JSON.stringify({
					siteId,
					digestHourLocal: clampedHour,
					digestDayOfWeek: Number(digestDayOfWeek),
					preferences,
				}),
			});
			message = 'Notification preferences saved.';
		} catch (e: any) {
			error = e?.message ?? 'Failed to save notification preferences.';
		} finally {
			saving = false;
		}
	}

	onMount(() => {
		void load();
	});
</script>

<div class="space-y-4">
	<div class="flex flex-wrap items-center justify-between gap-3">
		<div>
			<h2 class="text-xl font-semibold text-text">Notification Preferences</h2>
			<p class="text-sm text-muted">Digest schedule is evaluated in your timezone ({timeZone}).</p>
		</div>
		<div class="flex items-center gap-2">
			<button type="button" class="admin-btn admin-btn-ghost" onclick={() => onNavigate ? onNavigate('/notifications') : (window.location.hash = '#/notifications')}>
				Back to Inbox
			</button>
			<button type="button" class="admin-btn admin-btn-primary" disabled={saving || loading} onclick={save}>
				{saving ? 'Saving...' : 'Save Preferences'}
			</button>
		</div>
	</div>

	{#if message}
		<div class="rounded-lg border border-success/30 bg-success/10 p-3 text-sm text-success">{message}</div>
	{/if}
	{#if error}
		<div class="rounded-lg border border-danger/30 bg-danger/10 p-3 text-sm text-danger">{error}</div>
	{/if}

	<div class="grid gap-4 rounded-lg border bg-surface p-4 sm:grid-cols-2">
		<label class="block text-sm">
			<span class="font-medium text-text">Digest Hour (local time)</span>
			<input
				type="number"
				min="0"
				max="23"
				bind:value={digestHourLocal}
				class="mt-1 w-full rounded border bg-bg px-3 py-2 text-sm text-text"
			/>
		</label>
		<label class="block text-sm">
			<span class="font-medium text-text">Weekly Digest Day</span>
			<select bind:value={digestDayOfWeek} class="mt-1 w-full rounded border bg-bg px-3 py-2 text-sm text-text">
				{#each DAYS as day}
					<option value={day.value}>{day.label}</option>
				{/each}
			</select>
		</label>
	</div>

	<div class="overflow-x-auto rounded-lg border bg-surface">
		{#if loading}
			<p class="p-6 text-center text-sm text-muted">Loading preferences...</p>
		{:else}
			<table class="w-full text-left text-sm">
				<thead class="border-b bg-surface-hover">
					<tr>
						<th class="px-4 py-2 font-medium text-text">Category</th>
						{#each channels as ch (ch.key)}
							<th class="px-4 py-2 font-medium text-text">{ch.label}</th>
						{/each}
					</tr>
				</thead>
				<tbody>
					{#each categories as cat (cat.key)}
						<tr class="border-b last:border-b-0">
							<td class="px-4 py-3">
								<div class="font-medium text-text">{cat.label}</div>
								<div class="text-xs text-muted">{cat.description}</div>
							</td>
							{#each channels as ch (ch.key)}
								<td class="px-4 py-3">
									<select
										class="rounded border bg-bg px-2 py-1 text-xs text-text"
										aria-label={`${cat.label} — ${ch.label}`}
										bind:value={cat.channels[ch.key]}
									>
										<option value="instant">Instant</option>
										{#if ch.supportsDigest}
											<option value="daily">Daily</option>
											<option value="weekly">Weekly</option>
										{/if}
										<option value="off">Off</option>
									</select>
								</td>
							{/each}
						</tr>
					{/each}
				</tbody>
			</table>
		{/if}
	</div>
</div>
