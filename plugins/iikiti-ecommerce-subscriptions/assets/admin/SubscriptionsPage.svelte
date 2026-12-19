<script lang="ts">
	interface Plan {
		id: number;
		intervalUnit: string;
		intervalCount: number;
		priceMinor: number;
		currencyCode: string;
		dunningScheduleId: number | null;
	}

	interface SubscriptionRow {
		id: number;
		planId: number;
		state: string;
		dunningStatus: string;
		dunningAttemptCount: number;
		nextRetryAt: string | null;
		gracePeriodEndsAt: string | null;
		lastFailureType: string | null;
		lastFailureCode: string | null;
	}

	interface DunningStep {
		stepNumber: number;
		delayHours: number;
		emailSenderKey: string | null;
		subjectOverride: string | null;
		sendCardUpdateLink: boolean;
	}

	interface DunningSchedule {
		id: number;
		name: string;
		isDefault: boolean;
		enabled: boolean;
		gracePeriodHours: number;
		exhaustionAction: 'expire' | 'pause';
		hardDeclinePolicy: 'normal' | 'skip_retries_keep_grace' | 'immediate_exhaust';
		smartRetryEnabled: boolean;
		quietHoursStart: number | null;
		quietHoursEnd: number | null;
		steps: DunningStep[];
	}

	interface AttemptRow {
		id: number;
		attemptNumber: number;
		source: string;
		status: string;
		declineType: string | null;
		declineCode: string | null;
		failureMessage: string | null;
		emailSenderKey: string | null;
		attemptedAt: string;
	}

	interface ApiClient {
		getToken?: () => string | null;
		getSiteHost?: () => string | null;
	}

	let { api }: { api?: ApiClient } = $props();

	let activeTab = $state<'plans' | 'dunning' | 'schedules'>('plans');
	let plans = $state<Plan[]>([]);
	let subscriptions = $state<SubscriptionRow[]>([]);
	let schedules = $state<DunningSchedule[]>([]);
	let attemptsBySub = $state<Record<number, AttemptRow[]>>({});
	let error = $state<string | null>(null);
	let notice = $state<string | null>(null);
	let editingScheduleId = $state<number | null>(null);

	function defaultSteps(): DunningStep[] {
		return [
			{ stepNumber: 1, delayHours: 24, emailSenderKey: 'ecommerce.subscription_renewal_failed', subjectOverride: null, sendCardUpdateLink: true },
			{ stepNumber: 2, delayHours: 72, emailSenderKey: 'ecommerce.subscription_dunning_reminder', subjectOverride: null, sendCardUpdateLink: true },
			{ stepNumber: 3, delayHours: 168, emailSenderKey: 'ecommerce.subscription_dunning_reminder', subjectOverride: null, sendCardUpdateLink: true },
			{ stepNumber: 4, delayHours: 288, emailSenderKey: 'ecommerce.subscription_dunning_final_warning', subjectOverride: null, sendCardUpdateLink: true },
		];
	}

	let formName = $state('Default Dunning');
	let formIsDefault = $state(true);
	let formGraceHours = $state(360);
	let formExhaustion = $state<'expire' | 'pause'>('expire');
	let formHardDecline = $state<'normal' | 'skip_retries_keep_grace' | 'immediate_exhaust'>('skip_retries_keep_grace');
	let formSmartRetry = $state(true);
	let formQuietStart = $state('');
	let formQuietEnd = $state('');
	let formSteps = $state<DunningStep[]>(defaultSteps());

	const TAB_ORDER: Array<'plans' | 'dunning' | 'schedules'> = ['plans', 'dunning', 'schedules'];

	const SENDER_OPTIONS = [
		{ value: 'ecommerce.subscription_renewal_failed', label: 'Renewal Failed (Initial)' },
		{ value: 'ecommerce.subscription_dunning_reminder', label: 'Retry Reminder' },
		{ value: 'ecommerce.subscription_dunning_final_warning', label: 'Final Warning' },
	];

	function authHeaders(extra: Record<string, string> = {}): Record<string, string> {
		const headers: Record<string, string> = { ...extra };
		const token = api?.getToken?.();
		if (token) headers['X-AUTH-TOKEN'] = token;
		const siteHost = api?.getSiteHost?.();
		if (siteHost) headers['X-SITE-HOST'] = siteHost;
		return headers;
	}

	function resetForm(): void {
		editingScheduleId = null;
		formName = 'Default Dunning';
		formIsDefault = schedules.length === 0;
		formGraceHours = 360;
		formExhaustion = 'expire';
		formHardDecline = 'skip_retries_keep_grace';
		formSmartRetry = true;
		formQuietStart = '';
		formQuietEnd = '';
		formSteps = defaultSteps();
	}

	function startEditSchedule(s: DunningSchedule): void {
		editingScheduleId = s.id;
		formName = s.name;
		formIsDefault = s.isDefault;
		formGraceHours = s.gracePeriodHours;
		formExhaustion = s.exhaustionAction;
		formHardDecline = s.hardDeclinePolicy;
		formSmartRetry = s.smartRetryEnabled;
		formQuietStart = s.quietHoursStart === null ? '' : String(s.quietHoursStart);
		formQuietEnd = s.quietHoursEnd === null ? '' : String(s.quietHoursEnd);
		formSteps = s.steps.length > 0 ? s.steps.map((st) => ({ ...st })) : defaultSteps();
		error = null;
		notice = null;
	}

	function handleTabKeydown(event: KeyboardEvent, idx: number): void {
		let nextIdx: number | null = null;
		if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
			nextIdx = (idx + 1) % TAB_ORDER.length;
		} else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
			nextIdx = (idx - 1 + TAB_ORDER.length) % TAB_ORDER.length;
		} else if (event.key === 'Home') {
			nextIdx = 0;
		} else if (event.key === 'End') {
			nextIdx = TAB_ORDER.length - 1;
		}
		if (nextIdx === null) return;
		event.preventDefault();
		activeTab = TAB_ORDER[nextIdx];
		document.getElementById(`sub-tab-${TAB_ORDER[nextIdx]}`)?.focus();
	}

	async function loadAll(): Promise<void> {
		error = null;
		const errors: string[] = [];
		const [pRes, sRes, exRes, dRes] = await Promise.all([
			fetch('/api/admin/ecommerce/subscriptions/plans', { credentials: 'same-origin', headers: authHeaders() }),
			fetch('/api/admin/ecommerce/subscriptions?state=past_due', { credentials: 'same-origin', headers: authHeaders() }),
			fetch('/api/admin/ecommerce/subscriptions?dunningStatus=exhausted', { credentials: 'same-origin', headers: authHeaders() }),
			fetch('/api/admin/ecommerce/subscriptions/dunning-schedules', { credentials: 'same-origin', headers: authHeaders() }),
		]);
		if (pRes.ok) plans = await pRes.json();
		else errors.push(`plans (HTTP ${pRes.status})`);

		const merged = new Map<number, SubscriptionRow>();
		if (sRes.ok) {
			for (const row of (await sRes.json()) as SubscriptionRow[]) merged.set(row.id, row);
		} else {
			errors.push(`past-due queue (HTTP ${sRes.status})`);
		}
		if (exRes.ok) {
			for (const row of (await exRes.json()) as SubscriptionRow[]) merged.set(row.id, row);
		} else {
			errors.push(`exhausted queue (HTTP ${exRes.status})`);
		}
		subscriptions = Array.from(merged.values()).sort((a, b) => b.id - a.id);

		if (dRes.ok) schedules = await dRes.json();
		else errors.push(`dunning schedules (HTTP ${dRes.status})`);

		if (errors.length > 0) {
			error = `Failed to load: ${errors.join(', ')}.`;
		}
	}

	async function assignPlanSchedule(planId: number, value: string): Promise<void> {
		const res = await fetch(`/api/admin/ecommerce/subscriptions/plans/${planId}/dunning-schedule`, {
			method: 'PUT',
			credentials: 'same-origin',
			headers: authHeaders({ 'Content-Type': 'application/json' }),
			body: JSON.stringify({ dunningScheduleId: value === '' ? null : Number(value) }),
		});
		if (res.ok) {
			notice = `Updated dunning schedule for plan #${planId}.`;
			await loadAll();
		} else {
			error = `Failed to assign schedule (HTTP ${res.status}).`;
		}
	}

	async function runSubAction(subId: number, op: 'retry' | 'extend-grace' | 'exhaust'): Promise<void> {
		if (op === 'exhaust' && !window.confirm(`Expire or suspend subscription #${subId} immediately?`)) {
			return;
		}
		const res = await fetch(`/api/admin/ecommerce/subscriptions/${subId}/dunning/${op}`, {
			method: 'POST',
			credentials: 'same-origin',
			headers: authHeaders({ 'Content-Type': 'application/json' }),
			body: op === 'extend-grace' ? JSON.stringify({ hours: 72, reason: 'Admin grace extension' }) : undefined,
		});
		if (res.ok) {
			const data = (await res.json().catch(() => ({}))) as { action?: string; state?: string; message?: string };
			const outcomeText = data.action ? `${data.action}${data.state ? ` (${data.state})` : ''}` : op;
			notice = `Subscription #${subId}: ${outcomeText}.`;
			await loadAll();
		} else {
			const data = (await res.json().catch(() => ({}))) as { error?: string };
			error = data.error ?? `Action failed (HTTP ${res.status}).`;
		}
	}

	async function loadAttempts(subId: number): Promise<void> {
		const res = await fetch(`/api/admin/ecommerce/subscriptions/${subId}/dunning-attempts`, {
			credentials: 'same-origin',
			headers: authHeaders(),
		});
		if (res.ok) {
			attemptsBySub = { ...attemptsBySub, [subId]: await res.json() };
		} else {
			error = `Failed to load attempts for subscription #${subId} (HTTP ${res.status}).`;
		}
	}

	function addStep(): void {
		if (formSteps.length >= 10) return;
		const lastDelay = formSteps[formSteps.length - 1]?.delayHours ?? 0;
		formSteps = [
			...formSteps,
			{
				stepNumber: formSteps.length + 1,
				delayHours: Math.min(2160, lastDelay + 24),
				emailSenderKey: 'ecommerce.subscription_dunning_reminder',
				subjectOverride: null,
				sendCardUpdateLink: true,
			},
		];
	}

	function removeStep(idx: number): void {
		if (formSteps.length <= 1) return;
		formSteps = formSteps.filter((_, i) => i !== idx).map((s, i) => ({ ...s, stepNumber: i + 1 }));
	}

	async function saveSchedule(event: Event): Promise<void> {
		event.preventDefault();
		error = null;
		notice = null;
		const isEdit = editingScheduleId !== null;
		const url = isEdit
			? `/api/admin/ecommerce/subscriptions/dunning-schedules/${editingScheduleId}`
			: '/api/admin/ecommerce/subscriptions/dunning-schedules';
		const res = await fetch(url, {
			method: isEdit ? 'PUT' : 'POST',
			credentials: 'same-origin',
			headers: authHeaders({ 'Content-Type': 'application/json' }),
			body: JSON.stringify({
				name: formName,
				isDefault: formIsDefault,
				enabled: true,
				gracePeriodHours: Number(formGraceHours),
				exhaustionAction: formExhaustion,
				hardDeclinePolicy: formHardDecline,
				smartRetryEnabled: formSmartRetry,
				quietHoursStart: formQuietStart === '' ? null : Number(formQuietStart),
				quietHoursEnd: formQuietEnd === '' ? null : Number(formQuietEnd),
				steps: formSteps,
			}),
		});
		if (res.ok) {
			notice = isEdit ? `Updated dunning schedule #${editingScheduleId}.` : 'Dunning schedule created.';
			resetForm();
			await loadAll();
		} else {
			const data = (await res.json().catch(() => ({}))) as { error?: string };
			error = data.error ?? `Failed to save schedule (HTTP ${res.status}).`;
		}
	}

	async function deleteSchedule(id: number, name: string): Promise<void> {
		if (!window.confirm(`Delete dunning schedule "${name}" (#${id})?`)) {
			return;
		}
		const res = await fetch(`/api/admin/ecommerce/subscriptions/dunning-schedules/${id}`, {
			method: 'DELETE',
			credentials: 'same-origin',
			headers: authHeaders(),
		});
		if (res.ok) {
			if (editingScheduleId === id) resetForm();
			notice = `Deleted dunning schedule #${id}.`;
			await loadAll();
		} else {
			error = `Failed to delete schedule (HTTP ${res.status}).`;
		}
	}

	$effect(() => {
		void loadAll();
	});

	const pastDueSubs = $derived(subscriptions.filter((s) => s.state === 'past_due' || s.dunningStatus === 'in_progress' || s.dunningStatus === 'exhausted'));
