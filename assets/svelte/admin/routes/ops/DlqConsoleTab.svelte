<script lang="ts">
	import { onMount } from 'svelte';
	import type { ApiClient } from '$lib/api';

	interface DlqItem {
		id: number | string;
		messageClass: string;
		originalTransport: string;
		failedAt: string | null;
		retryCount: number;
		errorClass: string;
		errorMessage: string;
		decodeFailed: boolean;
	}

	interface Props {
		api: ApiClient;
		onChanged?: () => void;
	}

	let { api, onChanged }: Props = $props();

	let items = $state<DlqItem[]>([]);
	let total = $state(0);
	let filteredCount = $state(0);
	let loading = $state(false);
	let busy = $state(false);
	let transportFilter = $state('');
	let classFilter = $state('');
	let selectedIds = $state<Record<string, boolean>>({});
	let inspected = $state<any>(null);
	let feedback = $state<{ type: 'ok' | 'err'; text: string } | null>(null);
	let requestSeq = 0;

	onMount(() => {
		void loadDlq();
	});

	async function loadDlq() {
		const seq = ++requestSeq;
		loading = true;
		try {
			const params = new URLSearchParams({ limit: '50' });
			if (transportFilter.trim()) params.set('transport', transportFilter.trim());
			if (classFilter.trim()) params.set('class', classFilter.trim());
			const res = await api.get(`/admin/ops/dlq?${params.toString()}`);
			if (seq !== requestSeq) return;
			items = res.items ?? [];
			total = res.total ?? items.length;
			filteredCount = res.filteredCount ?? items.length;
			selectedIds = {};
		} catch (e: any) {
			if (seq !== requestSeq) return;
			feedback = { type: 'err', text: e?.message ?? 'Failed to load DLQ messages.' };
		} finally {
			if (seq === requestSeq) {
				loading = false;
			}
		}
	}

	async function inspectItem(id: number | string) {
		try {
			inspected = await api.get(`/admin/ops/dlq/${encodeURIComponent(String(id))}`);
		} catch (e: any) {
			feedback = { type: 'err', text: e?.message ?? 'Failed to inspect message.' };
		}
	}

	async function retryItem(id: number | string) {
		if (busy) return;
		busy = true;
		feedback = null;
		try {
			await api.post(`/admin/ops/dlq/${encodeURIComponent(String(id))}/retry`, {});
			feedback = { type: 'ok', text: `Message #${id} re-dispatched.` };
			inspected = null;
			await loadDlq();
			onChanged?.();
		} catch (e: any) {
			feedback = { type: 'err', text: e?.message ?? 'Retry failed.' };
		} finally {
			busy = false;
		}
	}

	async function discardItem(id: number | string) {
		if (busy || !confirm(`Permanently discard failed message #${id}?`)) return;
		busy = true;
		feedback = null;
		try {
			await api.delete(`/admin/ops/dlq/${encodeURIComponent(String(id))}`);
			feedback = { type: 'ok', text: `Message #${id} discarded.` };
			inspected = null;
			await loadDlq();
			onChanged?.();
		} catch (e: any) {
			feedback = { type: 'err', text: e?.message ?? 'Discard failed.' };
		} finally {
			busy = false;
		}
	}

	function activeSelection(): string[] {
		return Object.entries(selectedIds)
			.filter(([, checked]) => checked)
			.map(([id]) => id);
	}

	function toggleSelectAll(checked: boolean) {
		const next: Record<string, boolean> = {};
		for (const item of items) {
			next[String(item.id)] = checked;
		}
		selectedIds = next;
	}

	async function bulkAction(action: 'retry' | 'discard') {
		const ids = activeSelection();
		if (busy || ids.length === 0) return;
		if (action === 'discard' && !confirm(`Permanently discard ${ids.length} failed message(s)?`)) return;
		busy = true;
		feedback = null;
		try {
			const res = await api.post(`/admin/ops/dlq/bulk-${action}`, { ids });
			const okCount = (res.results ?? []).filter((r: any) => r.ok).length;
			feedback = { type: 'ok', text: `Bulk ${action}: ${okCount}/${ids.length} succeeded.` };
			await loadDlq();
			onChanged?.();
		} catch (e: any) {
			feedback = { type: 'err', text: e?.message ?? `Bulk ${action} failed.` };
		} finally {
			busy = false;
		}
	}
</script>

