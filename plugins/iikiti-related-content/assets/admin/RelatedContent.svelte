<script lang="ts">
	import { onMount } from 'svelte';
	import ObjectPicker from './ObjectPicker.svelte';

	type TabKey = 'links' | 'rules' | 'suggestions';
	type LinkKind = 'related' | 'goes_with' | 'exclude';

	interface ApiClientLike {
		request?: (path: string, options?: RequestInit) => Promise<any>;
	}

	interface TermRule {
		id: number;
		source_term_id: number;
		target_term_id: number;
		position: number;
		max_items: number;
		is_enabled: boolean;
	}

	interface Suggestion {
		id: number;
		source_object_id: number;
		target_object_id: number | null;
		relation_kind: string;
		origin: string;
		reason: string;
		state: string;
	}

	let { api = null }: { api?: ApiClientLike | null } = $props();

	let activeTab = $state<TabKey>('links');
	let sourceObjectId = $state(0);
	let loadedObjectId = $state(0);
	let links = $state<Record<LinkKind, number[]>>({ related: [], goes_with: [], exclude: [] });
	let etag = $state('');
	let previewItems = $state<Array<{ id: number; type: string; title: string }>>([]);
	let rules = $state<TermRule[]>([]);
	let suggestions = $state<Suggestion[]>([]);
	let newRuleSource = $state(0);
	let newRuleTarget = $state(0);
	let newRuleMax = $state(6);
	let statusMessage = $state('');
	let errorMessage = $state('');
	let busy = $state(false);
	let loadSeq = 0;

	onMount(() => {
		if (typeof window === 'undefined') return;
		const qs = new URLSearchParams(window.location.hash.split('?')[1] || window.location.search || '');
		const id = Number(qs.get('objectId') || 0);
		if (Number.isInteger(id) && id > 0) {
			sourceObjectId = id;
			void loadLinks(id);
		}
	});

	async function apiCall(path: string, options: RequestInit = {}): Promise<any> {
		if (api?.request) {
			return await api.request(path, options);
		}
		const res = await fetch(`/api${path}`, {
			credentials: 'same-origin',
			...options,
			headers: {
				Accept: 'application/json',
				...(options.headers ?? {}),
			},
		});
		if (!res.ok) {
			const text = await res.text();
			let msg = `HTTP ${res.status}`;
			try {
				const errJson = JSON.parse(text);
				msg = errJson.message || errJson.error || msg;
			} catch {
				// Non-JSON error response; keep HTTP status message.
			}
			throw new Error(msg);
		}
		return await res.json();
	}

	function setNotice(msg: string) {
		statusMessage = msg;
		errorMessage = '';
	}

	function setError(err: unknown) {
		errorMessage = err instanceof Error ? err.message : 'Request failed';
		statusMessage = '';
	}

	function handleSourceInput(event: Event) {
		const nextId = Number((event.currentTarget as HTMLInputElement).value || 0);
		sourceObjectId = nextId;
		if (nextId !== loadedObjectId) {
			++loadSeq;
			links = { related: [], goes_with: [], exclude: [] };
			etag = '';
			previewItems = [];
			loadedObjectId = 0;
			busy = false;
		}
	}

	async function loadLinks(objectId: number) {
		if (objectId <= 0) return;
		const seq = ++loadSeq;
		busy = true;
		try {
			const [data, prev] = await Promise.all([
				apiCall(`/admin/related-content/objects/${objectId}/links`, { method: 'GET' }),
				apiCall(`/admin/related-content/objects/${objectId}/preview?kind=related&limit=12`, { method: 'GET' }).catch(() => ({ items: [] })),
			]);
			if (seq !== loadSeq) return;
			links = {
				related: data.related ?? [],
				goes_with: data.goes_with ?? [],
				exclude: data.exclude ?? [],
			};
			etag = data.etag ?? '';
			previewItems = prev.items ?? [];
			loadedObjectId = objectId;
		} catch (e) {
			if (seq === loadSeq) {
				setError(e);
			}
		} finally {
			if (seq === loadSeq) {
				busy = false;
			}
		}
	}

	async function saveLinkKind(kind: LinkKind) {
		if (loadedObjectId <= 0 || sourceObjectId !== loadedObjectId) return;
		busy = true;
		try {
			const data = await apiCall(`/admin/related-content/objects/${loadedObjectId}/links`, {
				method: 'PUT',
				headers: {
					'Content-Type': 'application/json',
					...(etag ? { 'If-Match': `"${etag}"` } : {}),
				},
				body: JSON.stringify({ kind, targetIds: links[kind] }),
			});
			links = {
				related: data.related ?? [],
				goes_with: data.goes_with ?? [],
				exclude: data.exclude ?? [],
			};
			etag = data.etag ?? '';
			const prev = await apiCall(`/admin/related-content/objects/${loadedObjectId}/preview?kind=related&limit=12`, { method: 'GET' }).catch(() => null);
			if (prev?.items) {
				previewItems = prev.items;
			}
			setNotice(`Saved ${kind} links.`);
		} catch (e) {
			setError(e);
		} finally {
			busy = false;
		}
	}

	function addTarget(kind: LinkKind, id: number) {
		if (id <= 0 || id === loadedObjectId || links[kind].includes(id)) return;
		links[kind] = [...links[kind], id];
	}

	function removeTarget(kind: LinkKind, id: number) {
		links[kind] = links[kind].filter((x) => x !== id);
	}

	async function loadRules() {
		try {
			const data = await apiCall('/admin/related-content/term-rules', { method: 'GET' });
			rules = data.items ?? [];
		} catch (e) {
			setError(e);
		}
	}

	async function createRule() {
		busy = true;
		try {
			await apiCall('/admin/related-content/term-rules', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					sourceTermId: Number(newRuleSource),
					targetTermId: Number(newRuleTarget),
					maxItems: Number(newRuleMax),
					isEnabled: true,
				}),
			});
			setNotice('Saved category complement rule.');
			await loadRules();
		} catch (e) {
			setError(e);
		} finally {
			busy = false;
		}
	}

	async function deleteRule(ruleId: number) {
		busy = true;
		try {
			await apiCall(`/admin/related-content/term-rules/${ruleId}`, { method: 'DELETE' });
			setNotice('Deleted rule.');
			await loadRules();
		} catch (e) {
			setError(e);
		} finally {
			busy = false;
		}
	}

	async function loadSuggestions() {
		try {
			const data = await apiCall('/admin/related-content/suggestions?state=pending', { method: 'GET' });
			suggestions = data.items ?? [];
		} catch (e) {
			setError(e);
		}
	}

	async function decideSuggestion(id: number, decision: 'approve' | 'dismiss') {
		busy = true;
		try {
			await apiCall(`/admin/related-content/suggestions/${id}/${decision}`, { method: 'POST' });
			setNotice(`Suggestion #${id} ${decision}d.`);
			await loadSuggestions();
		} catch (e) {
			setError(e);
		} finally {
			busy = false;
		}
	}

	async function generateAiSuggestions() {
		if (sourceObjectId <= 0) return;
		busy = true;
		try {
			const data = await apiCall(`/admin/related-content/objects/${sourceObjectId}/suggestions/ai`, { method: 'POST' });
			setNotice(`Created ${data.created ?? 0} pending AI suggestions.`);
			await loadSuggestions();
		} catch (e) {
			setError(e);
		} finally {
			busy = false;
		}
	}

	function selectTab(tab: TabKey) {
		activeTab = tab;
		if (tab === 'rules') void loadRules();
		if (tab === 'suggestions') void loadSuggestions();
	}
