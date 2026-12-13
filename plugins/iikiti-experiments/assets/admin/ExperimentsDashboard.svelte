<script lang="ts">
	import { onMount } from 'svelte';

	interface ExperimentVariant {
		id?: number;
		variantKey: string;
		label: string;
		isControl: boolean;
		weightBps: number;
	}

	interface ExperimentItem {
		id: number;
		slug: string;
		name: string;
		kind: string;
		scope: string;
		status: string;
		exclusionGroup?: string | null;
		startAt?: string | null;
		endAt?: string | null;
		trafficAllocationBps: number;
		variants: ExperimentVariant[];
	}

	interface ReportData {
		experiment: ExperimentItem;
		selectedGoalKey?: string | null;
		srm: { detected: boolean; chiSquared: number; totalExposures: number };
		consentBreakdown: { cookieless: { exposures: number; conversions: number }; consented: { exposures: number; conversions: number } };
		variants: Array<{
			variantKey: string;
			label: string;
			isControl: boolean;
			exposures: number;
			conversions: number;
			stats: { variantRate: number; relativeLift: number | null; pValue: number | null; isSignificant: boolean; meetsMinSample: boolean; variantCi: { low: number; high: number } };
		}>;
	}

	let experiments = $state<ExperimentItem[]>([]);
	let loading = $state(true);
	let error = $state<string | null>(null);
	let activeReport = $state<ReportData | null>(null);

	let newName = $state('');
	let newSlug = $state('');
	let newScope = $state('block');
	let newKind = $state('ab_test');
	let newExclusionGroup = $state('');
	let newGoalKey = $state('primary_cta');
	let newGoalType = $state('cta_click');

	async function loadExperiments() {
		loading = true;
		error = null;
		try {
			const res = await fetch('/api/admin/experiments', { credentials: 'same-origin' });
			if (!res.ok) throw new Error('Failed to load experiments');
			const data = await res.json();
			experiments = Array.isArray(data.items) ? data.items : [];
		} catch (e) {
			error = e instanceof Error ? e.message : 'Unable to load experiments';
		} finally {
			loading = false;
		}
	}

	async function createExperiment() {
		if (!newName.trim() || !newSlug.trim()) return;
		error = null;
		const res = await fetch('/api/admin/experiments', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			credentials: 'same-origin',
			body: JSON.stringify({
				name: newName.trim(),
				slug: newSlug.trim().toLowerCase(),
				scope: newScope,
				kind: newKind,
				exclusionGroup: newExclusionGroup.trim() || null,
				variants: [
					{ variantKey: 'control', label: 'Control', isControl: true, weightBps: 5000 },
					{ variantKey: 'variant_a', label: 'Variant A', isControl: false, weightBps: 5000 },
				],
				goals: [
					{ goalKey: newGoalKey.trim() || 'primary_goal', label: 'Primary Goal', goalType: newGoalType, isPrimary: true, config: {} },
				],
			}),
		});
		if (!res.ok) {
			const data = await res.json().catch(() => ({}));
			error = data.error || 'Failed to create experiment';
			return;
		}
		newName = '';
		newSlug = '';
		newExclusionGroup = '';
		await loadExperiments();
	}

	async function transitionStatus(id: number, status: string) {
		const res = await fetch(`/api/admin/experiments/${id}/transition`, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			credentials: 'same-origin',
			body: JSON.stringify({ status }),
		});
		if (!res.ok) {
			const data = await res.json().catch(() => ({}));
			error = data.error || 'Transition failed';
			return;
		}
		await loadExperiments();
	}

	async function openReport(id: number) {
		error = null;
		const res = await fetch(`/api/admin/experiments/${id}/report`, { credentials: 'same-origin' });
		if (!res.ok) {
			error = 'Failed to load report';
			return;
		}
		activeReport = await res.json();
	}

	async function promoteWinner(id: number, variantKey: string) {
		const res = await fetch(`/api/admin/experiments/${id}/promote-winner`, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			credentials: 'same-origin',
			body: JSON.stringify({ variantKey }),
		});
		if (!res.ok) {
			const data = await res.json().catch(() => ({}));
			error = data.error || 'Failed to promote winner';
			return;
		}
		activeReport = null;
		await loadExperiments();
	}

	onMount(loadExperiments);
</script>

