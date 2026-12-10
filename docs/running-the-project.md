# Running the project

## Requirements

- PHP 8.3 or newer, with the gd, intl, mbstring, pdo_mysql and zip extensions
- Composer 2
- Node.js 22 and npm 10
- MySQL 8

## First set-up

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Create an empty MySQL database called `stock` (or change `DB_DATABASE` in `.env`), then:

```bash
php artisan migrate --seed
npm run build
```

The seeder creates the roles, the Sparkle Salons settings and one Head Office admin: **admin@sparkle.test** / **password**. Change that password before the system is used for real.

## Day to day

```bash
composer dev
```

This starts the web server, the queue worker, the log viewer and Vite together. Sign in at http://127.0.0.1:8000.

The scheduled jobs (reading from the existing system, sending postings, low-stock checks and the daily summary) need the scheduler running as well:

```bash
php artisan schedule:work
```

On the server, use a cron entry instead:

```
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

## Sample data

With `EXISTING_SYSTEM_DRIVER=fake` the module reads sample products, branches, staff and bookings shaped like the existing system's. Copy them in with:

```bash
php artisan existing-system:sync
```

See [existing-system-integration.md](existing-system-integration.md) for the connection to the real system, and [test-checklist.md](test-checklist.md) for a full walk-through.

## Tests

```bash
php artisan test
```
