import { hasValidTicket, ticketPath, type Guest } from '$lib/capodanno';

const pointsPerMillimetre = 72 / 25.4;
const invitationWidth = 147 * pointsPerMillimetre;
const invitationHeight = 210 * pointsPerMillimetre;
const printDpi = 300;
const nameMaxWidth = 246;

type IssuedGuest = Guest & { ticket_code: string };

function download(blob: Blob, filename: string): void {
	const url = URL.createObjectURL(blob);
	const link = document.createElement('a');
	link.href = url;
	link.download = filename;
	link.click();
	setTimeout(() => URL.revokeObjectURL(url), 60_000);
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

function splitGuestName(guest: Guest): { name: string; surname: string } {
	const fullName = guest.name.trim().normalize('NFC');
	const surname = guest.surname?.trim().normalize('NFC');
	if (
		surname &&
		fullName.toLocaleLowerCase('it-IT').endsWith(` ${surname.toLocaleLowerCase('it-IT')}`)
	) {
		return { name: fullName.slice(0, -surname.length).trimEnd(), surname };
	}

	const words = fullName.split(/\s+/);
	if (words.length < 2) return { name: fullName, surname: '' };
	let boundary = words.length - 1;
	while (boundary > 1 && surnamePrefixes.has(words[boundary - 1].toLocaleLowerCase('it-IT')))
		boundary--;
	return { name: words.slice(0, boundary).join(' '), surname: words.slice(boundary).join(' ') };
}

function filenameStem(guest: Guest): string {
	const { name, surname } = splitGuestName(guest);
	const orderedName = `${surname} ${name}`.trim().toLocaleLowerCase('it-IT');

	const safeName = orderedName
		.replace(/['’]/gu, '')
		.replace(/[^\p{L}\p{M}\p{N}-]+/gu, '_')
		.replace(/^_+|_+$/g, '');
	return Array.from(safeName).slice(0, 56).join('') || `invito_${guest.id}`;
}

function fillName(field: SVGTextElement, value: string, context: CanvasRenderingContext2D): void {
	const size = Number(field.getAttribute('font-size'));
	const family = field.getAttribute('font-family');
	context.font = `${size}px ${family}`;
	const width = context.measureText(value).width;
	field.textContent = value;
	if (width > nameMaxWidth) field.setAttribute('font-size', String((size * nameMaxWidth) / width));
}

async function createInvitationRenderer() {
	const [{ PDFDocument }, { toDataURL }, { default: html }] = await Promise.all([
		import('pdf-lib'),
		import('qrcode'),
		import('$lib/templates/invito-capodanno.html?raw')
	]);
	const template = new DOMParser()
		.parseFromString(html, 'text/html')
		.querySelector<SVGSVGElement>('svg.invito');
	const canvas = document.createElement('canvas');
	canvas.width = Math.round((invitationWidth * printDpi) / 72);
	canvas.height = Math.round((invitationHeight * printDpi) / 72);
	const context = canvas.getContext('2d', { alpha: false });
	if (!template || !context) throw new Error('Impossibile preparare il layout dell’invito.');

	return async (guest: IssuedGuest): Promise<Uint8Array<ArrayBuffer>> => {
		const svg = template.cloneNode(true) as SVGSVGElement;
		const firstName = svg.querySelector<SVGTextElement>('#nome');
		const lastName = svg.querySelector<SVGTextElement>('#cognome');
		const qr = svg.querySelector<SVGImageElement>('#qr-code');
		if (!firstName || !lastName || !qr) throw new Error('Il layout dell’invito è incompleto.');

		const { name, surname } = splitGuestName(guest);
		fillName(firstName, name, context);
		fillName(lastName, surname, context);
		const ticket = new URL(ticketPath, window.location.origin);
		ticket.hash = guest.ticket_code;
		const qrImage = await toDataURL(ticket.href, {
			scale: 12,
			margin: 4,
			errorCorrectionLevel: 'M'
		});
		qr.setAttribute('href', qrImage);
		svg.setAttribute('width', String(canvas.width));
		svg.setAttribute('height', String(canvas.height));

		const source = new XMLSerializer().serializeToString(svg);
		const url = URL.createObjectURL(new Blob([source], { type: 'image/svg+xml;charset=utf-8' }));
		try {
			const image = new Image();
			image.src = url;
			await image.decode();
			context.fillStyle = '#fff';
			context.fillRect(0, 0, canvas.width, canvas.height);
			context.drawImage(image, 0, 0);
		} finally {
			URL.revokeObjectURL(url);
		}

		const pdf = await PDFDocument.create();
		const image = await pdf.embedJpg(canvas.toDataURL('image/jpeg', 0.94));
		const page = pdf.addPage([invitationWidth, invitationHeight]);
		page.drawImage(image, { x: 0, y: 0, width: invitationWidth, height: invitationHeight });
		return new Uint8Array(await pdf.save());
	};
}

export async function downloadTicketPdf(guest: Guest): Promise<void> {
	if (!hasValidTicket(guest)) return;
	const render = await createInvitationRenderer();
	const pdf = await render(guest);
	download(new Blob([pdf], { type: 'application/pdf' }), `${filenameStem(guest)}.pdf`);
}

export async function downloadTicketPdfs(
	guests: Guest[],
	onProgress: (done: number, total: number) => void
): Promise<number> {
	const tickets = guests.filter(hasValidTicket);
	if (!tickets.length) return 0;

	const [render, { zipSync }] = await Promise.all([createInvitationRenderer(), import('fflate')]);
	const files: Record<string, Uint8Array> = Object.create(null);

	onProgress(0, tickets.length);
	for (const [index, guest] of tickets.entries()) {
		const stem = filenameStem(guest);
		let filename = `${stem}.pdf`;
		for (let suffix = 2; filename in files; suffix++) filename = `${stem}_${suffix}.pdf`;
		files[filename] = await render(guest);

		onProgress(index + 1, tickets.length);
		await new Promise<void>((resolve) => setTimeout(resolve, 0));
	}

	const archive = new Uint8Array(zipSync(files, { level: 0 }));
	download(new Blob([archive], { type: 'application/zip' }), 'Inviti_Capodanno.zip');

	return tickets.length;
}
