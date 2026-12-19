<script lang="ts">
	type ApiClient = { token?: string | null; siteHost?: string | null };
	type TimeRange = { open: string; close: string };
	type ClosureRule = {
		id: string;
		label: string;
		enabled: boolean;
		matchType: 'date_range' | 'weekdays' | 'nth_weekday_of_month' | 'iso_weeks' | 'months';
		timeMode: 'all_day' | 'between' | 'before' | 'after';
		startDate?: string | null;
		endDate?: string | null;
		days?: string[];
		weekday?: string | null;
		occurrence?: number | null;
		weeks?: number[];
		months?: number[];
		startTime?: string | null;
		endTime?: string | null;
	};
	type HolidayRule = {
		id: string;
		name: string;
		enabled: boolean;
		recurrence: 'fixed_date' | 'floating_nth_weekday' | 'one_off';
		mode: 'closed' | 'modified_hours';
		month?: number | null;
		day?: number | null;
		weekday?: string | null;
		occurrence?: number | null;
		date?: string | null;
		hours: TimeRange[];
	};

	const weekdays = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

	let {
		api,
		timezone = $bindable('UTC'),
		closedBehavior = $bindable('notice_only'),
		closedMessage = $bindable(''),
		weeklyHours = $bindable<Record<string, TimeRange[]>>({}),
		closureRules = $bindable<ClosureRule[]>([]),
		holidays = $bindable<HolidayRule[]>([]),
		previewEndpoint = '/api/admin/ecommerce/settings/hours/preview',
	}: {
		api?: ApiClient;
		timezone?: string;
		closedBehavior?: string;
		closedMessage?: string;
		weeklyHours?: Record<string, TimeRange[]>;
		closureRules?: ClosureRule[];
		holidays?: HolidayRule[];
		previewEndpoint?: string;
	} = $props();

	let previewAt = $state('');
	let previewResult = $state<{ isOpen?: boolean; reason?: string; activeRuleLabel?: string | null; nextOpenAt?: string | null } | null>(null);
	let previewError = $state('');

	function authHeaders(json = true): Record<string, string> {
		const headers: Record<string, string> = {};
		if (json) headers['Content-Type'] = 'application/json';
		if (api?.token) headers['X-AUTH-TOKEN'] = api.token;
		if (api?.siteHost) headers['X-SITE-HOST'] = api.siteHost;
		return headers;
	}

	function addDayWindow(day: string): void {
		weeklyHours = {
			...weeklyHours,
			[day]: [...(weeklyHours[day] ?? []), { open: '09:00', close: '17:00' }],
		};
	}

	function removeDayWindow(day: string, idx: number): void {
		weeklyHours = { ...weeklyHours, [day]: (weeklyHours[day] ?? []).filter((_, i) => i !== idx) };
	}

	function addClosureRule(): void {
		closureRules = [
			...closureRules,
			{
				id: `closure_${Date.now()}`,
				label: 'Custom Closure',
				enabled: true,
				matchType: 'weekdays',
				timeMode: 'between',
				days: ['monday'],
				startTime: '12:00',
				endTime: '13:00',
			},
		];
	}

	function removeClosureRule(idx: number): void {
		closureRules = closureRules.filter((_, i) => i !== idx);
	}

	function parseCsvInts(value: string): number[] {
		return value
			.split(',')
			.map((v) => Number(v.trim()))
			.filter((n) => Number.isInteger(n) && n > 0);
	}

	function parseCsvStrings(value: string): string[] {
		return value
			.split(',')
			.map((v) => v.trim().toLowerCase())
			.filter(Boolean);
	}

	function addHoliday(): void {
		holidays = [
			...holidays,
			{
				id: `holiday_${Date.now()}`,
				name: 'Holiday',
				enabled: true,
				recurrence: 'fixed_date',
				mode: 'closed',
				month: 12,
				day: 25,
				hours: [],
			},
		];
	}

	function removeHoliday(idx: number): void {
		holidays = holidays.filter((_, i) => i !== idx);
	}

	function addHolidayWindow(holiday: HolidayRule): void {
		holiday.hours = [...(holiday.hours ?? []), { open: '10:00', close: '14:00' }];
		holidays = [...holidays];
	}

	async function runPreview(): Promise<void> {
		previewError = '';
		try {
			const res = await fetch(previewEndpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: authHeaders(true),
				body: JSON.stringify({
					storeTimezone: timezone,
					storeHours: { timezone, weeklyHours, closureRules, holidays },
					at: previewAt || undefined,
					days: 7,
				}),
			});
			const body = await res.json();
			if (!res.ok) {
				previewError = body.error ?? 'Preview failed.';
				previewResult = null;
				return;
			}
			previewResult = body.evaluation ?? null;
		} catch {
			previewError = 'Unable to reach preview endpoint.';
		}
	}
