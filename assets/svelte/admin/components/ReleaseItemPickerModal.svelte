<script lang="ts">
	interface Props {
		releaseId: number;
		onClose: () => void;
		onAdded: () => void;
	}

	let { releaseId, onClose, onAdded }: Props = $props();

	const TABS = [
		{ key: 'page', adapter: 'publishable_object', label: 'Pages', ops: ['publish', 'unpublish'], needsPayload: false },
		{ key: 'template', adapter: 'publishable_object', label: 'Templates', ops: ['publish'], needsPayload: false },
		{ key: 'reusable_block', adapter: 'publishable_object', label: 'Reusable Blocks', ops: ['publish', 'unpublish'], needsPayload: false },
		{ key: 'digital_asset', adapter: 'publishable_object', label: 'Digital Assets', ops: ['publish', 'unpublish'], needsPayload: false },
		{ key: 'navigation_menu', adapter: 'navigation_menu', label: 'Menus', ops: ['create', 'update', 'delete'], needsPayload: true },
		{ key: 'redirect_rule', adapter: 'redirect_rule', label: 'Redirects', ops: ['create', 'update', 'enable', 'disable', 'delete'], needsPayload: true },
		{ key: 'ecommerce_promotion', adapter: 'ecommerce_promotion', label: 'Promotions', ops: ['create', 'update', 'enable', 'disable', 'delete'], needsPayload: true },
	];

	let activeTabKey = $state('page');
	let targetId = $state('');
	let operation = $state('publish');
	let sortOrder = $state(100);
	let payloadJson = $state('{}');
	let submitting = $state(false);
	let error = $state('');

	const activeTab = $derived(TABS.find((t) => t.key === activeTabKey) ?? TABS[0]);

	function selectTab(key: string) {
		activeTabKey = key;
		const tab = TABS.find((t) => t.key === key) ?? TABS[0];
		operation = tab.ops[0];
		error = '';
	}

	async function handleSubmit(event: Event) {
		event.preventDefault();
		if (submitting) return;
		submitting = true;
		error = '';

		try {
			let stagedPayload: Record<string, unknown> | null = null;
			if (activeTab.needsPayload && (operation === 'create' || operation === 'update')) {
				stagedPayload = JSON.parse(payloadJson);
			}

			const res = await fetch(`/api/content/releases/${releaseId}/items`, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
				body: JSON.stringify({
					adapterKey: activeTab.adapter,
					targetType: activeTab.key,
					targetId: operation === 'create' ? null : Number(targetId),
					operation,
					sortOrder: Number(sortOrder) || 100,
					stagedPayload,
				}),
			});

			if (!res.ok) {
				const err = await res.json().catch(() => ({}));
				throw new Error(err.detail || err.message || `Failed to stage item (${res.status})`);
			}

			onAdded();
			onClose();
		} catch (e) {
			error = e instanceof Error ? e.message : 'Failed to stage item.';
		} finally {
			submitting = false;
		}
	}
</script>

<div class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
	<div class="bg-white dark:bg-gray-900 rounded-lg shadow-xl max-w-2xl w-full p-6 space-y-4">
		<div class="flex items-center justify-between">
			<h2 class="text-lg font-semibold">Add Item to Release</h2>
			<button type="button" class="text-sm opacity-70 hover:opacity-100" onclick={onClose}>✕</button>
		</div>

		<div class="flex flex-wrap gap-1.5 border-b pb-2">
			{#each TABS as tab}
				<button
					type="button"
					class="px-2.5 py-1 rounded text-xs font-medium {activeTabKey === tab.key
						? 'bg-blue-600 text-white'
						: 'bg-gray-100 dark:bg-gray-800'}"
					onclick={() => selectTab(tab.key)}
				>
					{tab.label}
				</button>
			{/each}
		</div>

		{#if error}
			<div class="p-2.5 rounded bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-300 text-xs">
				{error}
			</div>
		{/if}

		<form class="space-y-3" onsubmit={handleSubmit}>
			<div class="grid grid-cols-2 gap-3">
				<div>
					<label class="block text-xs font-medium mb-1" for="picker-op">Operation</label>
					<select id="picker-op" bind:value={operation} class="w-full px-3 py-2 border rounded text-sm bg-transparent">
						{#each activeTab.ops as op}
							<option value={op}>{op}</option>
						{/each}
					</select>
				</div>
				<div>
					<label class="block text-xs font-medium mb-1" for="picker-order">Sort Order</label>
					<input
						id="picker-order"
						type="number"
						bind:value={sortOrder}
						class="w-full px-3 py-2 border rounded text-sm bg-transparent"
					/>
				</div>
			</div>

			{#if operation !== 'create'}
				<div>
					<label class="block text-xs font-medium mb-1" for="picker-target-id">Target ID ({activeTab.label})</label>
					<input
						id="picker-target-id"
						type="number"
						min="1"
						required
						bind:value={targetId}
						placeholder="Enter target ID"
						class="w-full px-3 py-2 border rounded text-sm bg-transparent"
					/>
				</div>
			{/if}

			{#if activeTab.needsPayload && (operation === 'create' || operation === 'update')}
				<div>
					<label class="block text-xs font-medium mb-1" for="picker-payload">Staged Payload (JSON)</label>
					<textarea
						id="picker-payload"
						rows="6"
						bind:value={payloadJson}
						class="w-full px-3 py-2 border rounded text-xs font-mono bg-transparent"
					></textarea>
				</div>
			{/if}

			<div class="flex justify-end gap-2 pt-2">
				<button type="button" class="px-3 py-1.5 rounded border text-sm" onclick={onClose}>Cancel</button>
				<button
					type="submit"
					disabled={submitting}
					class="px-4 py-1.5 rounded bg-blue-600 text-white text-sm font-medium disabled:opacity-50"
				>
					{submitting ? 'Staging…' : 'Stage Item'}
				</button>
			</div>
		</form>
	</div>
</div>
