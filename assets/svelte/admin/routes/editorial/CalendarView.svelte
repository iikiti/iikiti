<script lang="ts">
	import { formatLocalDateTime } from '$lib/publishingDate';
	import {
		type CalendarEvent,
		type CalendarMode,
		type EditorialScheduledItem,
		combineDateWithTime,
		expandItemsToEvents,
		getMonthGrid,
		getRangeForView,
		getWeekDays,
		groupEventsByDay,
		toLocalDayKey,
	} from './calendarMath';

	interface Props {
		items: EditorialScheduledItem[];
		mode: CalendarMode;
		anchorDate: Date;
		busy: boolean;
		onNavigate: (nextAnchor: Date) => void;
		onModeChange: (nextMode: CalendarMode) => void;
		onRescheduleDrop: (item: EditorialScheduledItem, kind: 'publish' | 'unpublish', newIso: string) => void;
		onOpenReschedule: (item: EditorialScheduledItem) => void;
	}

	let {
		items,
		mode,
		anchorDate,
		busy,
		onNavigate,
		onModeChange,
		onRescheduleDrop,
		onOpenReschedule,
	}: Props = $props();

	let draggedEvent = $state<CalendarEvent | null>(null);
	let dropTargetDay = $state<string | null>(null);

	const todayKey = toLocalDayKey(new Date());
	const events = $derived(expandItemsToEvents(items));
	const eventsByDay = $derived(groupEventsByDay(events));
	const monthCells = $derived(getMonthGrid(anchorDate.getFullYear(), anchorDate.getMonth()));
	const weekDays = $derived(getWeekDays(anchorDate));

	const agendaDays = $derived.by(() => {
		const { from, to } = getRangeForView('agenda', anchorDate);
		const fromMs = Date.parse(from);
		const toMs = Date.parse(to);
		const clamped = events.filter((ev) => {
			const ms = Date.parse(ev.at);
			return !Number.isNaN(ms) && ms >= fromMs && ms <= toMs;
		});
		const byDay = groupEventsByDay(clamped);
		const keys = Array.from(byDay.keys()).sort();
		return keys.map((dayKey) => ({ dayKey, events: byDay.get(dayKey) ?? [] }));
	});

	const headerLabel = $derived.by(() => {
		if (mode === 'month') {
			return anchorDate.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
		}
		if (mode === 'week') {
			const first = weekDays[0]?.date;
			const last = weekDays[6]?.date;
			if (!first || !last) return '';
			return `${first.toLocaleDateString(undefined, { month: 'short', day: 'numeric' })} – ${last.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })}`;
		}
		return `Agenda from ${anchorDate.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })}`;
	});

	const isSafeEditorUrl = (url: string | null): url is string =>
		typeof url === 'string' && /^\/(?![/\\])/.test(url);

	function step(direction: -1 | 1): void {
		if (mode === 'month') {
			onNavigate(new Date(anchorDate.getFullYear(), anchorDate.getMonth() + direction, 1));
		} else if (mode === 'week') {
			onNavigate(new Date(anchorDate.getFullYear(), anchorDate.getMonth(), anchorDate.getDate() + direction * 7));
		} else {
			onNavigate(new Date(anchorDate.getFullYear(), anchorDate.getMonth(), anchorDate.getDate() + direction * 14));
		}
	}

	function handleDragStart(ev: CalendarEvent, e: DragEvent): void {
		if (busy) return;
		draggedEvent = ev;
		e.dataTransfer?.setData('text/plain', ev.key);
		if (e.dataTransfer) {
			e.dataTransfer.effectAllowed = 'move';
		}
	}

	function handleDragOver(dayKey: string, e: DragEvent): void {
		if (!draggedEvent || busy) return;
		e.preventDefault();
		dropTargetDay = dayKey;
	}

	function handleDrop(dayKey: string, e: DragEvent): void {
		e.preventDefault();
		const ev = draggedEvent;
		draggedEvent = null;
		dropTargetDay = null;
		if (!ev || busy || ev.dayKey === dayKey) return;
		const sourceIso = ev.kind === 'publish' ? ev.item.publishAt : ev.item.unpublishAt;
		const nextIso = combineDateWithTime(dayKey, sourceIso);
		onRescheduleDrop(ev.item, ev.kind, nextIso);
	}
