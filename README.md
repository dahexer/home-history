# Home History

A self-hosted property logbook for renters and homeowners. From the first damp patch to the final repair, keep dates, decisions, photos, and receipts together.

- Record repairs, maintenance, improvements, and safety issues. Search by room, priority, status, or date.
- Add and edit each follow-up independently, including older entries in an issue’s timeline.
- Keep attachments and documents together. Invite read-only viewers to see selected records.
- See unresolved emergencies at a glance and export filtered PDF reports or XML metadata.

## Run locally

You’ll need PHP 8.2 or later in the 8.x series, Composer 2, and the PDO, PDO SQLite, Fileinfo, DOM, Mbstring, and Iconv extensions. Composer checks any additional extensions needed for development.

```sh
cp .env.example .env
composer install
php -S 127.0.0.1:8080 -t public public/router.php
```

Open [first-time setup](http://127.0.0.1:8080/setup) to create an administrator. Then use **History → New entry** to start your logbook. Run `composer check` and `composer test` to check the code.

## Host and back up

Serve only `public/` over HTTPS and route requests for paths that aren’t files or directories to `index.php`. For production, run `composer install --no-dev --optimize-autoloader` and set `APP_URL` to your site’s HTTPS origin. Create the first administrator before exposing the site, or restrict access during setup. Keep `.env` and writable `storage/` outside the web root.

For a full backup, take a consistent SQLite backup of `storage/home-history.sqlite` and copy the matching `storage/uploads/` directory. XML exports contain metadata and links.

