<script lang="ts">
	import { onMount } from 'svelte';
	import { downloadTicketPdfs, downloadTicketPng } from '$lib/capodanno-downloads';
	import {
		capodannoRequest,
		hasValidTicket,
		localTime,
		type Guest,
		type ImportRow
	} from '$lib/capodanno';

	let guests: Guest[] = $state([]);
	let query = $state('');
	let status = $state('all');
	let selected: number[] = $state([]);
	let name = $state('');
	let email = $state('');
	let editingGuestId = $state<number | null>(null);
	let editedEmail = $state('');
	let file: File | undefined = $state();
	let fileInput: HTMLInputElement | undefined = $state();
	let preview: ImportRow[] | null = $state(null);
	let busy = $state(true);
	let ready = $state(false);
	let error = $state('');
	let notice = $state('');
	let pdfProgress = $state('');

	const validTickets = $derived(guests.filter(hasValidTicket));
	const present = $derived(validTickets.filter((guest) => guest.checked_in_at).length);

	const visible = $derived(
		guests.filter((guest) => {
			const term = query.trim().toLocaleLowerCase('it-IT');
			const matches =
				!term ||
				guest.name.toLocaleLowerCase('it-IT').includes(term) ||
				(guest.email?.toLocaleLowerCase('it-IT').includes(term) ?? false);
			const state = guest.revoked_at
				? 'revoked'
				: hasValidTicket(guest) && guest.checked_in_at
					? 'present'
					: hasValidTicket(guest)
						? 'issued'
						: 'unissued';
			return matches && (status === 'all' || status === state);
		})
	);
	const visibleUnissued = $derived(
		visible.filter((guest) => !guest.issued_at).map((guest) => guest.id)
	);
	const allVisibleSelected = $derived(
		visibleUnissued.length > 0 && visibleUnissued.every((id) => selected.includes(id))
	);
	const importReady = $derived.by(
		() => (preview ?? []).filter((row) => row.status === 'ready').length
	);
	const importDuplicates = $derived.by(
		() => (preview ?? []).filter((row) => row.status === 'duplicate').length
	);
	const importInvalid = $derived.by(
		() => (preview ?? []).filter((row) => row.status === 'invalid').length
	);

	onMount(() => {
		void run(refresh);
	});

	async function run(action: () => Promise<void>) {
		error = '';
		notice = '';
		busy = true;
		try {
			await action();
		} catch (reason) {
			error = reason instanceof Error ? reason.message : 'Operazione non riuscita. Riprova.';
		} finally {
			busy = false;
		}
	}

	async function refresh() {
		const result = await capodannoRequest<{ guests: Guest[] }>('/guests');
		guests = result.guests;
		const selectable = new Set(guests.filter((guest) => !guest.issued_at).map((guest) => guest.id));
		selected = selected.filter((id) => selectable.has(id));
		ready = true;
	}

	async function addGuest() {
		await run(async () => {
			const result = await capodannoRequest<{ added: number }>('/guests', 'POST', { name, email });
			name = '';
			email = '';
			await refresh();
			notice = result.added ? 'Invitato aggiunto.' : 'Questo invitato è già in lista.';
		});
	}

	async function saveGuestEmail(guest: Guest) {
		await run(async () => {
			await capodannoRequest(`/guests/${guest.id}`, 'PATCH', { email: editedEmail });
			await refresh();
			editingGuestId = null;
			notice = `Email salvata per ${guest.name}.`;
		});
	}

	async function importGuests(confirm: boolean) {
		const uploaded = file;
		if (!uploaded) return;

		await run(async () => {
			const body = new FormData();
			body.append('csv', uploaded);
			if (confirm) {
				body.append('confirm', '1');
				const result = await capodannoRequest<{
					added: number;
					duplicates: number;
					invalid: number;
				}>('/guests/import', 'POST', body);
				preview = null;
				file = undefined;
				if (fileInput) fileInput.value = '';
				await refresh();
				notice = `Aggiunti: ${result.added} · Duplicati: ${result.duplicates} · Righe da correggere: ${result.invalid}`;
			} else {
				preview = (await capodannoRequest<{ rows: ImportRow[] }>('/guests/import', 'POST', body))
					.rows;
			}
		});
	}

	function toggleVisible() {
		if (allVisibleSelected) {
			selected = selected.filter((id) => !visibleUnissued.includes(id));
		} else {
			selected = [...new Set([...selected, ...visibleUnissued])];
		}
	}

	async function issue(ids: number[]) {
		await run(async () => {
			let issued = 0;
			for (let start = 0; start < ids.length; start += 1000) {
				issued += (
					await capodannoRequest<{ issued: number }>('/tickets', 'POST', {
						ids: ids.slice(start, start + 1000)
					})
				).issued;
			}
			await refresh();
			notice = issued === 1 ? 'Biglietto emesso.' : `Biglietti emessi: ${issued}`;
		});
	}

	async function downloadAll() {
		await run(async () => {
			await refresh();
			try {
				const total = await downloadTicketPdfs(guests, (done, count) => {
					pdfProgress = `Preparazione PDF ${done}/${count}`;
				});
				notice = total ? `Inviti nell’archivio: ${total}` : 'Nessun invito disponibile.';
			} finally {
				pdfProgress = '';
			}
		});
	}

	async function deleteGuest(guest: Guest) {
		const confirmation = `Eliminare ${guest.name} dall’elenco? L’eventuale biglietto non sarà più valido e l’ingresso verrà escluso dal conteggio dei presenti.`;
		if (!window.confirm(confirmation)) return;

		await run(async () => {
			await capodannoRequest(`/guests/${guest.id}`, 'DELETE');
			await refresh();
			notice = 'Invitato eliminato.';
		});
	}

	async function changeTicket(guest: Guest, action: 'revoke' | 'delete') {
		const code = guest.ticket_code;
		if (!code) return;

		const confirmText =
			action === 'revoke'
				? `Revocare il biglietto di ${guest.name}? Il QR sarà disattivato e l’eventuale presenza verrà esclusa dal conteggio.`
				: `Eliminare il biglietto di ${guest.name}? L’invitato resta in elenco e l’eventuale convalida resta nello storico.`;
		if (!window.confirm(confirmText)) return;

		await run(async () => {
			if (action === 'revoke') {
				await capodannoRequest('/tickets/revoke', 'POST', { code });
			} else {
				await capodannoRequest('/tickets', 'DELETE', { code });
			}

			await refresh();
			notice = action === 'revoke' ? 'Biglietto revocato.' : 'Biglietto eliminato.';
		});
	}
