<script lang="ts">
	import type { ApiClient } from '$lib/api';

	interface Policy {
		mode: 'normal' | 'read_only' | 'maintenance';
		title: string;
		message: string;
		retryAfterSeconds: number;
		estimatedEndAt: string | null;
		logoUrl: string | null;
		allowlistedCidrs: string[];
		bypassAdmins: boolean;
	}

	interface SitePolicyRow {
		siteId: number | string;
		name: string;
		domain: string;
		policy: Policy;
	}

	interface Props {
		api: ApiClient;
		canManageGlobal: boolean;
		globalPolicy: Policy | null;
		sitePolicies: SitePolicyRow[];
		onSaved: () => void;
	}

	let { api, canManageGlobal, globalPolicy, sitePolicies, onSaved }: Props = $props();

	let savingScope = $state<string | null>(null);
	let feedback = $state<{ type: 'ok' | 'err'; text: string } | null>(null);
	let globalInitialized = $state(false);

	let globalDraft = $state<Policy>({
		mode: 'normal',
		title: '',
		message: '',
		retryAfterSeconds: 300,
		estimatedEndAt: null,
		logoUrl: null,
		allowlistedCidrs: [],
		bypassAdmins: true,
	});
	let globalCidrsText = $state('');
	let globalEndLocal = $state('');

	let selectedSiteId = $state<string>('');
	let siteDraft = $state<Policy>({
		mode: 'normal',
		title: '',
		message: '',
		retryAfterSeconds: 300,
		estimatedEndAt: null,
		logoUrl: null,
		allowlistedCidrs: [],
		bypassAdmins: true,
	});
	let siteCidrsText = $state('');
	let siteEndLocal = $state('');

	function isoToLocalInput(iso: string | null): string {
		if (!iso) return '';
		const d = new Date(iso);
		if (Number.isNaN(d.getTime())) return '';
		const pad = (n: number) => String(n).padStart(2, '0');
		return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
	}

	function localInputToIso(localVal: string): string | null {
		if (!localVal.trim()) return null;
		const d = new Date(localVal);
		return Number.isNaN(d.getTime()) ? null : d.toISOString();
	}

	$effect(() => {
		if (globalPolicy && !globalInitialized) {
			applyGlobalPolicy(globalPolicy);
			globalInitialized = true;
		}
	});

	$effect(() => {
		if (sitePolicies.length > 0 && !selectedSiteId) {
			selectSite(String(sitePolicies[0].siteId));
		}
	});

	function applyGlobalPolicy(policy: Policy) {
		globalDraft = { ...policy, allowlistedCidrs: [...policy.allowlistedCidrs] };
		globalCidrsText = policy.allowlistedCidrs.join('\n');
		globalEndLocal = isoToLocalInput(policy.estimatedEndAt);
	}

	function selectSite(siteId: string) {
		selectedSiteId = siteId;
		const row = sitePolicies.find((s) => String(s.siteId) === siteId);
		if (row) {
			applySitePolicy(row.policy);
		}
	}

	function applySitePolicy(policy: Policy) {
		siteDraft = { ...policy, allowlistedCidrs: [...policy.allowlistedCidrs] };
		siteCidrsText = policy.allowlistedCidrs.join('\n');
		siteEndLocal = isoToLocalInput(policy.estimatedEndAt);
	}

	function parseCidrs(text: string): string[] {
		return text
			.split(/[\n,]+/)
			.map((s) => s.trim())
			.filter((s) => s.length > 0);
	}

	async function saveGlobal() {
		savingScope = 'global';
		feedback = null;
		try {
			const res = await api.put('/admin/ops/maintenance/global', {
				...globalDraft,
				estimatedEndAt: localInputToIso(globalEndLocal),
				allowlistedCidrs: parseCidrs(globalCidrsText),
			});
			if (res?.policy) {
				applyGlobalPolicy(res.policy);
			}
			feedback = { type: 'ok', text: 'Global maintenance policy saved.' };
			onSaved();
		} catch (e: any) {
			feedback = { type: 'err', text: e?.message ?? 'Failed to save global maintenance policy.' };
		} finally {
			savingScope = null;
		}
	}

	async function saveSite() {
		if (!selectedSiteId) return;
		savingScope = `site:${selectedSiteId}`;
		feedback = null;
		try {
			const res = await api.put(`/admin/ops/maintenance/sites/${selectedSiteId}`, {
				...siteDraft,
				estimatedEndAt: localInputToIso(siteEndLocal),
				allowlistedCidrs: parseCidrs(siteCidrsText),
			});
			if (res?.policy) {
				applySitePolicy(res.policy);
			}
			feedback = { type: 'ok', text: `Site #${selectedSiteId} maintenance policy saved.` };
			onSaved();
		} catch (e: any) {
			feedback = { type: 'err', text: e?.message ?? 'Failed to save site maintenance policy.' };
		} finally {
			savingScope = null;
		}
	}
