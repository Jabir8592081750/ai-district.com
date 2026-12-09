# Deploying AI District on Hostinger

These steps never touch any other database on the account (for example `feelme`).
Do not open, export, or modify any other database while following them.

## 1. Create the dedicated database and user (hPanel)

1. hPanel → **Websites** → the AI District site → **Databases** → **Management**.
2. Under *Create a new MySQL database and database user*:
   - Database name: `ai_district` (Hostinger shows it as `u<number>_ai_district`)
   - Username: `aidistrict` (shown as `u<number>_aidistrict`)
   - Password: generate a strong one and store it in your password manager.
3. Click **Create**. Hostinger grants this user access to this one database only.
4. Do **not** add this user to any other database, and do not reuse another project's user.

## 2. Get the code onto the server

Preferred: hPanel → **Advanced** → **Git**, repository `https://github.com/Jabir8592081750/ai-district.com`, branch `main`.

Directory layout (recommended, keeps code outside the web root):

```
/home/u<number>/domains/<domain>/ai-district/      <- repo
/home/u<number>/domains/<domain>/public_html/      <- point this at ai-district/public
```

If the web root cannot be repointed, deploy the whole repo into `public_html/`. The root `.htaccess`
then routes everything into `public/` and blocks `app/`, `bin/`, `database/`, `storage/`, `backups/` and `.env`.

## 3. Configure the environment file

Create `ai-district.env` in the folder **above** the deployed code (on Hostinger:
`/home/u<number>/domains/<domain>/ai-district.env`, next to `public_html`). Git redeploys never touch it.
Copy the keys from `.env.example` and set:

- `APP_URL` = `https://<domain>`
- `STORAGE_PATH` = `/home/u<number>/domains/<domain>/ai-district-storage` (sessions, logs, backups survive redeploys)
- `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` = the values from step 1
- `APP_KEY` = output of `php bin/keygen.php`
- `SETUP_ADMIN_EMAIL` = the first administrator's mailbox
- `MAIL_DRIVER=smtp` with `SMTP_PASSWORD` for `ali@ai-district.com` once that mailbox exists

The app refuses to start unless `DB_DATABASE` ends with `ai_district`.

## 4. Run migrations and create the first admin

With SSH: `php bin/migrate.php`, then `php bin/check-isolation.php` (must print PASS).

Without SSH: open `https://<domain>/setup` and enter your name. The page runs the migrations, creates the
administrator for `SETUP_ADMIN_EMAIL`, and emails a one-time link to choose the password. It locks once a user exists.
Settings → System shows the isolation check result to admins.

## 5. Cron jobs (hPanel → Advanced → Cron Jobs)

| Schedule | Command |
|---|---|
| `*/5 * * * *` | `/usr/bin/php /home/u<number>/domains/<domain>/ai-district/bin/cron.php` |
| `30 23 * * *` | `/usr/bin/php /home/u<number>/domains/<domain>/ai-district/bin/backup.php --keep=14` |

Cron uses the server clock; every job inside `cron.php` works out Asia/Dubai time itself.
The dashboard shows "Scheduler (cron)" as connected once a heartbeat lands.

## 6. SSL

hPanel → **Security** → **SSL**: install the free SSL for the domain. `public/.htaccess` forces HTTPS
and the app sends HSTS once HTTPS is detected.

## Backups and restore

- `bin/backup.php` writes `backups/ai_district-<timestamp>.sql.gz` (AI District tables only, 0600 perms).
- Restore into the AI District database only:
  `gunzip -c backups/<file>.sql.gz | mysql -u u<number>_aidistrict -p u<number>_ai_district`
  or phpMyAdmin → select **the AI District database** → Import.
- Hostinger's own daily/weekly backups are an additional layer.

## Updating

Pull the latest code (hPanel Git → Deploy). Then either run `php bin/migrate.php` over SSH, or sign in as an
admin and use **Settings → System → Run pending migrations**. Both only touch the AI District database.
