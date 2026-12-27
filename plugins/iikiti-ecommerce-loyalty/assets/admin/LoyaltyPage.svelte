<script lang="ts">
	type Tab = 'program' | 'tiers' | 'accounts';

	interface ApiClientLike {
		get: (url: string) => Promise<unknown>;
		post: (url: string, body?: unknown) => Promise<unknown>;
		put: (url: string, body?: unknown) => Promise<unknown>;
		delete: (url: string) => Promise<unknown>;
	}

	interface TierRow {
		id: number;
		slug: string;
		name: string;
		rankOrder: number;
		thresholdValue: number;
		earnMultiplierBps: number;
		userGroupId: number | null;
		benefits: string[];
		isActive: boolean;
	}

	interface AccountRow {
		id: number;
		userId: number;
		balancePoints: number;
		lifetimeEarnedPoints: number;
		lifetimeRedeemedPoints: number;
		currentTierId: number | null;
		tierGraceUntil: string | null;
		updatedAt: string;
	}

	interface AccountDetail {
		id: number;
		userId: number;
		balancePoints: number;
		lifetimeEarnedPoints: number;
		lifetimeRedeemedPoints: number;
		currentTierId: number | null;
		tierQualifiedAt: string | null;
		tierGraceUntil: string | null;
		ledger: Array<{ id: number; deltaPoints: number; balanceAfterPoints: number; reason: string; createdAt: string }>;
		tierHistory: Array<{ id: number; fromTierId: number | null; toTierId: number | null; qualifyingValue: number; reason: string; createdAt: string }>;
	}

	let { api }: { api: ApiClientLike } = $props();

	const tabs: Array<{ id: Tab; label: string }> = [
		{ id: 'program', label: 'Program Settings' },
		{ id: 'tiers', label: 'VIP Tiers' },
		{ id: 'accounts', label: 'Member Accounts' },
	];

	function readInitialTab(): Tab {
		if (typeof window === 'undefined') return 'program';
		const qIndex = window.location.hash.indexOf('?');
		if (qIndex === -1) return 'program';
		const tabParam = new URLSearchParams(window.location.hash.slice(qIndex + 1)).get('tab');
		return tabParam === 'tiers' || tabParam === 'accounts' ? tabParam : 'program';
	}

	let activeTab = $state<Tab>(readInitialTab());
	let loading = $state(false);
	let busy = $state(false);
	let status = $state('');
	let error = $state('');
	let fetchToken = 0;

	let program = $state<Record<string, unknown>>({
		enabled: false,
		pointsName: 'Points',
		baseCurrencyCode: 'USD',
		earnPointsPerUnit: 100,
		redeemPointsPerUnit: 100,
		minRedeemPoints: 100,
		maxRedeemPercent: 100,
		earnOnShipping: false,
		earnOnTax: false,
		defaultExpiryDays: 365,
		expiryWarningDays: 14,
		tierBasis: 'points',
		tierEvaluationWindowDays: 365,
		tierGraceDays: 30,
		milestoneSignupPoints: 0,
		milestoneFirstOrderPoints: 0,
		verifiedReviewPoints: 0,
		birthdayPoints: 0,
		birthdayMinAccountAgeDays: 30,
	});

	let tiers = $state<TierRow[]>([]);
	let accounts = $state<AccountRow[]>([]);
	let selectedAccount = $state<AccountDetail | null>(null);

	// Tier form state
	let editingTierId = $state<number | null>(null);
	let tierSlug = $state('');
	let tierName = $state('');
	let tierRankOrder = $state(1);
	let tierThresholdValue = $state(500);
	let tierMultiplierBps = $state(10000);
	let tierUserGroupId = $state('');
	let tierBenefitsText = $state('');
	let tierIsActive = $state(true);
	let confirmDeleteTierId = $state<number | null>(null);

	// Manual adjust form state
	let adjustPoints = $state(0);
	let adjustReason = $state('');
	let adjustQualifying = $state(false);
	let adjustExpiresAt = $state('');

	function extractError(err: unknown, fallback: string): string {
		if (err && typeof err === 'object') {
			const e = err as { message?: string; data?: { error?: string } };
			return e.data?.error ?? e.message ?? fallback;
		}
		return fallback;
	}

	function tierNameById(tierId: number | null): string {
		if (tierId === null) return '—';
		return tiers.find((t) => t.id === tierId)?.name ?? `#${tierId}`;
	}

	function formatMultiplier(bps: number): string {
		return `${(bps / 10000).toFixed(2)}× (${bps} bps)`;
	}

	function selectTab(tab: Tab): void {
		activeTab = tab;
		status = '';
		error = '';
		if (typeof window !== 'undefined') {
			const baseHash = window.location.hash.split('?')[0] || '#/ecommerce/loyalty';
			window.history.replaceState(null, '', `${baseHash}?tab=${tab}`);
		}
	}

	function handleTabKeydown(event: KeyboardEvent, idx: number): void {
		let next = idx;
		if (event.key === 'ArrowRight') next = (idx + 1) % tabs.length;
		else if (event.key === 'ArrowLeft') next = (idx - 1 + tabs.length) % tabs.length;
		else if (event.key === 'Home') next = 0;
		else if (event.key === 'End') next = tabs.length - 1;
		else return;
		event.preventDefault();
		const target = tabs[next];
		selectTab(target.id);
		document.getElementById(`loyalty-tab-${target.id}`)?.focus();
	}

	async function loadProgram(): Promise<void> {
		const token = ++fetchToken;
		loading = true;
		error = '';
		try {
			const data = (await api.get('/api/admin/ecommerce/loyalty/program')) as Record<string, unknown>;
			if (token === fetchToken) program = data;
		} catch (err) {
			if (token === fetchToken) error = extractError(err, 'Failed to load loyalty program settings.');
		} finally {
			if (token === fetchToken) loading = false;
		}
	}

	async function saveProgram(event: SubmitEvent): Promise<void> {
		event.preventDefault();
		busy = true;
		status = '';
		error = '';
		try {
			const normalizeNullableInt = (val: unknown): number | null => {
				if (val === '' || val === null || val === undefined) return null;
				const parsed = Number(val);
				return Number.isNaN(parsed) ? null : parsed;
			};
			const payload = {
				...program,
				baseCurrencyCode: String(program.baseCurrencyCode ?? 'USD').trim().toUpperCase(),
				defaultExpiryDays: normalizeNullableInt(program.defaultExpiryDays),
				tierEvaluationWindowDays: normalizeNullableInt(program.tierEvaluationWindowDays),
			};
			program = (await api.put('/api/admin/ecommerce/loyalty/program', payload)) as Record<string, unknown>;
			status = 'Loyalty program settings saved.';
		} catch (err) {
			error = extractError(err, 'Failed to save loyalty program settings.');
		} finally {
			busy = false;
		}
	}

	async function loadTiers(): Promise<void> {
		const token = ++fetchToken;
		loading = true;
		error = '';
		try {
			const data = (await api.get('/api/admin/ecommerce/loyalty/tiers')) as TierRow[];
			if (token === fetchToken) tiers = data;
		} catch (err) {
			if (token === fetchToken) error = extractError(err, 'Failed to load VIP tiers.');
		} finally {
			if (token === fetchToken) loading = false;
		}
	}

	function resetTierForm(): void {
		editingTierId = null;
		tierSlug = '';
		tierName = '';
		tierRankOrder = (tiers.reduce((m, t) => Math.max(m, t.rankOrder), 0) || 0) + 1;
		tierThresholdValue = 500;
		tierMultiplierBps = 10000;
		tierUserGroupId = '';
		tierBenefitsText = '';
		tierIsActive = true;
	}

	function startEditTier(tier: TierRow): void {
		editingTierId = tier.id;
		tierSlug = tier.slug;
		tierName = tier.name;
		tierRankOrder = tier.rankOrder;
		tierThresholdValue = tier.thresholdValue;
		tierMultiplierBps = tier.earnMultiplierBps;
		tierUserGroupId = tier.userGroupId !== null ? String(tier.userGroupId) : '';
		tierBenefitsText = (tier.benefits ?? []).join('\n');
		tierIsActive = tier.isActive;
	}

	async function saveTier(event: SubmitEvent): Promise<void> {
		event.preventDefault();
		busy = true;
		status = '';
		error = '';
		const payload = {
			slug: tierSlug.trim(),
			name: tierName.trim(),
			rankOrder: Number(tierRankOrder),
			thresholdValue: Number(tierThresholdValue),
			earnMultiplierBps: Number(tierMultiplierBps),
			userGroupId: tierUserGroupId.trim() !== '' ? Number(tierUserGroupId) : null,
			benefits: tierBenefitsText.split('\n').map((s) => s.trim()).filter(Boolean),
			isActive: tierIsActive,
		};
		try {
			if (editingTierId !== null) {
				await api.put(`/api/admin/ecommerce/loyalty/tiers/${editingTierId}`, payload);
				status = `Updated tier "${payload.name}".`;
			} else {
				await api.post('/api/admin/ecommerce/loyalty/tiers', payload);
				status = `Created tier "${payload.name}".`;
			}
			resetTierForm();
			await loadTiers();
		} catch (err) {
			error = extractError(err, 'Failed to save VIP tier.');
		} finally {
			busy = false;
		}
	}

	async function deleteTier(id: number): Promise<void> {
		busy = true;
		status = '';
		error = '';
		try {
			await api.delete(`/api/admin/ecommerce/loyalty/tiers/${id}`);
			confirmDeleteTierId = null;
			status = 'VIP tier deleted and affected accounts re-evaluated.';
			await loadTiers();
		} catch (err) {
			error = extractError(err, 'Failed to delete VIP tier.');
		} finally {
			busy = false;
		}
	}

	async function loadAccounts(): Promise<void> {
		const token = ++fetchToken;
		loading = true;
		error = '';
		try {
			const [accountList, tierList] = await Promise.all([
				api.get('/api/admin/ecommerce/loyalty/accounts') as Promise<AccountRow[]>,
				api.get('/api/admin/ecommerce/loyalty/tiers') as Promise<TierRow[]>,
			]);
			if (token === fetchToken) {
				accounts = accountList;
				tiers = tierList;
			}
		} catch (err) {
			if (token === fetchToken) error = extractError(err, 'Failed to load member accounts.');
		} finally {
			if (token === fetchToken) loading = false;
		}
	}

	async function inspectAccount(userId: number): Promise<void> {
		busy = true;
		error = '';
		try {
			selectedAccount = (await api.get(`/api/admin/ecommerce/loyalty/accounts/${userId}`)) as AccountDetail;
			adjustPoints = 0;
			adjustReason = '';
			adjustQualifying = false;
			adjustExpiresAt = '';
		} catch (err) {
			error = extractError(err, 'Failed to load member account details.');
		} finally {
			busy = false;
		}
	}

	async function submitAdjustment(event: SubmitEvent): Promise<void> {
		event.preventDefault();
		if (!selectedAccount || adjustPoints === 0) return;
		busy = true;
		status = '';
		error = '';
		try {
			await api.post(`/api/admin/ecommerce/loyalty/accounts/${selectedAccount.userId}/adjust`, {
				points: Number(adjustPoints),
				reason: adjustReason.trim(),
				qualifying: adjustQualifying,
				expiresAt: adjustExpiresAt.trim() !== '' ? adjustExpiresAt.trim() : null,
			});
			status = `Adjusted balance by ${adjustPoints > 0 ? `+${adjustPoints}` : adjustPoints} points.`;
			await inspectAccount(selectedAccount.userId);
			await loadAccounts();
		} catch (err) {
			error = extractError(err, 'Failed to adjust loyalty points.');
		} finally {
			busy = false;
		}
	}

	async function recalculateTier(userId: number): Promise<void> {
		busy = true;
		status = '';
		error = '';
		try {
			await api.post(`/api/admin/ecommerce/loyalty/accounts/${userId}/recalculate-tier`);
			status = `Recalculated VIP tier for user #${userId}.`;
			await inspectAccount(userId);
			await loadAccounts();
		} catch (err) {
			error = extractError(err, 'Failed to recalculate VIP tier.');
		} finally {
			busy = false;
		}
	}

	$effect(() => {
		if (activeTab === 'program') {
			void loadProgram();
		} else if (activeTab === 'tiers') {
			void loadTiers();
		} else {
			void loadAccounts();
		}
	});