<div class="space-y-4">
	<div class="flex flex-wrap items-center justify-between gap-3">
		<div>
			<h2 class="text-lg font-semibold">Messenger Failed Transport (DLQ)</h2>
			<p class="text-xs text-gray-500">
				Showing {filteredCount} of {total} message(s) in failed transport.
			</p>
		</div>
		<form class="flex flex-wrap items-center gap-2" onsubmit={(e) => { e.preventDefault(); void loadDlq(); }}>
			<input type="text" aria-label="Filter by transport" placeholder="Filter transport…" bind:value={transportFilter} class="rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-2.5 py-1 text-sm" />
			<input type="text" aria-label="Filter by message class" placeholder="Filter class…" bind:value={classFilter} class="rounded-md border border-gray-300 dark:border-gray-600 bg-transparent px-2.5 py-1 text-sm" />
			<button type="submit" class="px-3 py-1.5 text-sm rounded-md border border-gray-300 dark:border-gray-600" disabled={loading}>
				{loading ? 'Loading…' : 'Apply'}
			</button>
			{#if activeSelection().length > 0}
				<button type="button" class="px-3 py-1.5 text-sm rounded-md bg-blue-600 text-white disabled:opacity-50" disabled={busy} onclick={() => bulkAction('retry')}>
					Retry ({activeSelection().length})
				</button>
				<button type="button" class="px-3 py-1.5 text-sm rounded-md bg-red-600 text-white disabled:opacity-50" disabled={busy} onclick={() => bulkAction('discard')}>
					Discard ({activeSelection().length})
				</button>
			{/if}
		</form>
	</div>

	{#if feedback}
		<div role={feedback.type === 'err' ? 'alert' : 'status'} class={`p-3 rounded-md text-sm ${feedback.type === 'ok' ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-red-50 text-red-800 border border-red-200'}`}>
			{feedback.text}
		</div>
	{/if}

	<div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 overflow-x-auto">
		<table class="w-full text-sm">
			<thead class="bg-gray-50 dark:bg-gray-800 text-left text-xs uppercase text-gray-500">
				<tr>
					<th class="px-3 py-2 w-8">
						<input
							type="checkbox"
							aria-label="Select all failed messages"
							checked={items.length > 0 && activeSelection().length === items.length}
							onchange={(e) => toggleSelectAll((e.currentTarget as HTMLInputElement).checked)}
						/>
					</th>
					<th class="px-3 py-2">ID</th>
					<th class="px-3 py-2">Message</th>
					<th class="px-3 py-2">Transport</th>
					<th class="px-3 py-2">Error</th>
					<th class="px-3 py-2">Retries</th>
					<th class="px-3 py-2 text-right">Actions</th>
				</tr>
			</thead>
			<tbody class="divide-y divide-gray-200 dark:divide-gray-700">
				{#each items as item}
					<tr>
						<td class="px-3 py-2">
							<input type="checkbox" aria-label={`Select message ${item.id}`} bind:checked={selectedIds[String(item.id)]} />
						</td>
						<td class="px-3 py-2 font-mono text-xs">{item.id}</td>
						<td class="px-3 py-2 font-mono text-xs">{item.messageClass}</td>
						<td class="px-3 py-2">{item.originalTransport}</td>
						<td class="px-3 py-2 max-w-md truncate text-red-700 dark:text-red-300" title={item.errorMessage}>{item.errorMessage || item.errorClass}</td>
						<td class="px-3 py-2">{item.retryCount}</td>
						<td class="px-3 py-2 text-right space-x-2 whitespace-nowrap">
							<button type="button" class="text-xs underline" onclick={() => inspectItem(item.id)}>Inspect</button>
							{#if !item.decodeFailed}
								<button type="button" class="text-xs text-blue-600 underline disabled:opacity-50" disabled={busy} onclick={() => retryItem(item.id)}>Retry</button>
							{/if}
							<button type="button" class="text-xs text-red-600 underline disabled:opacity-50" disabled={busy} onclick={() => discardItem(item.id)}>Discard</button>
						</td>
					</tr>
				{:else}
					<tr>
						<td colspan="7" class="px-4 py-6 text-center text-gray-500">No failed messages in DLQ.</td>
					</tr>
				{/each}
			</tbody>
		</table>
	</div>

	{#if inspected}
		<div class="p-4 rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-900 space-y-3">
			<div class="flex items-center justify-between">
				<h3 class="font-semibold text-sm">Inspect Failed Message #{inspected.id}</h3>
				<button type="button" class="text-xs underline" onclick={() => (inspected = null)}>Close</button>
			</div>
			<div class="text-xs space-y-1">
				<div><strong>Class:</strong> <code>{inspected.messageClass}</code></div>
				<div><strong>Transport:</strong> {inspected.originalTransport}</div>
				<div><strong>Error:</strong> <span class="text-red-700 dark:text-red-300">{inspected.errorClass}: {inspected.errorMessage}</span></div>
			</div>
			<div>
				<div class="text-xs font-semibold mb-1">
					Redacted Payload
					{#if inspected.payloadTruncated}
						<span class="ml-2 text-amber-600 font-normal">(truncated at 16 KB)</span>
					{/if}
				</div>
				<pre class="p-3 rounded bg-white dark:bg-gray-950 border border-gray-200 dark:border-gray-800 text-xs overflow-x-auto max-h-64">{JSON.stringify(inspected.payload, null, 2)}</pre>
			</div>
			{#if Array.isArray(inspected.redeliveries) && inspected.redeliveries.length > 0}
				<details class="text-xs">
					<summary class="cursor-pointer font-semibold">Redelivery History ({inspected.redeliveries.length})</summary>
					<ul class="mt-1 list-disc list-inside space-y-0.5 text-gray-600 dark:text-gray-400">
						{#each inspected.redeliveries as r}
							<li>Attempt #{r.retryCount} at {r.redeliveredAt}</li>
						{/each}
					</ul>
				</details>
			{/if}
			{#if Array.isArray(inspected.trace) && inspected.trace.length > 0}
				<details class="text-xs">
					<summary class="cursor-pointer font-semibold">Stack Trace ({inspected.trace.length} frames)</summary>
					<pre class="mt-1 p-2 rounded bg-white dark:bg-gray-950 border border-gray-200 dark:border-gray-800 overflow-x-auto max-h-48">{inspected.trace.map((f: any) => `${f.class}${f.class ? '::' : ''}${f.function} (${f.file}:${f.line})`).join('\n')}</pre>
				</details>
			{/if}
		</div>
	{/if}
</div>