</script>

<div class="iikiti-store-hours-editor" aria-label="Store hours and closure rules">
	<fieldset>
		<legend>Schedule Policy</legend>
		<label>
			Timezone (IANA)
			<input type="text" bind:value={timezone} placeholder="America/New_York" />
		</label>
		<label>
			When Closed Behavior
			<select bind:value={closedBehavior}>
				<option value="notice_only">Notice Banner Only</option>
				<option value="allow_scheduled">Allow Scheduled / Pre-Order</option>
				<option value="block_checkout">Block Checkout</option>
			</select>
		</label>
		<label>
			Closed Message
			<textarea bind:value={closedMessage} rows="2" placeholder="We are currently closed."></textarea>
		</label>
	</fieldset>

	<fieldset>
		<legend>Weekly Operating Hours</legend>
		{#each weekdays as day}
			<div class="hours-row">
				<strong style="text-transform: capitalize; min-width: 6rem; display: inline-block;">{day}</strong>
				{#each weeklyHours[day] ?? [] as win, idx}
					<span>
						<input type="time" bind:value={win.open} aria-label="{day} open {idx + 1}" />
						&ndash;
						<input type="time" bind:value={win.close} aria-label="{day} close {idx + 1}" />
						<button type="button" onclick={() => removeDayWindow(day, idx)}>Remove</button>
					</span>
				{/each}
				<button type="button" onclick={() => addDayWindow(day)}>+ Window</button>
			</div>
		{/each}
	</fieldset>

	<fieldset>
		<legend>Custom Closure Rules</legend>
		{#each closureRules as rule, idx}
			<div class="closure-row">
				<input type="checkbox" bind:checked={rule.enabled} aria-label="Enable closure rule" />
				<input type="text" bind:value={rule.label} placeholder="Label" />
				<select bind:value={rule.matchType}>
					<option value="date_range">Date Range</option>
					<option value="weekdays">Weekdays</option>
					<option value="nth_weekday_of_month">Nth Weekday of Month</option>
					<option value="iso_weeks">ISO Weeks</option>
					<option value="months">Months</option>
				</select>
				{#if rule.matchType === 'date_range'}
					<input type="date" bind:value={rule.startDate} aria-label="Start date" />
					<input type="date" bind:value={rule.endDate} aria-label="End date" />
				{:else if rule.matchType === 'weekdays'}
					<input
						type="text"
						value={(rule.days ?? []).join(',')}
						oninput={(e) => (rule.days = parseCsvStrings((e.currentTarget as HTMLInputElement).value))}
						placeholder="monday,friday"
						aria-label="Weekdays CSV"
					/>
				{:else if rule.matchType === 'nth_weekday_of_month'}
					<select bind:value={rule.weekday} aria-label="Weekday">
						{#each weekdays as day}
							<option value={day}>{day}</option>
						{/each}
					</select>
					<input type="number" bind:value={rule.occurrence} placeholder="1..4 or -1" aria-label="Occurrence" />
				{:else if rule.matchType === 'iso_weeks'}
					<input
						type="text"
						value={(rule.weeks ?? []).join(',')}
						oninput={(e) => (rule.weeks = parseCsvInts((e.currentTarget as HTMLInputElement).value))}
						placeholder="1,52"
						aria-label="ISO weeks CSV"
					/>
				{:else if rule.matchType === 'months'}
					<input
						type="text"
						value={(rule.months ?? []).join(',')}
						oninput={(e) => (rule.months = parseCsvInts((e.currentTarget as HTMLInputElement).value))}
						placeholder="7,8"
						aria-label="Months CSV"
					/>
				{/if}
				<select bind:value={rule.timeMode}>
					<option value="all_day">All Day</option>
					<option value="between">Between Hours</option>
					<option value="before">Before Hour</option>
					<option value="after">After Hour</option>
				</select>
				{#if rule.timeMode === 'between' || rule.timeMode === 'after'}
					<input type="time" bind:value={rule.startTime} aria-label="Start time" />
				{/if}
				{#if rule.timeMode === 'between' || rule.timeMode === 'before'}
					<input type="time" bind:value={rule.endTime} aria-label="End time" />
				{/if}
				<button type="button" onclick={() => removeClosureRule(idx)}>Delete</button>
			</div>
		{/each}
		<button type="button" onclick={addClosureRule}>+ Add Closure Rule</button>
	</fieldset>

	<fieldset>
		<legend>Holidays &amp; Modified Holiday Hours</legend>
		{#each holidays as holiday, idx}
			<div class="holiday-row">
				<input type="checkbox" bind:checked={holiday.enabled} aria-label="Enable holiday" />
				<input type="text" bind:value={holiday.name} placeholder="Holiday Name" />
				<select bind:value={holiday.recurrence}>
					<option value="fixed_date">Fixed Date</option>
					<option value="floating_nth_weekday">Floating Nth Weekday</option>
					<option value="one_off">One-Off Date</option>
				</select>
				{#if holiday.recurrence === 'fixed_date'}
					<input type="number" min="1" max="12" bind:value={holiday.month} placeholder="Month" aria-label="Month" />
					<input type="number" min="1" max="31" bind:value={holiday.day} placeholder="Day" aria-label="Day" />
				{:else if holiday.recurrence === 'floating_nth_weekday'}
					<input type="number" min="1" max="12" bind:value={holiday.month} placeholder="Month" aria-label="Month" />
					<select bind:value={holiday.weekday} aria-label="Weekday">
						{#each weekdays as day}
							<option value={day}>{day}</option>
						{/each}
					</select>
					<input type="number" bind:value={holiday.occurrence} placeholder="1..4 or -1" aria-label="Occurrence" />
				{:else}
					<input type="date" bind:value={holiday.date} aria-label="Holiday date" />
				{/if}
				<select bind:value={holiday.mode}>
					<option value="closed">Closed</option>
					<option value="modified_hours">Modified Hours</option>
				</select>
				{#if holiday.mode === 'modified_hours'}
					{#each holiday.hours ?? [] as hwin, hidx}
						<input type="time" bind:value={hwin.open} aria-label="Holiday open {hidx + 1}" />
						<input type="time" bind:value={hwin.close} aria-label="Holiday close {hidx + 1}" />
					{/each}
					<button type="button" onclick={() => addHolidayWindow(holiday)}>+ Hours</button>
				{/if}
				<button type="button" onclick={() => removeHoliday(idx)}>Delete</button>
			</div>
		{/each}
		<button type="button" onclick={addHoliday}>+ Add Holiday</button>
	</fieldset>

	<fieldset>
		<legend>Test Date &amp; Time Preview</legend>
		<input type="datetime-local" bind:value={previewAt} />
		<button type="button" onclick={runPreview}>Test Schedule</button>
		{#if previewError}
			<p role="alert">{previewError}</p>
		{/if}
		{#if previewResult}
			<p>
				Status: <strong>{previewResult.isOpen ? 'OPEN' : 'CLOSED'}</strong>
				({previewResult.reason}{previewResult.activeRuleLabel ? ` — ${previewResult.activeRuleLabel}` : ''})
				{#if previewResult.nextOpenAt}
					&middot; Next open: {previewResult.nextOpenAt}
				{/if}
			</p>
		{/if}
	</fieldset>
</div>