</script>

<div class="space-y-6">
	{#if feedback}
		<div role={feedback.type === 'err' ? 'alert' : 'status'} class={`p-3 rounded-md text-sm ${feedback.type === 'ok' ? 'bg-emerald-50 text-emerald-800 border border-emerald-200 dark:bg-emerald-900/30 dark:text-emerald-200' : 'bg-red-50 text-red-800 border border-red-200 dark:bg-red-900/30 dark:text-red-200'}`}>
			{feedback.text}
		</div>
	{/if}

	{#if canManageGlobal && globalPolicy}
		<section class="p-5 rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 space-y-4">
			<div class="flex items-center justify-between">
				<div>
					<h2 class="text-base font-semibold">Global Application Maintenance / Read-Only Mode</h2>
					<p class="text-xs text-gray-500">Applies across all sites and pauses background queue ticks when active.</p>
				</div>
				<button
					type="button"
					class="px-3 py-1.5 text-sm font-medium rounded-md bg-blue-600 text-white hover:bg-blue-700 disabled:opacity-50"
					disabled={savingScope === 'global'}
					onclick={saveGlobal}
				>
					{savingScope === 'global' ? 'Saving…' : 'Save Global Policy'}
				</button>
			</div>

			<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
				<label class="block text-sm">
					<span class="font-medium">Mode</span>
					<select bind:value={globalDraft.mode} class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5">
						<option value="normal">Normal (Live)</option>
						<option value="read_only">Read-Only (Block Writes)</option>
						<option value="maintenance">Maintenance (HTTP 503)</option>
					</select>
				</label>
				<label class="block text-sm">
					<span class="font-medium">Retry-After (seconds)</span>
					<input type="number" min="0" max="604800" bind:value={globalDraft.retryAfterSeconds} class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5" />
				</label>
				<label class="block text-sm">
					<span class="font-medium">Estimated End (local time)</span>
					<div class="mt-1 flex gap-2">
						<input type="datetime-local" bind:value={globalEndLocal} class="w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5" />
						{#if globalEndLocal}
							<button type="button" class="px-2 py-1 text-xs rounded border border-gray-300 dark:border-gray-600" onclick={() => (globalEndLocal = '')}>Clear</button>
						{/if}
					</div>
				</label>
				<label class="block text-sm">
					<span class="font-medium">Logo URL (HTTPS or /path)</span>
					<input type="text" bind:value={globalDraft.logoUrl} placeholder="https://example.com/logo.png" class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5" />
				</label>
				<label class="block text-sm md:col-span-2">
					<span class="font-medium">503 Title</span>
					<input type="text" maxlength="160" bind:value={globalDraft.title} placeholder="Scheduled Maintenance" class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5" />
				</label>
			</div>

			<label class="block text-sm">
				<span class="font-medium">Message</span>
				<textarea rows="3" maxlength="2000" bind:value={globalDraft.message} placeholder="We are currently performing scheduled maintenance." class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5"></textarea>
			</label>

			<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
				<label class="block text-sm">
					<span class="font-medium">Allowlisted IPs / CIDRs (one per line)</span>
					<textarea rows="3" bind:value={globalCidrsText} placeholder="203.0.113.10/32&#10;198.51.100.0/24" class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5 font-mono text-xs"></textarea>
				</label>
				<div class="flex items-center pt-6">
					<label class="inline-flex items-center gap-2 text-sm">
						<input type="checkbox" bind:checked={globalDraft.bypassAdmins} />
						<span>Allow global administrators to bypass maintenance/read-only mode</span>
					</label>
				</div>
			</div>
		</section>
	{/if}

	<section class="p-5 rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 space-y-4">
		<div class="flex flex-wrap items-center justify-between gap-3">
			<div>
				<h2 class="text-base font-semibold">Per-Site Maintenance / Read-Only Mode</h2>
				<p class="text-xs text-gray-500">Configure maintenance or read-only mode for individual sites.</p>
			</div>
			{#if sitePolicies.length > 0}
				<div class="flex items-center gap-2">
					<select
						aria-label="Select site"
						value={selectedSiteId}
						onchange={(e) => selectSite((e.currentTarget as HTMLSelectElement).value)}
						class="rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5 text-sm"
					>
						{#each sitePolicies as row}
							<option value={String(row.siteId)}>{row.name || row.domain} ({row.policy.mode})</option>
						{/each}
					</select>
					<button
						type="button"
						class="px-3 py-1.5 text-sm font-medium rounded-md bg-blue-600 text-white hover:bg-blue-700 disabled:opacity-50"
						disabled={!selectedSiteId || savingScope === `site:${selectedSiteId}`}
						onclick={saveSite}
					>
						{savingScope === `site:${selectedSiteId}` ? 'Saving…' : 'Save Site Policy'}
					</button>
				</div>
			{/if}
		</div>

		{#if sitePolicies.length === 0}
			<p class="text-sm text-gray-500">No sites available for your account.</p>
		{:else if selectedSiteId}
			<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
				<label class="block text-sm">
					<span class="font-medium">Mode</span>
					<select bind:value={siteDraft.mode} class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5">
						<option value="normal">Normal (Live)</option>
						<option value="read_only">Read-Only (Block Writes)</option>
						<option value="maintenance">Maintenance (HTTP 503)</option>
					</select>
				</label>
				<label class="block text-sm">
					<span class="font-medium">Retry-After (seconds)</span>
					<input type="number" min="0" max="604800" bind:value={siteDraft.retryAfterSeconds} class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5" />
				</label>
				<label class="block text-sm">
					<span class="font-medium">Estimated End (local time)</span>
					<div class="mt-1 flex gap-2">
						<input type="datetime-local" bind:value={siteEndLocal} class="w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5" />
						{#if siteEndLocal}
							<button type="button" class="px-2 py-1 text-xs rounded border border-gray-300 dark:border-gray-600" onclick={() => (siteEndLocal = '')}>Clear</button>
						{/if}
					</div>
				</label>
				<label class="block text-sm">
					<span class="font-medium">Logo URL (HTTPS or /path)</span>
					<input type="text" bind:value={siteDraft.logoUrl} class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5" />
				</label>
				<label class="block text-sm md:col-span-2">
					<span class="font-medium">503 Title</span>
					<input type="text" maxlength="160" bind:value={siteDraft.title} class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5" />
				</label>
			</div>

			<label class="block text-sm">
				<span class="font-medium">Message</span>
				<textarea rows="3" maxlength="2000" bind:value={siteDraft.message} class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5"></textarea>
			</label>

			<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
				<label class="block text-sm">
					<span class="font-medium">Allowlisted IPs / CIDRs (one per line)</span>
					<textarea rows="3" bind:value={siteCidrsText} class="mt-1 w-full rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-3 py-1.5 font-mono text-xs"></textarea>
				</label>
				<div class="flex items-center pt-6">
					<label class="inline-flex items-center gap-2 text-sm">
						<input type="checkbox" bind:checked={siteDraft.bypassAdmins} />
						<span>Allow site managers &amp; global admins to bypass</span>
					</label>
				</div>
			</div>
		{/if}
	</section>
</div>
