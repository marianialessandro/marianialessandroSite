# marianialessandro Monorepo

This repository is an `npm` workspace monorepo for the public site, related SvelteKit apps, a Laravel API, and shared frontend code.

## Structure

```text
.
├── apps
│   ├── api.marianialessandro.com
│   ├── apps.marianialessandro.com
│   ├── blog.marianialessandro.com
│   ├── files.marianialessandro.com
│   └── marianialessandro.com
├── packages
│   └── shared
├── docker-compose.yml
├── package.json
└── package-lock.json
```

- `apps/marianialessandro.com`: the main SvelteKit personal website.
- `apps/apps.marianialessandro.com`: the SvelteKit applications portal.
- `apps/files.marianialessandro.com`: the SvelteKit files subdomain.
- `apps/blog.marianialessandro.com`: the original SvelteKit blog and shared design source; the WordPress blog uses the dynamic PHP frontend in `services/blog-wordpress`.
- `apps/api.marianialessandro.com`: the Laravel API service — JSON endpoints only, no frontend/UI.
- `packages/shared`: shared Svelte components, shared assets, and the global stylesheet.

## Setup

Install workspace dependencies from the repository root:

```bash
npm install
```

The Laravel API also needs Composer dependencies inside its app directory:

```bash
composer install --working-dir apps/api.marianialessandro.com
```

## Development

Run the SvelteKit development servers for the main site, files app, and blog:

```bash
npm run dev
```

Run individual frontend apps:

```bash
npm run dev:site
npm run dev:files
npm run dev:blog
npm run dev:apps
```

Run the Laravel API locally:

```bash
npm run dev:api
```

Run the Laravel API with MySQL through Docker:

```bash
docker compose up -d --build
curl http://localhost:8000/api/health
```

Stop the Docker services:

```bash
docker compose down
```

## Build And Check

Build all workspace projects:

```bash
npm run build
```

Build individual projects:

```bash
npm run build:site
npm run build:files
npm run build:blog
npm run build:apps
```

The API is a JSON-only Laravel application and has no frontend build step.

Run workspace checks:

```bash
npm run check
```

Run Laravel API tests:

```bash
npm run test:api
```

## Shared Package Usage

The shared workspace package is `@marianialessandro/shared`.

```ts
import { Footer, Header, TableOfContents } from '@marianialessandro/shared';
import '@marianialessandro/shared/styles.css';
```

Assets can be imported through the shared package exports:

```ts
import githubIcon from '@marianialessandro/shared/images/github.svg';
```

## Deployment

- `CD - Deploy marianialessandro.com` publishes `apps/marianialessandro.com/build/` to `public_html/`.
- `CD - Deploy files.marianialessandro.com` publishes `apps/files.marianialessandro.com/build/` to `files.marianialessandro.com/`.
- `CD - Deploy blog.marianialessandro.com` publishes the dynamic PHP frontend and WordPress CMS, preserving the existing blog design. Publishing content requires no GitHub token or rebuild. Set `BLOG_CMS_PROVIDER=laravel` only to deploy the original static frontend instead. Installation, existing-account migration and testing are documented in [services/blog-wordpress/README.md](services/blog-wordpress/README.md).
- `CD - Deploy api.marianialessandro.com` builds a hardened shared-hosting
  artifact and publishes it to `api.marianialessandro.com/`.
- `CD - Deploy apps.marianialessandro.com` publishes
  `apps/apps.marianialessandro.com/build/` to `apps.marianialessandro.com/`.

### API production configuration

The hosting provider fixes the document root for `api.marianialessandro.com` to
`/public/api.marianialessandro.com`. The deploy artifact therefore places
Laravel's public `index.php`, `.htaccess`, favicon, and `robots.txt` directly in
that directory. Application directories are present in the same provider-owned
webroot but are blocked both by the root rewrite rules and by a deny-all
`.htaccess` inside every private top-level directory.

