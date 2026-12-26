<script lang="ts">
	import { onDestroy } from 'svelte';

	interface Candidate {
		id: number;
		type: string;
		title: string;
	}

	interface ApiClientLike {
		request?: (path: string, options?: RequestInit) => Promise<any>;
	}

	let {
		api = null,
		types = [],
		placeholder = 'Search pages, products, events, docs…',
		onSelect,
	}: {
		api?: ApiClientLike | null;
		types?: string[];
		placeholder?: string;
		onSelect: (item: Candidate) => void;
	} = $props();

	let query = $state('');
	let results = $state<Candidate[]>([]);
	let loading = $state(false);
	let error = $state('');
	let loadSeq = 0;
	let debounceTimer: ReturnType<typeof setTimeout> | null = null;

	onDestroy(() => {
		if (debounceTimer) {
			clearTimeout(debounceTimer);
			debounceTimer = null;
		}
		++loadSeq;
	});

	function handleInput(event: Event) {
		const target = event.currentTarget as HTMLInputElement;
		query = target.value;
		if (debounceTimer) {
			clearTimeout(debounceTimer);
			debounceTimer = null;
		}
		if (query.trim().length < 2) {
			++loadSeq;
			loading = false;
			results = [];
			error = '';
			return;
		}
		debounceTimer = setTimeout(() => {
			void searchCandidates(query.trim());
		}, 250);
	}

	async function searchCandidates(q: string) {
		const seq = ++loadSeq;
		loading = true;
		error = '';
		try {
			const params = new URLSearchParams({ q });
			for (const type of types) {
				params.append('types[]', type);
			}
			const apiPath = `/admin/related-content/candidates?${params.toString()}`;
			let data: any;
			if (api?.request) {
				data = await api.request(apiPath, { method: 'GET' });
			} else {
				const response = await fetch(`/api${apiPath}`, {
					credentials: 'same-origin',
					headers: { Accept: 'application/json' },
				});
				if (!response.ok) {
					throw new Error(`HTTP ${response.status}`);
				}
				data = await response.json();
			}
			if (seq !== loadSeq) {
				return;
			}
			results = Array.isArray(data?.items) ? data.items : [];
		} catch (e) {
			if (seq === loadSeq) {
				error = e instanceof Error ? e.message : 'Search failed';
				results = [];
			}
		} finally {
			if (seq === loadSeq) {
				loading = false;
			}
		}
	}

	function selectItem(item: Candidate) {
		++loadSeq;
		if (debounceTimer) {
			clearTimeout(debounceTimer);
			debounceTimer = null;
		}
		loading = false;
		onSelect(item);
		query = '';
		results = [];
	}
</script>

<div class="iikiti-object-picker">
	<input
		type="search"
		class="iikiti-input"
		{placeholder}
		value={query}
		oninput={handleInput}
		aria-label={placeholder}
		aria-autocomplete="list"
		aria-expanded={results.length > 0}
	/>
	{#if loading}
		<div class="iikiti-picker-status" aria-live="polite">Searching…</div>
	{:else if error}
		<div class="iikiti-picker-error" role="alert">{error}</div>
	{:else if results.length > 0}
		<ul class="iikiti-picker-results" role="listbox">
			{#each results as item (item.id)}
				<li role="option" aria-selected="false">
					<button type="button" class="iikiti-picker-option" onclick={() => selectItem(item)}>
						<span class="iikiti-picker-badge">{item.type}</span>
						<span class="iikiti-picker-title">{item.title}</span>
						<span class="iikiti-picker-id">#{item.id}</span>
					</button>
				</li>
			{/each}
		</ul>
	{/if}
</div>

<style>
	.iikiti-object-picker { position: relative; }
	.iikiti-input { width: 100%; padding: 0.45rem 0.65rem; border: 1px solid var(--border-color, #d1d5db); border-radius: 6px; background: var(--surface-bg, #fff); color: inherit; }
	.iikiti-picker-status { font-size: 0.8rem; color: var(--text-muted, #6b7280); margin-top: 0.25rem; }
	.iikiti-picker-error { font-size: 0.8rem; color: #b91c1c; margin-top: 0.25rem; }
	.iikiti-picker-results { list-style: none; margin: 0.25rem 0 0; padding: 0.25rem; border: 1px solid var(--border-color, #d1d5db); border-radius: 6px; background: var(--surface-bg, #fff); max-height: 220px; overflow-y: auto; }
	.iikiti-picker-option { width: 100%; display: flex; align-items: center; gap: 0.5rem; padding: 0.35rem 0.5rem; border: 0; background: transparent; color: inherit; text-align: left; cursor: pointer; border-radius: 4px; }
	.iikiti-picker-option:hover { background: var(--hover-bg, rgba(0, 0, 0, 0.05)); }
	.iikiti-picker-badge { font-size: 0.7rem; text-transform: uppercase; opacity: 0.7; }
	.iikiti-picker-title { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
	.iikiti-picker-id { font-size: 0.75rem; opacity: 0.6; }
</style>