</script>

<section class="p-6 space-y-6 text-text">
	<header class="space-y-4">
		<div class="flex flex-wrap items-center justify-between gap-4">
			<div>
				<h1 class="text-2xl font-semibold text-text">Loyalty, Points &amp; VIP Tiers</h1>
				<p class="text-sm text-text-muted">Manage site earn/redemption rules, expiring FIFO lots, VIP tier UserGroup mappings, and member balances.</p>
			</div>
			<a href="#/pipelines" class="admin-btn admin-btn-secondary text-sm">Open Visual Pipelines</a>
		</div>

		<div role="tablist" aria-label="Loyalty sections" class="flex gap-2 border-b border-border">
			{#each tabs as tab, idx (tab.id)}
				<button
					id="loyalty-tab-{tab.id}"
					type="button"
					role="tab"
					aria-selected={activeTab === tab.id}
					aria-controls="loyalty-panel-{tab.id}"
					tabindex={activeTab === tab.id ? 0 : -1}
					class="admin-tab {activeTab === tab.id ? 'border-primary text-primary font-medium' : 'text-text-muted'}"
					onclick={() => selectTab(tab.id)}
					onkeydown={(e) => handleTabKeydown(e, idx)}
				>
					{tab.label}
				</button>
			{/each}
		</div>
	</header>

	{#if error}
		<div role="alert" class="rounded border border-danger bg-danger-subtle px-4 py-3 text-sm text-danger">{error}</div>
	{/if}
	{#if status}
		<div role="status" aria-live="polite" class="rounded border border-success bg-success-subtle px-4 py-3 text-sm text-success">{status}</div>
	{/if}

	{#if activeTab === 'program'}
		<div id="loyalty-panel-program" role="tabpanel" aria-labelledby="loyalty-tab-program" class="admin-card p-6" aria-busy={loading || busy}>
			{#if loading}
				<p class="text-sm text-text-muted">Loading program settings…</p>
			{:else}
				<form class="space-y-6" onsubmit={saveProgram}>
					<fieldset class="space-y-4 border-b border-border pb-6">
						<legend class="text-base font-medium text-text">Earning &amp; Redemption</legend>
						<label class="flex items-center gap-2 text-sm text-text">
							<input type="checkbox" bind:checked={program.enabled as boolean} />
							<span>Enable Loyalty Program for this site</span>
						</label>
						<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Points Name</span>
								<input class="admin-input admin-input-md w-full" type="text" bind:value={program.pointsName as string} required maxlength="64" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Base Currency (ISO-4217)</span>
								<input class="admin-input admin-input-md w-full" type="text" bind:value={program.baseCurrencyCode as string} required maxlength="3" pattern="[A-Za-z]{3}" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Earn Points per 1.00 Unit</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.earnPointsPerUnit as number} min="0" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Redeem Points per 1.00 Unit</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.redeemPointsPerUnit as number} min="1" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Minimum Redeem Points</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.minRedeemPoints as number} min="0" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Max Order % Payable with Points</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.maxRedeemPercent as number} min="1" max="100" />
							</label>
						</div>
						<div class="flex flex-wrap gap-6 text-sm text-text">
							<label class="flex items-center gap-2">
								<input type="checkbox" bind:checked={program.earnOnShipping as boolean} />
								<span>Earn points on shipping</span>
							</label>
							<label class="flex items-center gap-2">
								<input type="checkbox" bind:checked={program.earnOnTax as boolean} />
								<span>Earn points on tax</span>
							</label>
						</div>
					</fieldset>

					<fieldset class="space-y-4 border-b border-border pb-6">
						<legend class="text-base font-medium text-text">Expiration &amp; VIP Tiers</legend>
						<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Default Expiry Days (blank = never)</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.defaultExpiryDays as number} min="1" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Expiry Warning Window (days)</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.expiryWarningDays as number} min="0" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Tier Qualification Basis</span>
								<select class="admin-input admin-input-md w-full" bind:value={program.tierBasis as string}>
									<option value="points">Qualifying Points</option>
									<option value="spend_minor">Qualifying Spend (minor units)</option>
								</select>
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Tier Window Days (blank = lifetime)</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.tierEvaluationWindowDays as number} min="1" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Tier Grace Period Days</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.tierGraceDays as number} min="0" />
							</label>
						</div>
					</fieldset>

					<fieldset class="space-y-4">
						<legend class="text-base font-medium text-text">Milestones, Reviews &amp; Birthday Bonus</legend>
						<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Signup Bonus Points</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.milestoneSignupPoints as number} min="0" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">First Order Bonus Points</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.milestoneFirstOrderPoints as number} min="0" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Verified Review Bonus Points</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.verifiedReviewPoints as number} min="0" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Birthday Bonus Points</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.birthdayPoints as number} min="0" />
							</label>
							<label class="block space-y-1 text-sm">
								<span class="text-text-muted">Birthday Min Account Age (days)</span>
								<input class="admin-input admin-input-md w-full" type="number" bind:value={program.birthdayMinAccountAgeDays as number} min="0" />
							</label>
						</div>
					</fieldset>

					<div class="flex justify-end">
						<button type="submit" class="admin-btn admin-btn-primary" disabled={busy}>
							{busy ? 'Saving…' : 'Save Program Settings'}
						</button>
					</div>
				</form>
			{/if}
		</div>
	{:else if activeTab === 'tiers'}
		<div id="loyalty-panel-tiers" role="tabpanel" aria-labelledby="loyalty-tab-tiers" class="space-y-6" aria-busy={loading || busy}>
			<div class="admin-card p-6">
				<h2 class="mb-4 text-lg font-medium text-text">{editingTierId !== null ? 'Edit VIP Tier' : 'Create VIP Tier'}</h2>
				<form class="grid grid-cols-1 gap-4 md:grid-cols-3" onsubmit={saveTier}>
					<label class="block space-y-1 text-sm">
						<span class="text-text-muted">Slug</span>
						<input class="admin-input admin-input-md w-full" type="text" bind:value={tierSlug} required maxlength="64" placeholder="gold" />
					</label>
					<label class="block space-y-1 text-sm">
						<span class="text-text-muted">Name</span>
						<input class="admin-input admin-input-md w-full" type="text" bind:value={tierName} required maxlength="128" placeholder="Gold" />
					</label>
					<label class="block space-y-1 text-sm">
						<span class="text-text-muted">Rank Order</span>
						<input class="admin-input admin-input-md w-full" type="number" bind:value={tierRankOrder} required min="1" />
					</label>
					<label class="block space-y-1 text-sm">
						<span class="text-text-muted">Threshold Value</span>
						<input class="admin-input admin-input-md w-full" type="number" bind:value={tierThresholdValue} required min="0" />
					</label>
					<label class="block space-y-1 text-sm">
						<span class="text-text-muted">Earn Multiplier (bps, 10000 = 1×)</span>
						<input class="admin-input admin-input-md w-full" type="number" bind:value={tierMultiplierBps} required min="10000" max="100000" />
					</label>
					<label class="block space-y-1 text-sm">
						<span class="text-text-muted">Linked Site UserGroup ID (optional)</span>
						<input class="admin-input admin-input-md w-full" type="number" bind:value={tierUserGroupId} min="1" />
					</label>
					<label class="block space-y-1 text-sm md:col-span-2">
						<span class="text-text-muted">Benefits (one per line)</span>
						<textarea class="admin-input w-full" rows="2" bind:value={tierBenefitsText}></textarea>
					</label>
					<div class="flex flex-col justify-between gap-2">
						<label class="flex items-center gap-2 text-sm text-text">
							<input type="checkbox" bind:checked={tierIsActive} />
							<span>Active</span>
						</label>
						<div class="flex gap-2">
							<button type="submit" class="admin-btn admin-btn-primary" disabled={busy}>
								{editingTierId !== null ? 'Update Tier' : 'Create Tier'}
							</button>
							{#if editingTierId !== null}
								<button type="button" class="admin-btn admin-btn-secondary" onclick={resetTierForm}>Cancel</button>
							{/if}
						</div>
					</div>
				</form>
			</div>

			<div class="admin-card overflow-x-auto p-0">
				{#if loading}
					<p class="p-6 text-sm text-text-muted">Loading VIP tiers…</p>
				{:else if tiers.length === 0}
					<p class="p-6 text-sm text-text-muted">No VIP tiers configured yet.</p>
				{:else}
					<table class="admin-table w-full text-sm">
						<thead>
							<tr>
								<th scope="col">Rank</th>
								<th scope="col">Name</th>
								<th scope="col">Threshold</th>
								<th scope="col">Multiplier</th>
								<th scope="col">UserGroup ID</th>
								<th scope="col">Status</th>
								<th scope="col">Actions</th>
							</tr>
						</thead>
						<tbody>
							{#each tiers as tier (tier.id)}
								<tr>
									<td>{tier.rankOrder}</td>
									<td>{tier.name} <span class="text-text-muted">({tier.slug})</span></td>
									<td>{tier.thresholdValue}</td>
									<td>{formatMultiplier(tier.earnMultiplierBps)}</td>
									<td>{tier.userGroupId ?? '—'}</td>
									<td>{tier.isActive ? 'Active' : 'Inactive'}</td>
									<td class="flex gap-2">
										<button type="button" class="admin-btn admin-btn-secondary text-xs" onclick={() => startEditTier(tier)}>Edit</button>
										{#if confirmDeleteTierId === tier.id}
											<button type="button" class="admin-btn admin-btn-danger text-xs" disabled={busy} onclick={() => deleteTier(tier.id)}>Confirm Delete</button>
											<button type="button" class="admin-btn admin-btn-secondary text-xs" onclick={() => (confirmDeleteTierId = null)}>Cancel</button>
										{:else}
											<button type="button" class="admin-btn admin-btn-danger text-xs" onclick={() => (confirmDeleteTierId = tier.id)}>Delete</button>
										{/if}
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				{/if}
			</div>
		</div>
	{:else}
		<div id="loyalty-panel-accounts" role="tabpanel" aria-labelledby="loyalty-tab-accounts" class="space-y-6" aria-busy={loading || busy}>
			<div class="admin-card overflow-x-auto p-0">
				{#if loading}
					<p class="p-6 text-sm text-text-muted">Loading member accounts…</p>
				{:else if accounts.length === 0}
					<p class="p-6 text-sm text-text-muted">No member loyalty accounts yet.</p>
				{:else}
					<table class="admin-table w-full text-sm">
						<thead>
							<tr>
								<th scope="col">User ID</th>
								<th scope="col">Balance</th>
								<th scope="col">Lifetime Earned</th>
								<th scope="col">Lifetime Redeemed</th>
								<th scope="col">Current Tier</th>
								<th scope="col">Actions</th>
							</tr>
						</thead>
						<tbody>
							{#each accounts as acc (acc.id)}
								<tr>
									<td>#{acc.userId}</td>
									<td class={acc.balancePoints < 0 ? 'text-danger font-medium' : ''}>{acc.balancePoints}</td>
									<td>{acc.lifetimeEarnedPoints}</td>
									<td>{acc.lifetimeRedeemedPoints}</td>
									<td>{tierNameById(acc.currentTierId)}</td>
									<td>
										<button type="button" class="admin-btn admin-btn-secondary text-xs" onclick={() => inspectAccount(acc.userId)}>Inspect</button>
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				{/if}
			</div>

			{#if selectedAccount}
				<div class="admin-card space-y-6 p-6">
					<div class="flex flex-wrap items-center justify-between gap-4">
						<div>
							<h2 class="text-lg font-medium text-text">Member #{selectedAccount.userId}</h2>
							<p class="text-sm text-text-muted">Balance: {selectedAccount.balancePoints} · Tier: {tierNameById(selectedAccount.currentTierId)}</p>
						</div>
						<div class="flex gap-2">
							<button type="button" class="admin-btn admin-btn-secondary text-sm" disabled={busy} onclick={() => recalculateTier(selectedAccount!.userId)}>Recalculate Tier</button>
							<button type="button" class="admin-btn admin-btn-secondary text-sm" onclick={() => (selectedAccount = null)}>Close</button>
						</div>
					</div>

					<form class="grid grid-cols-1 gap-4 border-y border-border py-4 md:grid-cols-4" onsubmit={submitAdjustment}>
						<label class="block space-y-1 text-sm">
							<span class="text-text-muted">Points Delta (+/-)</span>
							<input class="admin-input admin-input-md w-full" type="number" bind:value={adjustPoints} required />
						</label>
						<label class="block space-y-1 text-sm">
							<span class="text-text-muted">Reason Note</span>
							<input class="admin-input admin-input-md w-full" type="text" bind:value={adjustReason} maxlength="200" />
						</label>
						<label class="block space-y-1 text-sm">
							<span class="text-text-muted">Expires At (ISO, optional)</span>
							<input class="admin-input admin-input-md w-full" type="text" bind:value={adjustExpiresAt} placeholder="2027-12-31T00:00:00Z" />
						</label>
						<div class="flex flex-col justify-between gap-2">
							<label class="flex items-center gap-2 text-sm text-text">
								<input type="checkbox" bind:checked={adjustQualifying} />
								<span>Counts toward VIP tier</span>
							</label>
							<button type="submit" class="admin-btn admin-btn-primary text-sm" disabled={busy || adjustPoints === 0}>Apply Adjustment</button>
						</div>
					</form>

					<div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
						<div>
							<h3 class="mb-2 text-sm font-medium text-text">Recent Ledger</h3>
							<table class="admin-table w-full text-xs">
								<thead>
									<tr>
										<th scope="col">Delta</th>
										<th scope="col">Balance</th>
										<th scope="col">Reason</th>
										<th scope="col">Date</th>
									</tr>
								</thead>
								<tbody>
									{#each selectedAccount.ledger as entry (entry.id)}
										<tr>
											<td>{entry.deltaPoints > 0 ? `+${entry.deltaPoints}` : entry.deltaPoints}</td>
											<td>{entry.balanceAfterPoints}</td>
											<td>{entry.reason}</td>
											<td>{entry.createdAt.slice(0, 10)}</td>
										</tr>
									{/each}
								</tbody>
							</table>
						</div>
						<div>
							<h3 class="mb-2 text-sm font-medium text-text">Tier History</h3>
							<table class="admin-table w-full text-xs">
								<thead>
									<tr>
										<th scope="col">Transition</th>
										<th scope="col">Reason</th>
										<th scope="col">Date</th>
									</tr>
								</thead>
								<tbody>
									{#each selectedAccount.tierHistory as th (th.id)}
										<tr>
											<td>{tierNameById(th.fromTierId)} → {tierNameById(th.toTierId)}</td>
											<td>{th.reason}</td>
											<td>{th.createdAt.slice(0, 10)}</td>
										</tr>
									{/each}
								</tbody>
							</table>
						</div>
					</div>
				</div>
			{/if}
		</div>
	{/if}
</section>
