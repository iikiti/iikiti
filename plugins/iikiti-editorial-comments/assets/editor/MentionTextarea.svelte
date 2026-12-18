<script>
	import { onDestroy } from 'svelte';
	import { searchMentionableUsers } from './EditorialCommentsStore.js';

	let {
		value = $bindable(''),
		placeholder = 'Write a review comment... Use @username to mention.',
		ariaLabel = 'Review comment',
		disabled = false,
		rows = 3,
		onSubmit = undefined,
	} = $props();

	const listboxId = $props.id();
	let textareaEl = $state(null);
	let suggestions = $state([]);
	let activeIndex = $state(0);
	let mentionStart = $state(-1);
	let mentionQuery = $state('');
	let openBelow = $state(false);
	let isFocused = false;
	let requestSeq = 0;
	let searchTimer = null;
	let blurTimer = null;

	const activeOptionId = $derived(
		suggestions.length > 0 && suggestions[activeIndex] ? `${listboxId}-opt-${suggestions[activeIndex].id}` : undefined,
	);

	export function focus() {
		textareaEl?.focus();
	}

	function closeSuggestions() {
		suggestions = [];
		activeIndex = 0;
		mentionStart = -1;
		mentionQuery = '';
	}

	function updatePlacement() {
		if (!textareaEl || typeof textareaEl.getBoundingClientRect !== 'function') return;
		const rect = textareaEl.getBoundingClientRect();
		openBelow = rect.top < 200;
	}

	function detectMention(text, cursor) {
		const before = text.slice(0, cursor);
		const match = /(?:^|[\s(])@([a-zA-Z0-9._-]{0,40})$/.exec(before);
		if (!match) {
			closeSuggestions();
			return;
		}
		mentionQuery = match[1] ?? '';
		mentionStart = cursor - mentionQuery.length - 1;
		updatePlacement();
		if (searchTimer) clearTimeout(searchTimer);
		const seq = ++requestSeq;
		searchTimer = setTimeout(async () => {
			const users = await searchMentionableUsers(mentionQuery);
			if (seq !== requestSeq || !isFocused) return;
			suggestions = users;
			activeIndex = 0;
		}, 120);
	}

	function handleInput(event) {
		value = event.currentTarget.value;
		detectMention(value, event.currentTarget.selectionStart ?? value.length);
	}

	function handleFocus() {
		isFocused = true;
		if (blurTimer) {
			clearTimeout(blurTimer);
			blurTimer = null;
		}
	}

	function handleBlur() {
		isFocused = false;
		if (blurTimer) clearTimeout(blurTimer);
		blurTimer = setTimeout(() => {
			closeSuggestions();
			blurTimer = null;
		}, 150);
	}

	function insertMention(user) {
		if (mentionStart < 0 || !textareaEl || !user) return;
		const cursor = textareaEl.selectionStart ?? value.length;
		const prefix = value.slice(0, mentionStart);
		const suffix = value.slice(cursor);
		const inserted = `@${user.username} `;
		value = `${prefix}${inserted}${suffix}`;
		closeSuggestions();
		requestAnimationFrame(() => {
			textareaEl?.focus();
			const pos = prefix.length + inserted.length;
			textareaEl?.setSelectionRange(pos, pos);
		});
	}

	function handleKeydown(event) {
		if (suggestions.length > 0) {
			if (event.key === 'ArrowDown') {
				event.preventDefault();
				activeIndex = (activeIndex + 1) % suggestions.length;
				return;
			}
			if (event.key === 'ArrowUp') {
				event.preventDefault();
				activeIndex = (activeIndex - 1 + suggestions.length) % suggestions.length;
				return;
			}
			if (event.key === 'Enter') {
				event.preventDefault();
				insertMention(suggestions[activeIndex]);
				return;
			}
			if (event.key === 'Escape') {
				event.preventDefault();
				closeSuggestions();
				return;
			}
		}
		if ((event.metaKey || event.ctrlKey) && event.key === 'Enter' && onSubmit) {
			event.preventDefault();
			onSubmit();
		}
	}

	onDestroy(() => {
		if (searchTimer) clearTimeout(searchTimer);
		if (blurTimer) clearTimeout(blurTimer);
	});
</script>

<div class="iikiti-mention-input">
	<textarea
		bind:this={textareaEl}
		class="iikiti-mention-input__textarea"
		role="combobox"
		aria-autocomplete="list"
		aria-expanded={suggestions.length > 0}
		aria-controls={listboxId}
		aria-activedescendant={activeOptionId}
		aria-label={ariaLabel}
		{rows}
		{placeholder}
		{disabled}
		{value}
		oninput={handleInput}
		onkeydown={handleKeydown}
		onfocus={handleFocus}
		onblur={handleBlur}
	></textarea>
	{#if suggestions.length > 0}
		<div
			id={listboxId}
			class="iikiti-mention-input__menu"
			class:iikiti-mention-input__menu--below={openBelow}
			role="listbox"
			aria-label="Mentionable users"
		>
			{#each suggestions as user, idx (user.id)}
				<div
					id={`${listboxId}-opt-${user.id}`}
					role="option"
					tabindex="-1"
					aria-selected={idx === activeIndex}
					class="iikiti-mention-input__option"
					class:active={idx === activeIndex}
					onmousedown={(event) => {
						event.preventDefault();
						insertMention(user);
					}}
				>
					<span class="iikiti-mention-input__name">{user.displayName}</span>
					<span class="iikiti-mention-input__handle">@{user.username}</span>
				</div>
			{/each}
		</div>
	{/if}
</div>

<style>
	.iikiti-mention-input { position: relative; width: 100%; }
	.iikiti-mention-input__textarea {
		width: 100%;
		padding: 8px;
		border: 1px solid var(--ik-panel-border, #d1d5db);
		border-radius: 6px;
		background: var(--ik-panel-bg, #fff);
		color: var(--ik-panel-text, inherit);
		font-size: 0.85rem;
		line-height: 1.4;
		resize: vertical;
		box-sizing: border-box;
	}
	.iikiti-mention-input__textarea:focus-visible {
		outline: 2px solid var(--ik-accent, #2563eb);
		outline-offset: 1px;
	}
	.iikiti-mention-input__menu {
		position: absolute;
		left: 0;
		right: 0;
		bottom: calc(100% + 4px);
		z-index: 40;
		max-height: 180px;
		margin: 0;
		padding: 4px;
		overflow-y: auto;
		border: 1px solid var(--ik-panel-border, #d1d5db);
		border-radius: 6px;
		background: var(--ik-panel-bg, #fff);
		color: var(--ik-panel-text, inherit);
		box-shadow: 0 4px 12px rgba(0, 0, 0, 0.14);
	}
	.iikiti-mention-input__menu--below {
		bottom: auto;
		top: calc(100% + 4px);
	}
	.iikiti-mention-input__option {
		display: flex;
		justify-content: space-between;
		gap: 8px;
		width: 100%;
		padding: 6px 8px;
		border-radius: 4px;
		font-size: 0.8rem;
		cursor: pointer;
		box-sizing: border-box;
	}
	.iikiti-mention-input__option.active,
	.iikiti-mention-input__option:hover {
		background: color-mix(in srgb, var(--ik-accent, #2563eb) 14%, transparent);
	}
	.iikiti-mention-input__handle { color: var(--ik-panel-text-muted, #6b7280); }
</style>
