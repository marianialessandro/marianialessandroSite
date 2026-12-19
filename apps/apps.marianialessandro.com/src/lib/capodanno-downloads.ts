import { hasValidTicket, ticketPath, type Guest } from '$lib/capodanno';

async function drawTicket(name: string, code: string): Promise<HTMLCanvasElement> {
	const { toCanvas } = await import('qrcode');
	const url = new URL(ticketPath, window.location.origin);
	url.hash = code;

	const qr = document.createElement('canvas');
	await toCanvas(qr, url.href, { width: 440, margin: 4, errorCorrectionLevel: 'M' });
	const canvas = document.createElement('canvas');
	canvas.width = 520;
	canvas.height = 650;

	const context = canvas.getContext('2d');
	if (!context) throw new Error('Impossibile creare l’immagine.');
	context.fillStyle = '#fff';
	context.fillRect(0, 0, canvas.width, canvas.height);
	context.fillStyle = '#171916';
	context.textAlign = 'center';
	context.font = 'bold 36px system-ui, sans-serif';
	context.fillText('Capodanno', 260, 74);
	context.font = '22px system-ui, sans-serif';
	context.fillText('31 dicembre 2026', 260, 111);
	context.drawImage(qr, 40, 130);
	context.font = 'bold 25px system-ui, sans-serif';
	context.fillText(name, 260, 604, 456);

	return canvas;
}

function download(href: string, filename: string): void {
	const link = document.createElement('a');
	link.href = href;
	link.download = filename;
	link.click();
}

export async function downloadTicketPng(guest: Guest): Promise<void> {
	if (!hasValidTicket(guest)) return;
	const canvas = await drawTicket(guest.name, guest.ticket_code);
	download(
		canvas.toDataURL('image/png'),
		`Capodanno - ${guest.name.replace(/[^\p{L}\p{N} -]/gu, '_')}.png`
	);
}

const surnamePrefixes = new Set([
	'd',
	'da',
	'dal',
	'dalla',
	'de',
	'degli',
	'dei',
	'del',
	'della',
	'delle',
	'di',
	'du',
	'la',
	'le',
	'lo',
	'san',
	'van',
	'von'
]);

function filenameStem(guest: Guest): string {
	const name = guest.name.trim().normalize('NFC').toLocaleLowerCase('it-IT');
	const surname = guest.surname?.trim().normalize('NFC').toLocaleLowerCase('it-IT');
	let orderedName = name;

	if (surname && name.endsWith(` ${surname}`)) {
		orderedName = `${surname} ${name.slice(0, -surname.length).trim()}`;
	} else if (!surname) {
		const words = name.split(/\s+/);
		let boundary = words.length - 1;
		while (boundary > 1 && surnamePrefixes.has(words[boundary - 1])) boundary--;
		orderedName = [...words.slice(boundary), ...words.slice(0, boundary)].join(' ');
	}

	const safeName = orderedName
		.replace(/['’]/gu, '')
		.replace(/[^\p{L}\p{M}\p{N}-]+/gu, '_')
		.replace(/^_+|_+$/g, '');
	return Array.from(safeName).slice(0, 56).join('') || `invito_${guest.id}`;
}

export async function downloadTicketPdfs(
	guests: Guest[],
	onProgress: (done: number, total: number) => void
): Promise<number> {
	const tickets = guests.filter(hasValidTicket);
	if (!tickets.length) return 0;

	const [{ PDFDocument }, { zipSync }] = await Promise.all([import('pdf-lib'), import('fflate')]);
	const files: Record<string, Uint8Array> = Object.create(null);

	onProgress(0, tickets.length);
	for (const [index, guest] of tickets.entries()) {
		const canvas = await drawTicket(guest.name, guest.ticket_code);
		const pdf = await PDFDocument.create();
		const image = await pdf.embedPng(canvas.toDataURL('image/png'));
		const width = 420;
		const height = (width * canvas.height) / canvas.width;
		const page = pdf.addPage([width, height]);
		page.drawImage(image, { x: 0, y: 0, width, height });

		const stem = filenameStem(guest);
		let filename = `${stem}.pdf`;
		for (let suffix = 2; filename in files; suffix++) filename = `${stem}_${suffix}.pdf`;
		files[filename] = await pdf.save();

		onProgress(index + 1, tickets.length);
		await new Promise<void>((resolve) => setTimeout(resolve, 0));
	}

	const archive = new Uint8Array(zipSync(files, { level: 0 }));
	const url = URL.createObjectURL(new Blob([archive], { type: 'application/zip' }));
	download(url, 'Inviti_Capodanno.zip');
	setTimeout(() => URL.revokeObjectURL(url), 60_000);

	return tickets.length;
}