</script>

<div class="calendar-toolbar">
	<div class="calendar-nav">
		<button type="button" onclick={() => step(-1)} disabled={busy}>&larr; Prev</button>
		<button type="button" onclick={() => onNavigate(new Date())} disabled={busy}>Today</button>
		<button type="button" onclick={() => step(1)} disabled={busy}>Next &rarr;</button>
		<strong class="calendar-heading">{headerLabel}</strong>
	</div>
	<div class="calendar-modes" role="group" aria-label="Calendar view mode">
		<button type="button" class:active={mode === 'month'} onclick={() => onModeChange('month')}>Month</button>
		<button type="button" class:active={mode === 'week'} onclick={() => onModeChange('week')}>Week</button>
		<button type="button" class:active={mode === 'agenda'} onclick={() => onModeChange('agenda')}>Agenda</button>
	</div>
</div>

{#if mode === 'month'}
	<div class="weekday-header">
		{#each ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as wd}
			<div>{wd}</div>
		{/each}
	</div>
	<div class="month-grid">
		{#each monthCells as cell (cell.dayKey)}
			{@const dayEvents = eventsByDay.get(cell.dayKey) ?? []}
			<div
				class="day-cell"
				class:outside={!cell.inMonth}
				class:today={cell.dayKey === todayKey}
				class:drop-target={dropTargetDay === cell.dayKey}
				role="region"
				aria-label={cell.dayKey}
				ondragover={(e) => handleDragOver(cell.dayKey, e)}
				ondragleave={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node) && dropTargetDay === cell.dayKey) dropTargetDay = null; }}
				ondrop={(e) => handleDrop(cell.dayKey, e)}
			>
				<div class="day-number">{cell.date.getDate()}</div>
				<div class="day-events" role="list">
					{#each dayEvents as ev (ev.key)}
						<div
							class="event-chip"
							class:unpublish={ev.kind === 'unpublish'}
							class:halted={ev.item.isHalted}
							draggable={!busy}
							role="listitem"
							ondragstart={(e) => handleDragStart(ev, e)}
							ondragend={() => { draggedEvent = null; dropTargetDay = null; }}
						>
							<span class="kind-pill">{ev.kind === 'publish' ? 'Pub' : 'Unpub'}</span>
							{#if isSafeEditorUrl(ev.item.editorUrl)}
								<a href={ev.item.editorUrl} class="event-title">{ev.item.title || `${ev.item.objectType}#${ev.item.objectId}`}</a>
							{:else}
								<span class="event-title">{ev.item.title || `${ev.item.objectType}#${ev.item.objectId}`}</span>
							{/if}
							{#if ev.item.locale}
								<span class="meta-tag">{ev.item.locale}</span>
							{/if}
							{#if (ev.item.releaseIds?.length ?? 0) > 0}
								<span class="meta-tag release">R:{ev.item.releaseIds?.length}</span>
							{/if}
							<button
								type="button"
								class="reschedule-btn"
								onclick={() => onOpenReschedule(ev.item)}
								disabled={busy}
								aria-label={`Reschedule ${ev.item.title || ev.item.objectId}`}
							>
								Reschedule…
							</button>
						</div>
					{/each}
				</div>
			</div>
		{/each}
	</div>
{:else if mode === 'week'}
	<div class="week-grid">
		{#each weekDays as day (day.dayKey)}
			{@const dayEvents = eventsByDay.get(day.dayKey) ?? []}
			<div
				class="week-column"
				class:today={day.dayKey === todayKey}
				class:drop-target={dropTargetDay === day.dayKey}
				role="region"
				aria-label={day.dayKey}
				ondragover={(e) => handleDragOver(day.dayKey, e)}
				ondragleave={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node) && dropTargetDay === day.dayKey) dropTargetDay = null; }}
				ondrop={(e) => handleDrop(day.dayKey, e)}
			>
				<div class="week-day-header">
					{day.date.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' })}
				</div>
				<div class="day-events" role="list">
					{#each dayEvents as ev (ev.key)}
						<div
							class="event-chip"
							class:unpublish={ev.kind === 'unpublish'}
							class:halted={ev.item.isHalted}
							draggable={!busy}
							role="listitem"
							ondragstart={(e) => handleDragStart(ev, e)}
							ondragend={() => { draggedEvent = null; dropTargetDay = null; }}
						>
							<div class="event-row-top">
								<span class="kind-pill">{ev.kind === 'publish' ? 'Publish' : 'Unpublish'}</span>
								<span class="event-time">{formatLocalDateTime(ev.at)}</span>
							</div>
							{#if isSafeEditorUrl(ev.item.editorUrl)}
								<a href={ev.item.editorUrl} class="event-title">{ev.item.title || `${ev.item.objectType}#${ev.item.objectId}`}</a>
							{:else}
								<span class="event-title">{ev.item.title || `${ev.item.objectType}#${ev.item.objectId}`}</span>
							{/if}
							<div class="event-meta">
								<span>{ev.item.contentTypeSlug || ev.item.objectType}</span>
								{#if ev.item.locale}<span>{ev.item.locale}</span>{/if}
								{#if (ev.item.releaseIds?.length ?? 0) > 0}<span>{ev.item.releaseIds?.length} release(s)</span>{/if}
							</div>
							<button type="button" class="reschedule-btn" onclick={() => onOpenReschedule(ev.item)} disabled={busy} aria-label={`Reschedule ${ev.item.title || ev.item.objectId}`}>
								Reschedule…
							</button>
						</div>
					{/each}
				</div>
			</div>
		{/each}
	</div>
{:else}
	{#if agendaDays.length === 0}
		<p class="empty-msg">No scheduled publish or unpublish events in this window.</p>
	{:else}
		<div class="agenda-list">
			{#each agendaDays as group (group.dayKey)}
				<div class="agenda-day">
					<h4>{group.dayKey}</h4>
					<ul>
						{#each group.events as ev (ev.key)}
							<li class="agenda-item">
								<span class="kind-pill" class:unpublish={ev.kind === 'unpublish'}>
									{ev.kind === 'publish' ? 'Publish' : 'Unpublish'}
								</span>
								<span class="event-time">{formatLocalDateTime(ev.at)}</span>
								{#if isSafeEditorUrl(ev.item.editorUrl)}
									<a href={ev.item.editorUrl} class="event-title">{ev.item.title || `${ev.item.objectType}#${ev.item.objectId}`}</a>
								{:else}
									<span class="event-title">{ev.item.title || `${ev.item.objectType}#${ev.item.objectId}`}</span>
								{/if}
								<span class="meta-tag">{ev.item.contentTypeSlug || ev.item.objectType}</span>
								{#if ev.item.locale}<span class="meta-tag">{ev.item.locale}</span>{/if}
								<button type="button" class="reschedule-btn" onclick={() => onOpenReschedule(ev.item)} disabled={busy}>
									Reschedule…
								</button>
							</li>
						{/each}
					</ul>
				</div>
			{/each}
		</div>
	{/if}
{/if}

<style>
	.calendar-toolbar {
		display: flex;
		justify-content: space-between;
		align-items: center;
		flex-wrap: wrap;
		gap: 0.75rem;
		margin-bottom: 0.75rem;
	}
	.calendar-nav,
	.calendar-modes {
		display: flex;
		align-items: center;
		gap: 0.375rem;
	}
	.calendar-toolbar button {
		padding: 0.35rem 0.7rem;
		border: 1px solid #cbd5e1;
		border-radius: 0.375rem;
		background: #fff;
		font-size: 0.85rem;
		cursor: pointer;
	}
	.calendar-modes button.active {
		background: #1d4ed8;
		color: #fff;
		border-color: #1d4ed8;
	}
	.calendar-heading {
		margin-left: 0.5rem;
		font-size: 1rem;
		color: #0f172a;
	}
	.weekday-header {
		display: grid;
		grid-template-columns: repeat(7, minmax(0, 1fr));
		font-size: 0.75rem;
		font-weight: 600;
		color: #475569;
		text-transform: uppercase;
		margin-bottom: 0.25rem;
	}
	.weekday-header > div {
		padding: 0.25rem 0.5rem;
	}
	.month-grid {
		display: grid;
		grid-template-columns: repeat(7, minmax(0, 1fr));
		border-top: 1px solid #e2e8f0;
		border-left: 1px solid #e2e8f0;
	}
	.day-cell {
		min-height: 6.5rem;
		border-right: 1px solid #e2e8f0;
		border-bottom: 1px solid #e2e8f0;
		padding: 0.35rem;
		background: #fff;
	}
	.day-cell.outside {
		background: #f8fafc;
		color: #94a3b8;
	}
	.day-cell.today,
	.week-column.today {
		background: #eff6ff;
	}
	.day-cell.drop-target,
	.week-column.drop-target {
		outline: 2px dashed #2563eb;
		outline-offset: -2px;
	}
	.day-number {
		font-size: 0.75rem;
		font-weight: 600;
		margin-bottom: 0.25rem;
	}
	.week-grid {
		display: grid;
		grid-template-columns: repeat(7, minmax(0, 1fr));
		gap: 0.5rem;
	}
	.week-column {
		min-height: 16rem;
		border: 1px solid #e2e8f0;
		border-radius: 0.5rem;
		padding: 0.5rem;
		background: #fff;
	}
	.week-day-header {
		font-size: 0.8rem;
		font-weight: 600;
		margin-bottom: 0.5rem;
		color: #1e293b;
	}
	.day-events {
		display: flex;
		flex-direction: column;
		gap: 0.25rem;
	}
	.event-chip {
		padding: 0.3rem 0.4rem;
		border-radius: 0.375rem;
		background: #dbeafe;
		border: 1px solid #93c5fd;
		font-size: 0.75rem;
		display: flex;
		flex-direction: column;
		gap: 0.2rem;
		cursor: grab;
	}
	.event-chip.unpublish {
		background: #fef3c7;
		border-color: #fcd34d;
	}
	.event-chip.halted {
		background: #fee2e2;
		border-color: #fca5a5;
	}
	.kind-pill {
		display: inline-block;
		font-size: 0.65rem;
		font-weight: 700;
		text-transform: uppercase;
		padding: 0.05rem 0.3rem;
		border-radius: 0.25rem;
		background: rgba(15, 23, 42, 0.1);
		width: fit-content;
	}
	.event-title {
		font-weight: 600;
		color: #0f172a;
		text-decoration: none;
		word-break: break-word;
	}
	.event-title:hover {
		text-decoration: underline;
	}
	.meta-tag {
		font-size: 0.65rem;
		color: #475569;
	}
	.event-meta {
		display: flex;
		gap: 0.35rem;
		flex-wrap: wrap;
		font-size: 0.7rem;
		color: #475569;
	}
	.reschedule-btn {
		align-self: flex-start;
		padding: 0.1rem 0.35rem;
		font-size: 0.7rem;
		border: 1px solid #94a3b8;
		border-radius: 0.25rem;
		background: #fff;
		cursor: pointer;
	}
	.agenda-list {
		display: flex;
		flex-direction: column;
		gap: 1rem;
	}
	.agenda-day h4 {
		margin: 0 0 0.35rem;
		font-size: 0.9rem;
		color: #334155;
	}
	.agenda-day ul {
		list-style: none;
		padding: 0;
		margin: 0;
		display: flex;
		flex-direction: column;
		gap: 0.35rem;
	}
	.agenda-item {
		display: flex;
		align-items: center;
		flex-wrap: wrap;
		gap: 0.5rem;
		padding: 0.5rem 0.75rem;
		border: 1px solid #e2e8f0;
		border-radius: 0.375rem;
		background: #fff;
		font-size: 0.85rem;
	}
	.empty-msg {
		color: #64748b;
		font-size: 0.9rem;
	}
</style>
