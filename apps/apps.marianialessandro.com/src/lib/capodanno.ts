import { authedFetch } from '$lib/auth';

export type Guest = {
	id: number;
	name: string;
	surname: string | null;
	email: string | null;
	ticket_code: string | null;
	issued_at: string | null;
	revoked_at: string | null;
	checked_in_at: string | null;
	issuer: { name: string } | null;
	validator: { name: string } | null;
};

export function hasValidTicket(guest: Guest): guest is Guest & { ticket_code: string } {
	return Boolean(guest.ticket_code) && !guest.revoked_at;
}

export type ImportRow = {
	row: number;
	name: string;
	email: string;
	status: 'ready' | 'duplicate' | 'invalid';
	message?: string;
};

export type Ticket = {
	name: string;
	checked_in_at: string | null;
	validator: string | null;
	checked_in_now: boolean;
	revoked_at: string | null;
};

export const ticketPath = '/protected/capodanno/verifica/';

export async function capodannoRequest<T>(path: string, method = 'GET', body?: object): Promise<T> {
	const response = await authedFetch(`/capodanno${path}`, {
		method,
		body: body instanceof FormData || body === undefined ? body : JSON.stringify(body)
	});
	const payload = await response.json().catch(() => null);

	if (!response.ok) {
		const messages = payload?.errors ? Object.values(payload.errors).flat().join(' ') : '';
		const forbidden = 'Questo account non ha accesso ai biglietti di Capodanno.';
		throw new Error(
			response.status === 403
				? forbidden
				: messages || payload?.message || 'Operazione non riuscita.'
		);
	}

	return payload as T;
}

const time = new Intl.DateTimeFormat('it-IT', {
	timeZone: 'Europe/Rome',
	dateStyle: 'short',
	timeStyle: 'short'
});

export function localTime(timestamp: string): string {
	return time.format(new Date(timestamp));
}
