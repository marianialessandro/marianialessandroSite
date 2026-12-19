<script lang="ts">
	import { onMount } from 'svelte';
	import { fetchMe } from '$lib/auth';

	let allowed = $state(false);
	onMount(async () => {
		allowed = Boolean((await fetchMe().catch(() => null))?.can_access_capodanno);
	});
</script>

<svelte:head>
	<title>Area protetta — Apps</title>
</svelte:head>

<section class="protected-home">
	<p class="eyebrow">Area privata</p>
	<h1>Applicazioni protette</h1>
	{#if allowed}
		<a class="app-entry" href="/protected/capodanno/">Biglietti di Capodanno</a>
	{/if}
</section>

<style>
	.protected-home {
		padding: clamp(2.5rem, 7vw, 5rem) 0;
	}

	.eyebrow {
		margin: 0 0 0.8rem;
		color: var(--accent);
		font-family: var(--font-mono);
		font-size: 0.78rem;
		font-weight: 700;
		letter-spacing: 0.13em;
		text-transform: uppercase;
	}

	h1 {
		margin: 0;
		font-size: clamp(2.5rem, 7vw, 5rem);
		letter-spacing: -0.055em;
		line-height: 0.98;
	}

	.app-entry {
		display: inline-block;
		margin-top: 1.5rem;
		padding: 0.8rem 1.1rem;
		border: 1px solid var(--line);
		border-radius: 0.75rem;
		background: white;
		color: var(--fg);
		font-weight: 700;
	}
</style>
