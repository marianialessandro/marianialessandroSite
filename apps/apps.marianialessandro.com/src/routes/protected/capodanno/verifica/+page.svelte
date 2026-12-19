<script lang="ts">
	import { onMount } from 'svelte';
	import { capodannoRequest, localTime, type Ticket } from '$lib/capodanno';

	let code = $state('');
	let requestId = 0;
	let ticket: Ticket | null = $state(null);
	let error = $state('');
	let busy = $state(true);

	onMount(loadTicket);

	function loadTicket() {
		code = window.location.hash.slice(1);
		ticket = null;
		void verify(false);
	}

	async function verify(confirm: boolean) {
		const pending = ++requestId;
		busy = true;
		error = '';
		try {
			if (!/^[a-zA-Z0-9]{40}$/.test(code))
				throw new Error('Codice biglietto non valido. Scansiona il QR del biglietto.');
			const result = confirm
				? await capodannoRequest<Ticket>('/ticket', 'POST', { code })
				: await capodannoRequest<Ticket>(`/ticket?code=${encodeURIComponent(code)}`);
			if (pending === requestId) ticket = result;
		} catch (cause) {
			if (pending === requestId) {
				ticket = null;
				error = cause instanceof Error ? cause.message : 'Connessione non disponibile. Riprova.';
			}
		} finally {
			if (pending === requestId) busy = false;
		}
	}
</script>

<svelte:head>
	<title>Convalida biglietto · Capodanno</title>
	<meta name="robots" content="noindex" />
	<meta name="referrer" content="no-referrer" />
</svelte:head>

<svelte:window onhashchange={loadTicket} />

<section class="ticket-panel" aria-live="polite">
	<p class="eyebrow">Ingresso · Capodanno</p>
	{#if ticket}
		<h1>{ticket.name}</h1>
		{#if ticket.revoked_at}
			<p class="rejection">Biglietto revocato</p>
			<p>{localTime(ticket.revoked_at)}</p>
		{:else if ticket.checked_in_at}
			<p class="confirmation">
				{ticket.checked_in_now ? 'Ingresso confermato' : 'Già convalidato'}
			</p>
			<p>{localTime(ticket.checked_in_at)}{ticket.validator ? ` · ${ticket.validator}` : ''}</p>
		{:else}
			<p>Biglietto in attesa di convalida</p>
			<button type="button" disabled={busy} onclick={() => verify(true)}
				>{busy ? 'Convalida in corso…' : 'Conferma ingresso'}</button
			>
		{/if}
	{:else}
		<h1>Convalida biglietto</h1>
		{#if busy}<p>Verifica in corso…</p>{/if}
	{/if}
	{#if error}
		<p class="error" role="alert">{error}</p>
		{#if !ticket && /^[a-zA-Z0-9]{40}$/.test(code)}
			<button type="button" disabled={busy} onclick={() => verify(false)}>Riprova</button>
		{/if}
	{/if}
	<a href="/protected/capodanno/">Torna agli invitati</a>
</section>

<style>
	.ticket-panel {
		display: grid;
		gap: 0.85rem;
		width: min(100%, 33rem);
		margin: 2.5rem auto;
		padding: clamp(1.2rem, 5vw, 2.2rem);
		border: 1px solid var(--line);
		border-radius: 1.25rem;
		background: white;
	}
	.eyebrow {
		color: var(--muted);
		font-weight: 700;
	}
	h1 {
		margin: 0;
		font-size: clamp(1.9rem, 7vw, 3rem);
		line-height: 1.05;
		letter-spacing: -0.04em;
		overflow-wrap: anywhere;
	}
	p {
		margin: 0;
	}
	.confirmation {
		border-radius: 0.65rem;
		padding: 0.7rem;
		background: #eaf5ee;
		color: #176450;
		font-weight: 750;
	}
	.rejection {
		border-radius: 0.65rem;
		padding: 0.7rem;
		background: #fff3f1;
		color: #8d2923;
		font-weight: 750;
	}
	.error {
		color: #8d2923;
	}
	button {
		min-height: 3.5rem;
		border: 0;
		border-radius: 0.65rem;
		background: #176450;
		color: white;
		font: inherit;
		font-weight: 750;
		cursor: pointer;
	}
	button:disabled {
		opacity: 0.55;
		cursor: default;
	}
	a {
		justify-self: start;
		margin-top: 0.45rem;
		color: var(--muted);
		font-weight: 650;
	}
</style>
