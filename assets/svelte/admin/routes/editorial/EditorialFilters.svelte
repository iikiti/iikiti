<script lang="ts">
	interface ContentTypeOption {
		slug: string;
		label: string;
	}

	interface ReleaseOption {
		id: number;
		name: string;
		status: string;
	}

	interface Props {
		filterObjectType: string;
		filterContentType: string;
		filterLocale: string;
		filterReleaseId: string;
		filterStatus: string;
		filterHalted: boolean;
		filterSearch: string;
		showStatusFilter?: boolean;
		contentTypes: ContentTypeOption[];
		releases: ReleaseOption[];
		onChange: () => void;
	}

	let {
		filterObjectType = $bindable(''),
		filterContentType = $bindable(''),
		filterLocale = $bindable(''),
		filterReleaseId = $bindable(''),
		filterStatus = $bindable(''),
		filterHalted = $bindable(false),
		filterSearch = $bindable(''),
		showStatusFilter = true,
		contentTypes = [],
		releases = [],
		onChange,
	}: Props = $props();
</script>

<div class="editorial-filters">
	<select bind:value={filterObjectType} onchange={onChange} aria-label="Filter by object type">
		<option value="">All types</option>
		<option value="page">Page</option>
		<option value="customcontententry">Custom Content Entry</option>
		<option value="digital_asset">Digital Asset</option>
		<option value="template">Template</option>
		<option value="shell">Shell</option>
		<option value="lexeme">Lexeme</option>
		<option value="site_home">Site Home</option>
	</select>

	{#if contentTypes.length > 0}
		<select bind:value={filterContentType} onchange={onChange} aria-label="Filter by content type">
			<option value="">All content types</option>
			{#each contentTypes as ct}
				<option value={ct.slug}>{ct.label}</option>
			{/each}
		</select>
	{/if}

	<input
		type="text"
		bind:value={filterLocale}
		placeholder="Locale (e.g. en-US)"
		aria-label="Filter by locale"
		class="locale-input"
		onchange={onChange}
	/>

	{#if releases.length > 0}
		<select bind:value={filterReleaseId} onchange={onChange} aria-label="Filter by release bundle">
			<option value="">All release bundles</option>
			{#each releases as rel}
				<option value={String(rel.id)}>{rel.name} ({rel.status})</option>
			{/each}
		</select>
	{/if}

	{#if showStatusFilter}
		<select bind:value={filterStatus} onchange={onChange} aria-label="Filter by status">
			<option value="">Active queue</option>
			<option value="scheduled">Scheduled</option>
			<option value="pending_unpublish">Pending unpublish</option>
			<option value="in_review">In review</option>
			<option value="approved">Approved</option>
		</select>
	{/if}

	<label class="halted-toggle">
		<input type="checkbox" bind:checked={filterHalted} onchange={onChange} />
		Halted only
	</label>

	<input
		type="search"
		bind:value={filterSearch}
		placeholder="Search title or ID…"
		aria-label="Search scheduled items"
		onchange={onChange}
	/>
</div>

<style>
	.editorial-filters {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: center;
		margin-bottom: 1rem;
	}
	.editorial-filters select,
	.editorial-filters input[type='text'],
	.editorial-filters input[type='search'] {
		padding: 0.375rem 0.625rem;
		border: 1px solid #cbd5e1;
		border-radius: 0.375rem;
		font-size: 0.875rem;
		background: #fff;
	}
	.locale-input {
		width: 9.5rem;
	}
	.halted-toggle {
		display: inline-flex;
		align-items: center;
		gap: 0.35rem;
		font-size: 0.875rem;
		color: #334155;
		cursor: pointer;
	}
</style>
