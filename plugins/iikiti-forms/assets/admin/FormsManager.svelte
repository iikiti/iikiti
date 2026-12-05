<script lang="ts">
	let activeTab = $state<'inbox' | 'forms'>('inbox');
</script>

<section class="iikiti-forms-admin" aria-label="Forms and Submissions Inbox">
	<header class="iikiti-forms-admin__header">
		<h1>Forms &amp; Submissions Inbox</h1>
		<nav aria-label="Forms sections">
			<button type="button" aria-pressed={activeTab === 'inbox'} onclick={() => (activeTab = 'inbox')}>Inbox</button>
			<button type="button" aria-pressed={activeTab === 'forms'} onclick={() => (activeTab = 'forms')}>Forms Manager</button>
		</nav>
	</header>
	<p>{activeTab === 'inbox' ? 'Submissions inbox ready.' : 'Schema-only form builder ready.'}</p>
</section>