</script>

<section class="ecommerce-subscriptions-admin">
	<header>
		<h1>Subscriptions &amp; Dunning</h1>
		<p>
			Manage recurring plans, failed-payment recovery schedules, and grace periods.
			<a href="#/pipelines">Open Visual Pipelines</a> to automate custom recovery workflows.
		</p>
	</header>

	{#if error}<p role="alert">{error}</p>{/if}
	{#if notice}<p role="status">{notice}</p>{/if}

	<nav role="tablist" aria-label="Subscription management tabs">
		<button
			type="button"
			id="sub-tab-plans"
			role="tab"
			aria-controls="sub-panel-plans"
			aria-selected={activeTab === 'plans'}
			tabindex={activeTab === 'plans' ? 0 : -1}
			onclick={() => (activeTab = 'plans')}
			onkeydown={(e) => handleTabKeydown(e, 0)}
		>Plans ({plans.length})</button>
		<button
			type="button"
			id="sub-tab-dunning"
			role="tab"
			aria-controls="sub-panel-dunning"
			aria-selected={activeTab === 'dunning'}
			tabindex={activeTab === 'dunning' ? 0 : -1}
			onclick={() => (activeTab = 'dunning')}
			onkeydown={(e) => handleTabKeydown(e, 1)}
		>Past-Due &amp; Dunning Queue ({pastDueSubs.length})</button>
		<button
			type="button"
			id="sub-tab-schedules"
			role="tab"
			aria-controls="sub-panel-schedules"
			aria-selected={activeTab === 'schedules'}
			tabindex={activeTab === 'schedules' ? 0 : -1}
			onclick={() => (activeTab = 'schedules')}
			onkeydown={(e) => handleTabKeydown(e, 2)}
		>Dunning Schedules ({schedules.length})</button>
	</nav>

	{#if activeTab === 'plans'}
		<div id="sub-panel-plans" role="tabpanel" aria-labelledby="sub-tab-plans">
		<ul>
			{#each plans as p (p.id)}
				<li>
					<strong>Plan #{p.id}</strong> — {(p.priceMinor / 100).toFixed(2)} {p.currencyCode} / {p.intervalCount} {p.intervalUnit}
					<label>
						Dunning schedule
						<select
							value={p.dunningScheduleId ?? ''}
							onchange={(e) => assignPlanSchedule(p.id, (e.currentTarget as HTMLSelectElement).value)}
						>
							<option value="">Site Default</option>
							{#each schedules as s (s.id)}
								<option value={s.id}>{s.name}{s.isDefault ? ' (Default)' : ''}</option>
							{/each}
						</select>
					</label>
				</li>
			{/each}
		</ul>
		</div>
	{:else if activeTab === 'dunning'}
		<div id="sub-panel-dunning" role="tabpanel" aria-labelledby="sub-tab-dunning">
		{#if pastDueSubs.length === 0}
			<p>No subscriptions are currently in dunning or exhausted.</p>
		{:else}
			<table>
				<thead>
					<tr>
						<th>ID</th>
						<th>Plan</th>
						<th>State</th>
						<th>Attempts</th>
						<th>Failure</th>
						<th>Next Retry</th>
						<th>Grace Ends</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
					{#each pastDueSubs as s (s.id)}
						<tr>
							<td>#{s.id}</td>
							<td>#{s.planId}</td>
							<td>{s.state} ({s.dunningStatus})</td>
							<td>{s.dunningAttemptCount}</td>
							<td>{s.lastFailureType ?? '-'} {s.lastFailureCode ?? ''}</td>
							<td>{s.nextRetryAt ?? '-'}</td>
							<td>{s.gracePeriodEndsAt ?? '-'}</td>
							<td>
								<button type="button" onclick={() => runSubAction(s.id, 'retry')}>Retry Now</button>
								{#if s.state === 'past_due'}
									<button type="button" onclick={() => runSubAction(s.id, 'extend-grace')}>Extend +72h</button>
									<button type="button" onclick={() => runSubAction(s.id, 'exhaust')}>Expire/Suspend</button>
								{/if}
								<button type="button" onclick={() => loadAttempts(s.id)}>Attempts</button>
							</td>
						</tr>
						{#if attemptsBySub[s.id]}
							<tr>
								<td colspan="8">
									<ul>
										{#each attemptsBySub[s.id] as a (a.id)}
											<li>#{a.attemptNumber} ({a.source}) — {a.status} {a.declineType ?? ''} {a.declineCode ?? ''} {a.failureMessage ?? ''} [{a.attemptedAt}]</li>
										{/each}
									</ul>
								</td>
							</tr>
						{/if}
					{/each}
				</tbody>
			</table>
		{/if}
		</div>
	{:else}
		<div id="sub-panel-schedules" role="tabpanel" aria-labelledby="sub-tab-schedules">
		<h2>Existing Schedules</h2>
		<ul>
			{#each schedules as s (s.id)}
				<li>
					<strong>{s.name}</strong> {s.isDefault ? '(Default)' : ''} — Grace: {s.gracePeriodHours}h, Exhaust: {s.exhaustionAction}, Hard decline: {s.hardDeclinePolicy}, Steps: {s.steps.length}
					<button type="button" onclick={() => startEditSchedule(s)}>Edit</button>
					<button type="button" onclick={() => deleteSchedule(s.id, s.name)}>Delete</button>
				</li>
			{/each}
		</ul>

		<h2>{editingScheduleId !== null ? `Edit Dunning Schedule #${editingScheduleId}` : 'Create Dunning Schedule'}</h2>
		<p>Note: Custom templates assigned in <code>iikiti-communications</code> override step subject lines. Subject overrides may not include <code>cardUpdateUrl</code>.</p>
		<form onsubmit={saveSchedule}>
			<label for="sched-name">Name <input id="sched-name" type="text" required maxlength="128" bind:value={formName} /></label>
			<label><input type="checkbox" bind:checked={formIsDefault} /> Set as site default</label>
			<label for="sched-grace">Grace period (hours) <input id="sched-grace" type="number" min="1" max="2160" required bind:value={formGraceHours} /></label>
			<label for="sched-exhaust">
				When retries exhaust
				<select id="sched-exhaust" bind:value={formExhaustion}>
					<option value="expire">Expire subscription</option>
					<option value="pause">Pause / suspend (recoverable)</option>
				</select>
			</label>
			<label for="sched-hard">
				Hard decline policy
				<select id="sched-hard" bind:value={formHardDecline}>
					<option value="skip_retries_keep_grace">Stop retries, keep grace window</option>
					<option value="normal">Follow normal retry schedule</option>
					<option value="immediate_exhaust">Exhaust immediately</option>
				</select>
			</label>
			<label><input type="checkbox" bind:checked={formSmartRetry} /> Enable smart retry timing (UTC)</label>
			<label for="sched-qstart">Quiet hours start (UTC 0-23) <input id="sched-qstart" type="number" min="0" max="23" bind:value={formQuietStart} /></label>
			<label for="sched-qend">Quiet hours end (UTC 0-23) <input id="sched-qend" type="number" min="0" max="23" bind:value={formQuietEnd} /></label>

			<h3>Retry Steps</h3>
			{#each formSteps as step, idx (step.stepNumber)}
				<div>
					<span>Step {step.stepNumber}</span>
					<label for={`step-delay-${idx}`}>Step {step.stepNumber} delay (hours) <input id={`step-delay-${idx}`} type="number" min="1" max="2160" required bind:value={step.delayHours} /></label>
					<label for={`step-email-${idx}`}>
						Step {step.stepNumber} email
						<select id={`step-email-${idx}`} bind:value={step.emailSenderKey}>
							{#each SENDER_OPTIONS as opt}
								<option value={opt.value}>{opt.label}</option>
							{/each}
						</select>
					</label>
					<label for={`step-subj-${idx}`}>Step {step.stepNumber} subject override <input id={`step-subj-${idx}`} type="text" maxlength="191" bind:value={step.subjectOverride} /></label>
					<label><input type="checkbox" bind:checked={step.sendCardUpdateLink} /> Include card-update link for step {step.stepNumber}</label>
					<button type="button" onclick={() => removeStep(idx)} disabled={formSteps.length <= 1}>Remove Step {step.stepNumber}</button>
				</div>
			{/each}
			<button type="button" onclick={addStep} disabled={formSteps.length >= 10}>Add Step</button>
			<button type="submit">{editingScheduleId !== null ? 'Update Schedule' : 'Save Schedule'}</button>
			{#if editingScheduleId !== null}
				<button type="button" onclick={resetForm}>Cancel Edit</button>
			{/if}
		</form>
		</div>
	{/if}
</section>
