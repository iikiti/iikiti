<script lang="ts">
	import { type Snippet, tick } from 'svelte';
	import { onMount } from 'svelte';

	let {
		anchor,
		open = true,
		placement = 'bottom',
		flip = true,
		closeOnOutside = true,
		closeOnEsc = true,
		// Render into document.body. Needed when the anchor sits inside an
		// ancestor with transform/backdrop-filter (a containing block that would
		// otherwise position and clip the fixed popover).
		portal = false,
		onclose,
		children,
	}: {
		anchor: HTMLElement | null;
		open?: boolean;
		placement?: 'top' | 'bottom' | 'left' | 'right';
		flip?: boolean;
		closeOnOutside?: boolean;
		closeOnEsc?: boolean;
		portal?: boolean;
		onclose?: () => void;
		children: Snippet;
	} = $props();

	/** Attach the (already positioned) popover node to a portal target. */
	function portalTo(node: HTMLElement, target?: HTMLElement | null) {
		if (target) target.appendChild(node);
		return {
			destroy() {
				node.remove();
			},
		};
	}

	let self = $state<HTMLElement | null>(null);
	let active = $state(false);
	// Svelte 5 dropped object support for the `style` attribute — position via
	// `style:` directives (see the template).
	let style = $state<{ top?: string; left?: string }>({});

	$effect(() => {
		active = open;
	});

	function position() {
		tick().then(() => {
			if (!anchor || !active) {
				style = {};
				return;
			}
			const rect = anchor.getBoundingClientRect();
			const box = self?.getBoundingClientRect() ?? { height: 0, width: 0 };
			const offset = 8;
			let top = 0;
			let left = 0;

			switch (placement) {
				case 'top':
					top = rect.top - box.height - offset;
					left = rect.left + (rect.width - box.width) / 2;
					break;
				case 'left':
					top = rect.top + (rect.height - box.height) / 2;
					left = rect.left - box.width - offset;
					break;
				case 'right':
					top = rect.top + (rect.height - box.height) / 2;
					left = rect.right + offset;
					break;
				default:
					top = rect.bottom + offset;
					left = rect.left + (rect.width - box.width) / 2;
			}

			if (flip) {
				const vh = window.innerHeight;
				const vw = window.innerWidth;
				if (top < 20 && placement === 'top') {
					top = rect.bottom + offset;
				}
				if (top + box.height > vh && placement === 'bottom') {
					top = rect.top - box.height - offset;
				}
				if (left < 10) left = 10;
				if (left + box.width > vw) left = vw - box.width - 10;
				// Clamp vertical position so flipping tall elements (e.g. editor.canvas) never hides above viewport.
				if (top < 10) top = 10;
				if (top + box.height > vh - 10) top = Math.max(10, vh - box.height - 10);
			}

			style = { top: `${Math.round(top)}px`, left: `${Math.round(left)}px` };
		});
	}

	$effect(() => {
		// Track both `active` and `anchor` so the popover repositions when the
		// anchored element changes (e.g. selecting a different block) even
		// though the popover itself stays open.
		const isActive = active;
		const currentAnchor = anchor;
		if (isActive && currentAnchor) {
			position();
		}
	});

	function outside(ev: MouseEvent) {
		if (!closeOnOutside || !self) return;
		const path = ev.composedPath?.() ?? [];
		if (!path.includes(self) && (!anchor || !path.includes(anchor))) {
			close();
		}
	}

	function close() {
		active = false;
		onclose?.();
	}

	onMount(() => {
		const cleanups: Array<() => void> = [];
		if (closeOnOutside) {
			window.addEventListener('click', outside, true);
			cleanups.push(() => window.removeEventListener('click', outside, true));
		}
		if (closeOnEsc) {
			const key = (e: KeyboardEvent) => {
				if (e.key === 'Escape' && active) {
					close();
					anchor?.focus();
				}
			};
			window.addEventListener('keydown', key);
			cleanups.push(() => window.removeEventListener('keydown', key));
		}
		return () => cleanups.forEach((fn) => fn());
	});
</script>

{#if active}
<div
	bind:this={self}
	use:portalTo={portal ? document.body : null}
	class="iikiti-popover"
	style:top={style.top}
	style:left={style.left}
>
	{@render children()}
</div>
{/if}
