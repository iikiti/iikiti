<script lang="ts">
	import {
		filterSearchableOptions,
		groupSearchableOptions,
		type SearchableSelectOption,
	} from '../lib/searchableSelect.ts';

	interface Props {
		id?: string;
		name?: string;
		value?: string | null;
		options: SearchableSelectOption[];
		placeholder?: string;
		searchPlaceholder?: string;
		emptyMessage?: string;
		disabled?: boolean;
		required?: boolean;
		clearable?: boolean;
		onchange?: (value: string) => void;
		onsearch?: (query: string) => void;
	}

	let {
		id,
		name,
		value = null,
		options = [],
		placeholder = 'Select an option...',
		searchPlaceholder = 'Search...',
		emptyMessage = 'No matching options.',
		disabled = false,
		required = false,
		clearable = true,
		onchange,
		onsearch,
	}: Props = $props();

	const instanceId = `searchable-select-${Math.random().toString(36).slice(2, 10)}`;
	const listboxId = $derived(`${id || instanceId}-listbox`);

	let open = $state(false);
	let query = $state('');
	let activeIndex = $state(-1);
	let rootEl: HTMLDivElement | undefined = $state();
	let inputEl: HTMLInputElement | undefined = $state();

	const selectedOption = $derived(
		options.find((o) => o.value === (value ?? '')) ?? null,
	);
	const filteredOptions = $derived(filterSearchableOptions(options, query));
	const groupedOptions = $derived(groupSearchableOptions(filteredOptions));

	const flatSelectable = $derived(
		groupedOptions.flatMap((bucket) => bucket.items).filter((o) => !o.disabled),
	);

	$effect(() => {
		if (activeIndex >= flatSelectable.length) {
			activeIndex = flatSelectable.length > 0 ? flatSelectable.length - 1 : -1;
		}
	});

	$effect(() => {
		if (!open || activeIndex < 0 || !activeOptionId) return;
		const el = document.getElementById(activeOptionId);
		el?.scrollIntoView({ block: 'nearest' });
	});

	const activeOptionId = $derived(
		activeIndex >= 0 && activeIndex < flatSelectable.length
			? `${listboxId}-opt-${activeIndex}`
			: undefined,
	);

	function openDropdown() {
		if (disabled) return;
		open = true;
		activeIndex = flatSelectable.length > 0 ? 0 : -1;
	}

	function closeDropdown() {
		open = false;
		query = '';
		activeIndex = -1;
	}

	function selectOption(opt: SearchableSelectOption) {
		if (opt.disabled) return;
		onchange?.(opt.value);
		closeDropdown();
	}

	function clearSelection(event: MouseEvent) {
		event.stopPropagation();
		if (disabled) return;
		onchange?.('');
		query = '';
		activeIndex = -1;
	}

	function handleInput(event: Event) {
		const target = event.target as HTMLInputElement;
		query = target.value;
		if (!open) {
			open = true;
		}
		activeIndex = flatSelectable.length > 0 ? 0 : -1;
		onsearch?.(query);
	}

	function handleKeydown(event: KeyboardEvent) {
		if (disabled) return;
		if (!open && (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Enter')) {
			event.preventDefault();
			openDropdown();
			return;
		}
		if (!open) return;

		if (event.key === 'Tab') {
			closeDropdown();
		} else if (event.key === 'Escape') {
			event.preventDefault();
			closeDropdown();
		} else if (event.key === 'ArrowDown') {
			event.preventDefault();
			if (flatSelectable.length > 0) {
				activeIndex = (activeIndex + 1) % flatSelectable.length;
			}
		} else if (event.key === 'ArrowUp') {
			event.preventDefault();
			if (flatSelectable.length > 0) {
				activeIndex = activeIndex <= 0 ? flatSelectable.length - 1 : activeIndex - 1;
			}
		} else if (event.key === 'Home') {
			event.preventDefault();
			if (flatSelectable.length > 0) activeIndex = 0;
		} else if (event.key === 'End') {
			event.preventDefault();
			if (flatSelectable.length > 0) activeIndex = flatSelectable.length - 1;
		} else if (event.key === 'Enter') {
			event.preventDefault();
			if (activeIndex >= 0 && activeIndex < flatSelectable.length) {
				selectOption(flatSelectable[activeIndex]);
			}
		}
	}

	function handleDocumentClick(event: MouseEvent) {
		if (open && rootEl && !rootEl.contains(event.target as Node)) {
			closeDropdown();
		}
	}

	function handleFocusOut(event: FocusEvent) {
		if (open && rootEl && !rootEl.contains(event.relatedTarget as Node | null)) {
			closeDropdown();
		}
	}

	$effect(() => {
		if (!open) return;
		document.addEventListener('mousedown', handleDocumentClick);
		return () => document.removeEventListener('mousedown', handleDocumentClick);
	});
</script>

<div class="searchable-select" bind:this={rootEl} onfocusout={handleFocusOut}>
	{#if name}
		<input type="hidden" {name} value={value ?? ''} {required} />
	{/if}

	<div class="searchable-select-control">
		<input
			bind:this={inputEl}
			id={id || instanceId}
			type="text"
			class="admin-input searchable-select-input"
			role="combobox"
			autocomplete="off"
			aria-expanded={open}
			aria-controls={listboxId}
			aria-autocomplete="list"
			aria-activedescendant={activeOptionId}
			aria-required={required}
			{disabled}
			placeholder={selectedOption ? selectedOption.label : open ? searchPlaceholder : placeholder}
			value={open ? query : (selectedOption?.label ?? '')}
			onfocus={openDropdown}
			oninput={handleInput}
			onkeydown={handleKeydown}
		/>

		{#if clearable && selectedOption && !disabled}
			<button
				type="button"
				class="searchable-select-clear"
				aria-label="Clear selection"
				onclick={clearSelection}
			>
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
					<path d="M18 6 6 18M6 6l12 12" />
				</svg>
			</button>
		{/if}

		<button
			type="button"
			class="searchable-select-chevron"
			tabindex="-1"
			aria-label={open ? 'Close options' : 'Open options'}
			{disabled}
			onclick={() => (open ? closeDropdown() : (openDropdown(), inputEl?.focus()))}
		>
			<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
				<path d="m6 9 6 6 6-6" />
			</svg>
		</button>
	</div>

	{#if open}
		<div id={listboxId} class="searchable-select-menu" role="listbox" aria-label="Options">
			{#if filteredOptions.length === 0}
				<div class="searchable-select-empty">{emptyMessage}</div>
			{:else}
				{#each groupedOptions as bucket}
					{#if bucket.group}
						<div class="searchable-select-group" role="presentation">{bucket.group}</div>
					{/if}
					{#each bucket.items as opt (opt.value)}
						{@const selectableIdx = flatSelectable.findIndex((s) => s.value === opt.value)}
						{@const isActive = selectableIdx >= 0 && selectableIdx === activeIndex}
						{@const isSelected = opt.value === (value ?? '')}
						<div
							id={selectableIdx >= 0 ? `${listboxId}-opt-${selectableIdx}` : undefined}
							role="option"
							tabindex="-1"
							aria-selected={isSelected}
							aria-disabled={opt.disabled ?? false}
							class="searchable-select-option"
							class:is-active={isActive}
							class:is-selected={isSelected}
							class:is-disabled={opt.disabled}
							onmouseenter={() => {
								if (selectableIdx >= 0) activeIndex = selectableIdx;
							}}
							onmousedown={(e) => {
								e.preventDefault();
								selectOption(opt);
							}}
						>
							<div class="searchable-select-option-header">
								<span class="searchable-select-option-label">{opt.label}</span>
								{#if opt.badge}
									<span class="searchable-select-option-badge">{opt.badge}</span>
								{/if}
							</div>
							{#if opt.description}
								<div class="searchable-select-option-desc">{opt.description}</div>
							{/if}
						</div>
					{/each}
				{/each}
			{/if}
		</div>
	{/if}
</div>

<style>
	.searchable-select {
		position: relative;
		width: 100%;
	}
	.searchable-select-control {
		position: relative;
		display: flex;
		align-items: center;
	}
	.searchable-select-input {
		width: 100%;
		padding-right: 3.25rem;
	}
	.searchable-select-clear,
	.searchable-select-chevron {
		position: absolute;
		top: 50%;
		transform: translateY(-50%);
		background: transparent;
		border: 0;
		padding: 0.25rem;
		cursor: pointer;
		color: var(--text-muted, #64748b);
		display: inline-flex;
		align-items: center;
		justify-content: center;
	}
	.searchable-select-clear {
		right: 1.75rem;
	}
	.searchable-select-chevron {
		right: 0.375rem;
	}
	.searchable-select-menu {
		position: absolute;
		z-index: 60;
		top: calc(100% + 0.25rem);
		left: 0;
		right: 0;
		max-height: 18rem;
		overflow-y: auto;
		background: var(--surface, #ffffff);
		border: 1px solid var(--border-color, #cbd5e1);
		border-radius: 0.375rem;
		box-shadow: 0 10px 25px rgba(15, 23, 42, 0.14);
		padding: 0.25rem 0;
	}
	.searchable-select-group {
		padding: 0.375rem 0.75rem 0.2rem;
		font-size: 0.7rem;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.04em;
		color: var(--text-muted, #64748b);
	}
	.searchable-select-option {
		padding: 0.45rem 0.75rem;
		cursor: pointer;
		display: flex;
		flex-direction: column;
		gap: 0.15rem;
	}
	.searchable-select-option.is-active {
		background: var(--surface-hover, #f1f5f9);
	}
	.searchable-select-option.is-selected {
		font-weight: 600;
	}
	.searchable-select-option.is-disabled {
		opacity: 0.5;
		cursor: not-allowed;
	}
	.searchable-select-option-header {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 0.5rem;
	}
	.searchable-select-option-label {
		font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
		font-size: 0.85rem;
	}
	.searchable-select-option-badge {
		font-size: 0.7rem;
		padding: 0.1rem 0.35rem;
		border-radius: 0.25rem;
		background: var(--surface-muted, #e2e8f0);
		color: var(--text-muted, #475569);
	}
	.searchable-select-option-desc {
		font-size: 0.75rem;
		color: var(--text-muted, #64748b);
	}
	.searchable-select-empty {
		padding: 0.75rem;
		text-align: center;
		font-size: 0.85rem;
		color: var(--text-muted, #64748b);
	}
</style>