Put the non-versioned production `.env` at
`/public/api.marianialessandro.com/.env`, beside the deployed `index.php`. The
deployment never uploads or deletes this file, and Apache explicitly denies
HTTP access to it.

Configure the API’s non-versioned production `.env` with at least:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.marianialessandro.com

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=nome_database
DB_USERNAME=utente_database
DB_PASSWORD=password_database

SESSION_DRIVER=database
SESSION_DOMAIN=.marianialessandro.com
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
SESSION_ENCRYPT=true
SESSION_EXPIRE_ON_CLOSE=true

CORS_ALLOWED_ORIGINS=https://blog.marianialessandro.com
SANCTUM_STATEFUL_DOMAINS=blog.marianialessandro.com
```

The FTP workflow uploads the application but cannot execute database migrations.
For the first installation on hosting without a server console:

1. Create an empty MySQL/MariaDB database from the hosting panel.
2. Open that database in phpMyAdmin.
3. Select **Import**, choose
   `apps/api.marianialessandro.com/database/phpmyadmin/000-initial-schema.sql`,
   and run the import once.
4. Put the database credentials in the server-side `.env`.
5. Create the first administrator from phpMyAdmin with an `INSERT` into
   `users`, setting `is_admin` to `1` and using a BCrypt password hash
   (`$2y$...`). MySQL `MD5()`, `SHA1()`, and `PASSWORD()` are not compatible
   with Laravel authentication. Change the temporary credentials immediately
   from **Admin → Account** after the first login.

The SQL file creates the complete schema and registers every current migration
in Laravel’s `migrations` table. It must not be imported again over an existing
database. Future schema changes require a numbered upgrade SQL file imported
through phpMyAdmin; uploading files via FTP alone never changes the database.

If server console access becomes available later, use Laravel normally after
each API deployment:

```bash
php artisan migrate --force
php artisan optimize:clear
php artisan optimize
```

The `is_admin` migration preserves all existing accounts as administrators;
new accounts are unprivileged by default unless created through the protected
admin account interface or `php artisan users:create-admin`.

### Biglietti di Capodanno

L'app è disponibile su `apps.marianialessandro.com/protected/capodanno/`. Il portale accetta un CSV con le colonne `nome` e `email` e, facoltativamente, `cognome`. Per gli invitati già registrati puoi aggiungere l’indirizzo email dall’elenco, conservando il biglietto emesso. I biglietti si scaricano come immagini PNG.

Su hosting FTP applica [la migrazione SQL di Capodanno](apps/api.marianialessandro.com/database/phpmyadmin/002-capodanno-guests.sql) al database Laravel esistente. Su un’installazione già aggiornata con lo storico dei biglietti e l’eliminazione degli invitati, applica [la migrazione per l’email degli invitati](apps/api.marianialessandro.com/database/phpmyadmin/005-capodanno-guest-email.sql) prima di distribuire il codice. Su un'installazione con accesso ad Artisan, usa la migrazione Laravel. Gli account dedicati sono utenti con `can_access_capodanno=1` e `is_admin=0`. L'origine HTTPS del portale è configurabile con `APPS_PORTAL_ORIGIN`.

## MCP nutrizionale remoto

Per l'hosting PHP/FTP il server è nella directory indipendente [`services/nutrition-mcp-php`](services/nutrition-mcp-php/README.md), con OAuth Passport sulla propria infrastruttura e deploy FTP tramite `CD - Deploy mcp.marianialessandro.com`. Le API nutrizionali e il loro login Sanctum rimangono separati.

Lo script `INSTALLAZIONE_NUTRIZIONE_MCP.sql` sul Desktop aggiunge le tabelle nutrizionali e OAuth al database Laravel già installato; il generatore versionato è `services/nutrition-mcp-php/deploy/export_sql.py`. Configurazione e collaudi ancora necessari sono documentati nel README del servizio PHP.

La precedente implementazione [`services/nutrition-mcp`](services/nutrition-mcp/README.md) conserva il bridge Python e stdio. Il dominio PHP non usa il container Python.
