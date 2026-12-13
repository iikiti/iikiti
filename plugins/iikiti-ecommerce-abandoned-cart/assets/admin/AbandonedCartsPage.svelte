<script lang="ts">
	export let sequences: Array<{ stepNumber: number; delayMinutes: number; enabled: boolean }> = [];
</script>

<section class="iikiti-admin-abandoned-carts">
	<h1>Abandoned Cart Recovery</h1>
	<p>Configure consent-gated reminder sequences and monitor recovered carts.</p>
	<ul>
		{#each sequences as step}
			<li>Step {step.stepNumber}: +{step.delayMinutes}m ({step.enabled ? 'Enabled' : 'Disabled'})</li>
		{/each}
	</ul>
</section>
