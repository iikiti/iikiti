<script lang="ts">
	export let reviews: Array<{ id: number; rating: number; verifiedBuyer: boolean; title?: string }> = [];
</script>

<section class="iikiti-admin-reviews">
	<h1>Product Reviews &amp; Ratings</h1>
	<p>Moderate verified-buyer product reviews and rebuild AggregateRating summaries.</p>
	<ul>
		{#each reviews as review}
			<li>{review.rating}/5 {review.verifiedBuyer ? '[Verified]' : ''} {review.title ?? ''}</li>
		{/each}
	</ul>
</section>
