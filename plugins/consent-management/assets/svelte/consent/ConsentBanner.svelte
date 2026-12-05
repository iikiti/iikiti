<script>
	let { api, mode = 'banner' } = $props();

	let state = $state(api.getState());
	let view = $state(mode);
	let categories = $state({
		necessary: true,
		functional: Boolean(state?.categories?.functional),
		analytics: Boolean(state?.categories?.analytics),
		marketing: Boolean(state?.categories?.marketing),
		embedded_media: Boolean(state?.categories?.embedded_media),
	});

	const banner = $derived(state?.banner || {});
	const layout = $derived(banner.layout || 'bar-bottom');
	const gpcActive = $derived(Boolean(state?.signals?.gpc || (typeof navigator !== 'undefined' && navigator.globalPrivacyControl === true)));
	const safePolicyUrl = $derived(
		typeof banner.privacyPolicyUrl === 'string' && (banner.privacyPolicyUrl.startsWith('/') || banner.privacyPolicyUrl.startsWith('https://'))
			? banner.privacyPolicyUrl
			: null
	);

	async function handleAcceptAll() {
		state = await api.acceptAll();
	}

	async function handleRejectAll() {
		state = await api.rejectAll();
	}

	async function handleSave() {
		state = await api.setConsent({ categories });
	}
</script>

<div
	class="iikiti-cmp iikiti-cmp--{layout}"
	role="dialog"
	aria-modal={layout === 'modal-center' || view === 'preferences' ? 'true' : 'false'}
	aria-label={banner.title || 'Privacy Preferences'}
>
	<div class="iikiti-cmp__card">
		<div class="iikiti-cmp__header">
			<h2 class="iikiti-cmp__title">{banner.title || 'We value your privacy'}</h2>
			{#if gpcActive}
				<span class="iikiti-cmp__badge">GPC Signal Honored</span>
			{/if}
		</div>

		<p class="iikiti-cmp__desc">
			{banner.description || 'We use cookies and similar technologies to run this site, measure performance, and display embedded media.'}
			{#if safePolicyUrl}
				{' '}<a class="iikiti-cmp__link" href={safePolicyUrl}>{banner.doNotSellLabel || 'Privacy Policy'}</a>
			{/if}
		</p>

		{#if view === 'preferences'}
			<div class="iikiti-cmp__prefs">
				<label class="iikiti-cmp__row">
					<input type="checkbox" checked disabled />
					<span><strong>Necessary</strong> — Required for core security and functionality</span>
				</label>
				<label class="iikiti-cmp__row">
					<input type="checkbox" bind:checked={categories.functional} />
					<span><strong>Functional</strong> — Enhanced site preferences</span>
				</label>
				<label class="iikiti-cmp__row">
					<input type="checkbox" bind:checked={categories.analytics} />
					<span><strong>Analytics</strong> — Aggregated traffic measurement</span>
				</label>
				<label class="iikiti-cmp__row">
					<input type="checkbox" bind:checked={categories.marketing} />
					<span><strong>Marketing</strong> — Advertising &amp; attribution</span>
				</label>
				<label class="iikiti-cmp__row">
					<input type="checkbox" bind:checked={categories.embedded_media} />
					<span><strong>Embedded Media</strong> — YouTube, Vimeo, and social embeds</span>
				</label>
			</div>
		{/if}

		<div class="iikiti-cmp__actions">
			<button type="button" class="iikiti-cmp__btn iikiti-cmp__btn--reject" onclick={handleRejectAll}>
				{banner.rejectAllLabel || 'Reject All'}
			</button>
			{#if view === 'preferences'}
				<button type="button" class="iikiti-cmp__btn iikiti-cmp__btn--primary" onclick={handleSave}>
					{banner.saveLabel || 'Save Preferences'}
				</button>
			{:else}
				<button type="button" class="iikiti-cmp__btn iikiti-cmp__btn--secondary" onclick={() => (view = 'preferences')}>
					{banner.customizeLabel || 'Customize'}
				</button>
			{/if}
			<button type="button" class="iikiti-cmp__btn iikiti-cmp__btn--primary" onclick={handleAcceptAll}>
				{banner.acceptAllLabel || 'Accept All'}
			</button>
		</div>
	</div>
</div>

<style>
	.iikiti-cmp {
		position: fixed;
		z-index: var(--iikiti-cmp-z-index, 9999);
		font-family: var(--iikiti-cmp-font, system-ui, -apple-system, sans-serif);
		color: var(--iikiti-cmp-fg, #111827);
		left: 1rem;
		right: 1rem;
		bottom: 1rem;
	}
	.iikiti-cmp--bar-top { top: 1rem; bottom: auto; }
	.iikiti-cmp--box-bottom-left { right: auto; max-width: 28rem; }
	.iikiti-cmp--box-bottom-right { left: auto; max-width: 28rem; }
	.iikiti-cmp--modal-center { inset: 0; display: grid; place-items: center; background: rgba(0, 0, 0, 0.5); }
	.iikiti-cmp__card {
		background: var(--iikiti-cmp-bg, #ffffff);
		border: 1px solid var(--iikiti-cmp-border, #e5e7eb);
		border-radius: var(--iikiti-cmp-radius, 0.75rem);
		padding: 1.25rem;
		box-shadow: 0 12px 32px rgba(0, 0, 0, 0.14);
		max-width: 48rem;
		margin: 0 auto;
	}
	.iikiti-cmp__header { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; margin-bottom: 0.5rem; }
	.iikiti-cmp__title { margin: 0; font-size: 1.125rem; font-weight: 600; }
	.iikiti-cmp__badge { font-size: 0.75rem; padding: 0.15rem 0.5rem; border-radius: 999px; background: #ecfdf5; color: #065f46; }
	.iikiti-cmp__desc { margin: 0 0 1rem; font-size: 0.9rem; line-height: 1.45; }
	.iikiti-cmp__prefs { display: grid; gap: 0.5rem; margin-bottom: 1rem; }
	.iikiti-cmp__row { display: flex; align-items: center; gap: 0.5rem; font-size: 0.875rem; }
	.iikiti-cmp__actions { display: flex; flex-wrap: wrap; gap: 0.5rem; justify-content: flex-end; }
	.iikiti-cmp__btn {
		padding: 0.5rem 1rem;
		border-radius: var(--iikiti-cmp-btn-radius, 0.5rem);
		border: 1px solid var(--iikiti-cmp-border, #d1d5db);
		font-weight: 500;
		cursor: pointer;
	}
	.iikiti-cmp__btn--primary, .iikiti-cmp__btn--reject {
		background: var(--iikiti-cmp-primary-bg, #111827);
		color: var(--iikiti-cmp-primary-fg, #ffffff);
		border-color: transparent;
	}
	.iikiti-cmp__btn--secondary {
		background: var(--iikiti-cmp-secondary-bg, #f3f4f6);
		color: var(--iikiti-cmp-fg, #111827);
	}
</style>