</script>

<div class="iikiti-related-admin">
	<h1>Related Content &amp; Recommendations</h1>

	{#if statusMessage}
		<div class="iikiti-notice" role="status" aria-live="polite">{statusMessage}</div>
	{/if}
	{#if errorMessage}
		<div class="iikiti-error" role="alert">{errorMessage}</div>
	{/if}

	<div class="iikiti-tabs" role="tablist" aria-label="Related Content sections">
		<button type="button" role="tab" aria-selected={activeTab === 'links'} class:active={activeTab === 'links'} onclick={() => selectTab('links')}>
			Curated Links
		</button>
		<button type="button" role="tab" aria-selected={activeTab === 'rules'} class:active={activeTab === 'rules'} onclick={() => selectTab('rules')}>
			Category Complement Rules
		</button>
		<button type="button" role="tab" aria-selected={activeTab === 'suggestions'} class:active={activeTab === 'suggestions'} onclick={() => selectTab('suggestions')}>
			AI Suggestions
		</button>
	</div>

	{#if activeTab === 'links'}
		<section role="tabpanel" class="iikiti-panel">
			<div class="iikiti-source-bar">
				<ObjectPicker
					{api}
					placeholder="Select a source page, product, event, or doc…"
					onSelect={(item) => {
						sourceObjectId = item.id;
						void loadLinks(item.id);
					}}
				/>
				<input type="number" min="1" value={sourceObjectId || ''} oninput={handleSourceInput} placeholder="Object ID" aria-label="Source Object ID" />
				<button type="button" disabled={busy || sourceObjectId <= 0} onclick={() => loadLinks(sourceObjectId)}>Load</button>
			</div>

			{#if loadedObjectId > 0}
				<div class="iikiti-kind-grid">
					{#each (['related', 'goes_with', 'exclude'] as LinkKind[]) as kind}
						<div class="iikiti-card">
							<h3>{kind === 'related' ? 'Related (Two-Way)' : kind === 'goes_with' ? 'Goes With (One-Way)' : 'Excluded'}</h3>
							<ObjectPicker {api} placeholder={`Add ${kind} item…`} onSelect={(item) => addTarget(kind, item.id)} />
							<ul>
								{#each links[kind] as tid}
									<li>
										<span>#{tid}</span>
										<button type="button" onclick={() => removeTarget(kind, tid)}>Remove</button>
									</li>
								{/each}
							</ul>
							<button type="button" disabled={busy || sourceObjectId !== loadedObjectId} onclick={() => saveLinkKind(kind)}>Save {kind}</button>
						</div>
					{/each}
				</div>

				<div class="iikiti-card">
					<h3>Live Preview</h3>
					<ul>
						{#each previewItems as item (item.id)}
							<li>[{item.type}] {item.title} (#{item.id})</li>
						{/each}
					</ul>
				</div>
			{/if}
		</section>
	{:else if activeTab === 'rules'}
		<section role="tabpanel" class="iikiti-panel">
			<div class="iikiti-rule-form">
				<input type="number" min="1" bind:value={newRuleSource} placeholder="Source Term ID" aria-label="Source Term ID" />
				<input type="number" min="1" bind:value={newRuleTarget} placeholder="Target Term ID" aria-label="Target Term ID" />
				<input type="number" min="1" max="12" bind:value={newRuleMax} placeholder="Max Items" aria-label="Max Items" />
				<button type="button" disabled={busy} onclick={createRule}>Add Rule</button>
			</div>
			<ul>
				{#each rules as rule (rule.id)}
					<li>
						<span>Term #{rule.source_term_id} → Term #{rule.target_term_id} (max {rule.max_items})</span>
						<button type="button" disabled={busy} onclick={() => deleteRule(rule.id)}>Delete</button>
					</li>
				{/each}
			</ul>
		</section>
	{:else}
		<section role="tabpanel" class="iikiti-panel">
			<div class="iikiti-source-bar">
				<input type="number" min="1" bind:value={sourceObjectId} placeholder="Source Object ID" aria-label="Source Object ID" />
				<button type="button" disabled={busy || sourceObjectId <= 0} onclick={generateAiSuggestions}>Generate AI Suggestions</button>
				<button type="button" disabled={busy} onclick={loadSuggestions}>Refresh</button>
			</div>
			<ul>
				{#each suggestions as s (s.id)}
					<li>
						<span>#{s.source_object_id} → #{s.target_object_id ?? 'term'}: {s.reason}</span>
						<button type="button" disabled={busy} onclick={() => decideSuggestion(s.id, 'approve')}>Approve</button>
						<button type="button" disabled={busy} onclick={() => decideSuggestion(s.id, 'dismiss')}>Dismiss</button>
					</li>
				{/each}
			</ul>
		</section>
	{/if}
</div>

<style>
	.iikiti-related-admin { padding: 1.5rem; }
	.iikiti-tabs { display: flex; gap: 0.5rem; margin: 1rem 0; border-bottom: 1px solid var(--border-color, #d1d5db); }
	.iikiti-tabs button { padding: 0.5rem 1rem; border: 0; background: transparent; color: inherit; cursor: pointer; border-bottom: 2px solid transparent; }
	.iikiti-tabs button.active { border-bottom-color: var(--primary-color, #2563eb); font-weight: 600; }
	.iikiti-panel { display: flex; flex-direction: column; gap: 1rem; }
	.iikiti-source-bar, .iikiti-rule-form { display: flex; gap: 0.5rem; align-items: center; }
	.iikiti-kind-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem; }
	.iikiti-card { padding: 1rem; border: 1px solid var(--border-color, #d1d5db); border-radius: 8px; }
	.iikiti-notice { padding: 0.5rem 0.75rem; background: #ecfdf5; color: #065f46; border-radius: 6px; margin-bottom: 0.75rem; }
	.iikiti-error { padding: 0.5rem 0.75rem; background: #fef2f2; color: #991b1b; border-radius: 6px; margin-bottom: 0.75rem; }
</style>