<div class="iikiti-experiments-admin">
	<h2>Experiments &amp; Personalization</h2>
	<p>Manage privacy-safe A/B tests and edge-compatible personalization rules.</p>

	{#if error}
		<div class="alert alert-danger" role="alert">{error}</div>
	{/if}

	<form onsubmit={(e) => { e.preventDefault(); void createExperiment(); }} class="create-form">
		<input type="text" placeholder="Experiment name" bind:value={newName} required />
		<input type="text" placeholder="slug (e.g. hero-cta-test)" bind:value={newSlug} required />
		<select bind:value={newScope}>
			<option value="block">Block</option>
			<option value="page">Page</option>
		</select>
		<select bind:value={newKind}>
			<option value="ab_test">A/B Test</option>
			<option value="personalization">Personalization</option>
		</select>
		<input type="text" placeholder="Exclusion group (optional)" bind:value={newExclusionGroup} />
		<input type="text" placeholder="Primary goal key" bind:value={newGoalKey} />
		<select bind:value={newGoalType}>
			<option value="cta_click">CTA Click</option>
			<option value="form_submit">Form Submit</option>
			<option value="checkout_order">Checkout Order</option>
			<option value="page_view">Page View</option>
		</select>
		<button type="submit">Create Experiment</button>
	</form>

	{#if loading}
		<p>Loading experiments…</p>
	{:else if experiments.length === 0}
		<p>No experiments configured yet.</p>
	{:else}
		<table>
			<thead>
				<tr>
					<th>Name</th>
					<th>Slug</th>
					<th>Kind</th>
					<th>Scope</th>
					<th>Status</th>
					<th>Actions</th>
				</tr>
			</thead>
			<tbody>
				{#each experiments as exp}
					<tr>
						<td>{exp.name}</td>
						<td><code>{exp.slug}</code></td>
						<td>{exp.kind}</td>
						<td>{exp.scope}</td>
						<td>{exp.status}</td>
						<td>
							<button type="button" onclick={() => void openReport(exp.id)}>Report</button>
							{#if exp.status === 'draft' || exp.status === 'paused'}
								<button type="button" onclick={() => void transitionStatus(exp.id, 'running')}>Start</button>
							{/if}
							{#if exp.status === 'running'}
								<button type="button" onclick={() => void transitionStatus(exp.id, 'paused')}>Pause</button>
								<button type="button" onclick={() => void transitionStatus(exp.id, 'completed')}>Complete</button>
							{/if}
						</td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}

	{#if activeReport}
		<section class="report-panel">
			<h3>Results: {activeReport.experiment.name} ({activeReport.selectedGoalKey || 'no goal'})</h3>
			{#if activeReport.srm.detected}
				<div class="alert alert-warning" role="alert">Sample Ratio Mismatch detected (χ² = {activeReport.srm.chiSquared}).</div>
			{/if}
			<p>
				Consented: {activeReport.consentBreakdown.consented.exposures} exp / {activeReport.consentBreakdown.consented.conversions} conv
				&nbsp;|&nbsp;
				Cookieless: {activeReport.consentBreakdown.cookieless.exposures} exp / {activeReport.consentBreakdown.cookieless.conversions} conv
			</p>
			<table>
				<thead>
					<tr>
						<th>Variant</th>
						<th>Exposures</th>
						<th>Conversions</th>
						<th>Rate</th>
						<th>Lift</th>
						<th>p-value</th>
						<th>Action</th>
					</tr>
				</thead>
				<tbody>
					{#each activeReport.variants as v}
						<tr>
							<td>{v.label} {v.isControl ? '(Control)' : ''}</td>
							<td>{v.exposures}</td>
							<td>{v.conversions}</td>
							<td>{(v.stats.variantRate * 100).toFixed(2)}%</td>
							<td>{v.stats.relativeLift !== null ? `${(v.stats.relativeLift * 100).toFixed(1)}%` : '—'}</td>
							<td>{v.stats.pValue !== null ? v.stats.pValue.toFixed(4) : '—'} {v.stats.isSignificant ? '✓' : ''}</td>
							<td>
								<button type="button" onclick={() => void promoteWinner(activeReport!.experiment.id, v.variantKey)}>Promote Winner</button>
							</td>
						</tr>
					{/each}
				</tbody>
			</table>
			<button type="button" onclick={() => { activeReport = null; }}>Close Report</button>
		</section>
	{/if}
</div>
