<script lang="ts">
	let tab = $state<'feeds' | 'podcasts'>('feeds');
</script>

<section class="iikiti-feeds-admin">
	<h1>RSS &amp; Podcast Feeds</h1>
	<nav role="tablist">
		<button type="button" role="tab" aria-selected={tab === 'feeds'} onclick={() => (tab = 'feeds')}>RSS / Atom Feeds</button>
		<button type="button" role="tab" aria-selected={tab === 'podcasts'} onclick={() => (tab = 'podcasts')}>Podcast Shows</button>
	</nav>
	{#if tab === 'feeds'}
		<p>Default site feeds are available at <code>/feed.xml</code> (RSS 2.0) and <code>/atom.xml</code> (Atom 1.0). Custom feeds are served under <code>/feeds/&#123;slug&#125;.xml</code>.</p>
	{:else}
		<p>Podcast shows are served under <code>/podcasts/&#123;slug&#125;.xml</code> with Apple Podcasts (<code>itunes:*</code>) and Podcasting 2.0 (<code>podcast:*</code>) tags.</p>
	{/if}
</section>