</script>

<svelte:head>
	<title>Biglietti di Capodanno</title>
	<meta name="robots" content="noindex" />
</svelte:head>

<header class="event-header">
	<div>
		<p class="date">31 dicembre 2026</p>
		<h1>Biglietti di Capodanno</h1>
	</div>
	{#if ready}
		<dl class="counts" aria-label="Riepilogo">
			<div>
				<dt>Invitati</dt>
				<dd>{guests.length}</dd>
			</div>
			<div>
				<dt>Biglietti emessi</dt>
				<dd>{guests.filter((guest) => guest.issued_at).length}</dd>
			</div>
			<div>
				<dt>Presenti</dt>
				<dd>{present}</dd>
			</div>
		</dl>
	{/if}
</header>

{#if error}<p class="feedback danger" role="alert">{error}</p>{/if}
{#if notice}<p class="feedback success" role="status">{notice}</p>{/if}

{#if ready}
	<div class="forms">
		<section class="panel">
			<h2>Aggiungi invitato</h2>
			<form
				class="fields"
				onsubmit={(event) => {
					event.preventDefault();
					void addGuest();
				}}
			>
				<label>Nome e cognome <input bind:value={name} maxlength="160" required /></label>
				<label>Email <input bind:value={email} type="email" maxlength="254" required /></label>
				<button class="primary" type="submit" disabled={busy}>Aggiungi</button>
			</form>
		</section>
		<section class="panel">
			<h2>Importa invitati</h2>
			<p>
				Carica un CSV con le colonne <code>nome</code> e <code>email</code>. Puoi includere anche
				<code>cognome</code>.
			</p>
			<form
				class="import-form"
				onsubmit={(event) => {
					event.preventDefault();
					void importGuests(false);
				}}
			>
				<label>
					File CSV
					<input
						type="file"
						accept=".csv,text/csv,text/plain"
						bind:this={fileInput}
						onchange={(event) => {
							file = event.currentTarget.files?.[0];
							preview = null;
						}}
						required
					/>
				</label>
				<button type="submit" disabled={!file || busy}>Anteprima</button>
			</form>
		</section>
	</div>

	{#if preview}
		<section class="panel import-preview" aria-label="Anteprima importazione">
			<div class="section-header">
				<div>
					<h2>Anteprima importazione</h2>
					<p>
						{importReady} da aggiungere · {importDuplicates} duplicati · {importInvalid} da correggere
					</p>
				</div>
				<button
					class="primary"
					type="button"
					disabled={!importReady || busy}
					onclick={() => importGuests(true)}>Importa {importReady} invitati</button
				>
			</div>
			<div class="preview-list">
				{#each preview as row (row.row)}
					<div>
						<span>Riga {row.row} · {row.name} {row.email}</span><strong
							>{row.status === 'ready'
								? 'Da aggiungere'
								: row.status === 'duplicate'
									? 'Duplicato'
									: (row.message ?? 'Controlla i dati')}</strong
						>
					</div>
				{:else}
					<p>Il file contiene solo l’intestazione.</p>
				{/each}
			</div>
		</section>
	{/if}

	<section class="panel" aria-labelledby="guest-heading">
		<div class="section-header">
			<h2 id="guest-heading">Invitati</h2>
			<div class="list-actions">
				<button type="button" disabled={busy} onclick={() => run(refresh)}>Aggiorna elenco</button>
				<button
					class="primary"
					type="button"
					disabled={busy || !validTickets.length}
					onclick={downloadAll}>Scarica tutti i PDF</button
				>
			</div>
		</div>
		{#if pdfProgress}<p role="status">{pdfProgress}</p>{/if}
		<div class="filters">
			<label>Cerca <input type="search" bind:value={query} placeholder="Nome o email" /></label>
			<label
				>Stato
				<select bind:value={status}>
					<option value="all">Tutti</option>
					<option value="unissued">Da emettere</option>
					<option value="issued">In attesa di ingresso</option>
					<option value="present">Presenti</option>
					<option value="revoked">Revocati</option>
				</select>
			</label>
		</div>
		{#if visibleUnissued.length || selected.length}
			<div class="batch">
				<label
					><input
						type="checkbox"
						checked={allVisibleSelected}
						disabled={!visibleUnissued.length || busy}
						onchange={toggleVisible}
					/> Seleziona i visibili da emettere</label
				>
				<button
					class="primary"
					type="button"
					onclick={() => issue(selected)}
					disabled={!selected.length || busy}>Emetti selezionati ({selected.length})</button
				>
			</div>
		{/if}
		<ul class="guest-list">
			{#each visible as guest (guest.id)}
				<li>
					<div class="guest-info">
						{#if !guest.issued_at}
							<input
								type="checkbox"
								checked={selected.includes(guest.id)}
								onchange={(event) => {
									selected = event.currentTarget.checked
										? [...selected, guest.id]
										: selected.filter((id) => id !== guest.id);
								}}
								aria-label={`Seleziona ${guest.name}`}
								disabled={busy}
							/>
						{/if}
						<div>
							<strong>{guest.name}</strong><span>{guest.email ?? 'Email da aggiungere'}</span>
						</div>
					</div>
					<div class="guest-state">
						{#if hasValidTicket(guest) && guest.checked_in_at}
							<strong class="present">Presente</strong>
							<span
								>Ingresso {localTime(guest.checked_in_at)}{guest.validator
									? ` · ${guest.validator.name}`
									: ''}</span
							>
						{:else if guest.issued_at && !guest.revoked_at}
							<strong>In attesa di ingresso</strong>
						{:else if !guest.issued_at}
							<strong>Da emettere</strong>
						{/if}
						{#if guest.revoked_at}
							<strong class="revoked">Biglietto revocato</strong>
							<span>Revoca {localTime(guest.revoked_at)}</span>
						{/if}
						{#if guest.issued_at}
							<span
								>Emissione {localTime(guest.issued_at)}{guest.issuer
									? ` · ${guest.issuer.name}`
									: ''}</span
							>
						{/if}
					</div>
					<div class="guest-actions">
						{#if guest.ticket_code}
							{#if !guest.revoked_at}
								<button
									type="button"
									disabled={busy}
									onclick={() => run(() => downloadTicketPng(guest))}>Scarica biglietto</button
								>
								<button type="button" disabled={busy} onclick={() => changeTicket(guest, 'revoke')}
									>Revoca biglietto</button
								>
							{/if}
							<button
								class="destructive-action"
								type="button"
								disabled={busy}
								onclick={() => changeTicket(guest, 'delete')}>Elimina biglietto</button
							>
						{:else}
							<button type="button" disabled={busy} onclick={() => issue([guest.id])}
								>Emetti biglietto</button
							>
						{/if}
						<button
							type="button"
							disabled={busy}
							aria-label={`${guest.email ? 'Modifica' : 'Aggiungi'} email per ${guest.name}`}
							onclick={() => {
								editingGuestId = guest.id;
								editedEmail = guest.email ?? '';
							}}>{guest.email ? 'Modifica email' : 'Aggiungi email'}</button
						>
						<button
							class="destructive-action"
							type="button"
							aria-label={`Elimina invitato ${guest.name}`}
							disabled={busy}
							onclick={() => deleteGuest(guest)}>Elimina invitato</button
						>
					</div>
					{#if editingGuestId === guest.id}
						<form
							class="fields edit-email"
							onsubmit={(event) => {
								event.preventDefault();
								void saveGuestEmail(guest);
							}}
						>
							<label>
								Email per {guest.name}
								<input bind:value={editedEmail} type="email" maxlength="254" required />
							</label>
							<button class="primary" type="submit" disabled={busy}>Salva email</button>
							<button type="button" disabled={busy} onclick={() => (editingGuestId = null)}
								>Annulla</button
							>
						</form>
					{/if}
				</li>
			{:else}
				<li class="empty">
					{guests.length ? 'Nessun invitato corrisponde alla ricerca.' : 'La lista è vuota.'}
				</li>
			{/each}
		</ul>
	</section>
{:else if busy}
	<p class="feedback" role="status">Caricamento invitati…</p>
{:else}
	<button type="button" onclick={() => run(refresh)}>Riprova</button>
{/if}

<style>
	.event-header {
		display: flex;
		justify-content: space-between;
		gap: 1.5rem;
		align-items: end;
		padding: 1.1rem 0 1.8rem;
	}
	.date {
		margin: 0 0 0.45rem;
		color: var(--muted);
		font-weight: 650;
	}
	h1 {
		margin: 0;
		font-size: clamp(2.1rem, 5vw, 3.5rem);
		letter-spacing: -0.05em;
		line-height: 1;
	}
	h2 {
		margin: 0;
		font-size: 1.23rem;
		letter-spacing: -0.02em;
	}
	p {
		margin: 0.5rem 0 0;
		color: var(--muted);
	}
	.counts {
		display: flex;
		gap: clamp(0.9rem, 3vw, 2rem);
		margin: 0;
	}
	.counts div {
		display: flex;
		flex-direction: column-reverse;
		gap: 0.15rem;
	}
	.counts dt {
		font-size: 0.82rem;
		color: var(--muted);
		white-space: nowrap;
	}
	.counts dd {
		margin: 0;
		font-size: 1.65rem;
		font-weight: 750;
		line-height: 1;
	}
	.forms {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: 1rem;
		margin-bottom: 1rem;
	}
	.panel {
		padding: clamp(0.9rem, 2.5vw, 1.3rem);
		background: white;
		border: 1px solid var(--line);
		border-radius: 1rem;
		min-width: 0;
	}
	form,
	.section-header,
	.filters,
	.batch {
		display: flex;
		align-items: end;
		flex-wrap: wrap;
		gap: 0.65rem;
	}
	form {
		margin-top: 0.8rem;
	}
	.fields label,
	.import-form label {
		flex: 1 1 8rem;
		min-width: 0;
	}
	.section-header {
		justify-content: space-between;
		align-items: center;
	}
	.filters {
		margin: 1rem 0;
	}
	.filters label:first-child {
		flex: 1 1 13rem;
	}
	label {
		display: grid;
		gap: 0.25rem;
		font-size: 0.86rem;
		font-weight: 650;
	}
	input:not([type='checkbox']),
	select {
		width: 100%;
		min-width: 0;
		min-height: 2.7rem;
		border: 1px solid var(--line);
		border-radius: 0.55rem;
		background: white;
		padding: 0.45rem 0.65rem;
		font: inherit;
	}
	input[type='file'] {
		font-weight: 400;
	}
	input[type='checkbox'] {
		width: 1.15rem;
		height: 1.15rem;
		flex-shrink: 0;
		margin: 0;
		accent-color: #176450;
	}
	button {
		min-height: 2.7rem;
		border: 1px solid var(--line);
		border-radius: 0.55rem;
		background: white;
		color: var(--fg);
		padding: 0.45rem 0.75rem;
		font: inherit;
		font-size: 0.88rem;
		font-weight: 700;
		cursor: pointer;
	}
	button.primary {
		background: #176450;
		color: white;
		border-color: #176450;
	}
	button:disabled {
		opacity: 0.55;
		cursor: default;
	}
	.batch {
		justify-content: space-between;
		align-items: center;
		padding-bottom: 0.6rem;
	}
	.batch label {
		display: flex;
		align-items: center;
		gap: 0.5rem;
	}
	.guest-list {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.guest-list li {
		display: grid;
		grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr) auto;
		gap: 0.9rem;
		align-items: center;
		border-top: 1px solid var(--line);
		padding: 0.76rem 0;
	}
	.edit-email {
		grid-column: 1 / -1;
		margin: 0;
	}
	.guest-info {
		display: flex;
		gap: 0.65rem;
		align-items: center;
		overflow-wrap: anywhere;
	}
	.guest-info span,
	.guest-state span {
		display: block;
		font-size: 0.84rem;
		color: var(--muted);
		margin-top: 0.15rem;
	}
	.guest-state strong {
		font-size: 0.88rem;
	}
	.list-actions,
	.guest-actions {
		display: flex;
		flex-wrap: wrap;
		justify-content: flex-end;
		gap: 0.4rem;
	}
	.guest-actions {
		max-width: 20rem;
	}
	.destructive-action,
	.revoked {
		color: #8d2923;
	}
	.revoked {
		display: block;
	}
	.present {
		color: #176450;
	}
	.guest-list .empty {
		display: block;
		color: var(--muted);
	}
	.feedback {
		border: 1px solid var(--line);
		border-radius: 0.55rem;
		padding: 0.65rem 0.8rem;
		margin: 0 0 0.95rem;
	}
	.danger {
		background: #fff3f1;
		color: #8d2923;
	}
	.success {
		background: #eaf5ee;
		color: #176450;
	}
	.import-preview {
		margin-bottom: 1rem;
	}
	.preview-list {
		display: grid;
		gap: 0.5rem;
		max-height: 16rem;
		overflow: auto;
		margin-top: 0.9rem;
		font-size: 0.9rem;
	}
	.preview-list div {
		display: flex;
		flex-wrap: wrap;
		justify-content: space-between;
		column-gap: 1rem;
		padding: 0.3rem 0;
		border-top: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	@media (max-width: 720px) {
		.event-header {
			flex-direction: column;
			align-items: start;
		}
		.forms {
			grid-template-columns: 1fr;
		}
		.guest-list li {
			grid-template-columns: minmax(0, 1fr) auto;
			gap: 0.45rem 0.55rem;
		}
		.guest-actions {
			grid-column: 1 / -1;
			justify-content: flex-start;
			max-width: none;
		}
		.guest-state {
			grid-column: 1;
		}
	}
</style>
