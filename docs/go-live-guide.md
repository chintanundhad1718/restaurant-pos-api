# Restaurant POS: Go-Live Guide

This guide explains how to put the Restaurant POS on a server for a real restaurant. Follow the steps in order and tick off the checklist at the end.

Related guides: [Project guide](project-guide.md) and [Debugging guide](debugging-guide.md).

## 1. What runs on the server

| Part | How it runs | Default port |
|---|---|---|
| Laravel API | PHP-FPM behind Nginx (or Apache) | 443 through the web server |
| Reverb WebSocket server | `php artisan reverb:start`, kept running by Supervisor, behind Nginx | 8080 inside, 443 outside |
| Next.js frontend | `npm start` (or `next start`), kept running by PM2 or Supervisor, behind Nginx | 3000 inside, 443 outside |
| MySQL 8 | Database server | 3306, not open to the internet |

A queue worker is not needed today. All live events are sent at once (`ShouldBroadcastNow`).

### Domains

Use two names under the same main domain, for example:

- Frontend: `pos.example.com`
- API and Reverb: `api.example.com`

They must share the main domain (`example.com`), because the login uses a session cookie that both must be able to read. Both must use HTTPS.

## 2. Server requirements

- PHP 8.2 or newer with these extensions: `bcmath`, `ctype`, `curl`, `fileinfo`, `mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml`, `pcntl` (for Reverb).
- Composer 2.
- MySQL 8.
- Node.js 20 or newer and npm.
- Nginx with an SSL certificate (for example from Let's Encrypt).
- Supervisor (or systemd) to keep Reverb and the frontend running.

## 3. API settings (`.env` on the server)

Start from `.env.example`. Create every secret on the server and keep it only there. Never commit the server `.env`, and never paste its values in chat or tickets.

| Setting | Value on the server | Why |
|---|---|---|
| `APP_ENV` | `production` | Turns off local-only features. |
| `APP_DEBUG` | `false` | Error details must never be shown to users. |
| `APP_KEY` | made with `php artisan key:generate` | Encrypts sessions and cookies. Make it once and keep it. |
| `APP_URL` | `https://api.example.com` | |
| `FRONTEND_URL` | `https://pos.example.com` | Only this site may call the API (CORS) and open Reverb connections. Password reset emails link to the first address. Use a comma list for more than one. |
| `SANCTUM_STATEFUL_DOMAINS` | `pos.example.com` | The frontend host that logs in with the session cookie. |
| `SESSION_DOMAIN` | `.example.com` | Lets the frontend and the API share the session cookie. |
| `SESSION_SECURE_COOKIE` | `true` | Cookies are sent only over HTTPS. |
| `SESSION_DRIVER` | `database` | |
| `DB_*` | the production database | Use a database user that only has rights on this database. |
| `BROADCAST_CONNECTION` | `reverb` | |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | new random values for this server | The key is public (the frontend uses it). The secret must stay on the server. |
| `REVERB_HOST` | `api.example.com` | Where the API sends events. |
| `REVERB_PORT` | `443` | Through Nginx. |
| `REVERB_SCHEME` | `https` | |
| `REVERB_SERVER_HOST` / `REVERB_SERVER_PORT` | `127.0.0.1` / `8080` | Where Reverb listens inside the server. |
| `REVERB_ALLOWED_ORIGINS` | `pos.example.com` | Only needed if it differs from the `FRONTEND_URL` host. |
| `POS_TIMEZONE` | `Asia/Kolkata` (or the restaurant's zone) | Used for "today", reports and invoice numbers. |
| `POS_ALLOW_SAMPLE_RESET` | `false` | **Must be false.** Otherwise the owner could wipe real data from Settings. |
| `POS_PIN_MAX_ATTEMPTS` / `POS_PIN_LOCK_MINUTES` | `5` / `5` | Change only if the restaurant asks. |
| `LOG_CHANNEL` / `LOG_LEVEL` | `daily` / `warning` | Keeps logs small and split by day. |
| `MAIL_MAILER` | `smtp` | Needed for "Forgot password?" emails and "your password was changed" emails. With `log`, no email is sent. |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` | from your email provider | Keep the password only in the server `.env`. |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | for example `no-reply@example.com` / `Restaurant POS` | The sender staff see. Use an address your provider allows, so emails do not land in spam. |

## 4. Frontend settings

These are set **when the frontend is built**, not when it runs. If you change one, build again.

| Setting | Value |
|---|---|
| `NEXT_PUBLIC_API_URL` | `https://api.example.com` |
| `NEXT_PUBLIC_REVERB_KEY` | the same value as `REVERB_APP_KEY` |
| `NEXT_PUBLIC_REVERB_HOST` | `api.example.com` |
| `NEXT_PUBLIC_REVERB_PORT` | `443` |
| `NEXT_PUBLIC_REVERB_SCHEME` | `https` |

## 5. First install

### API

```
git clone <api repository> /var/www/restaurant-pos-api
cd /var/www/restaurant-pos-api
composer install --no-dev --optimize-autoloader
cp .env.example .env        # then fill in section 3
php artisan key:generate
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan event:cache
```

Give the web server user write access to `storage` and `bootstrap/cache`.

### Starting data for a real restaurant

Do **not** run `php artisan db:seed` on a real server. The full seeder loads sample orders, sample customers and sample stock.

These seeders are safe to run once, and the owner can then change everything from Settings:

```
php artisan db:seed --class=BranchSeeder --force
php artisan db:seed --class=RolePermissionSeeder --force
php artisan db:seed --class=CatalogSeeder --force
```

- `BranchSeeder` creates the sample branches. Rename them in Settings > Branches, or change the seeder data first.
- `RolePermissionSeeder` sets the default permissions per role.
- `CatalogSeeder` loads the sample menu, taxes, tables, printers and settings. Skip it if the restaurant will enter its own menu from scratch. Then the settings use the defaults from `database/seeders/data/catalog.json`.

Do not run the staff seeder on a real server. It makes the sample staff (Kiran, Manoj and others). Create the real owner instead:

```
php artisan pos:create-owner
```

It asks for the full name, login email, mobile number (optional), home branch (when there is more than one), password and PIN (optional). The password and PIN are hidden while you type, and the password is asked twice. You can also pass the details as options:

```
php artisan pos:create-owner --name="Owner Name" --email=owner@restaurant-domain --branch=BLR-KOR
```

If anything is wrong (email or mobile already used, short password, PIN not 4 to 6 digits), nothing is saved. Run it again.

The owner then adds the other staff on the Staff screen. An admin sets each person's password and PIN on the server with:

```
php artisan pos:staff-credentials <email>
```

Passwords are never sent by email or chat.

### Frontend

```
git clone <frontend repository> /var/www/restaurant-pos
cd /var/www/restaurant-pos
npm ci
# create .env.production with the values in section 4
npm run build
npm start -- -p 3000          # run under PM2 or Supervisor, see below
```

### Keep the processes running (Supervisor example)

```
[program:pos-reverb]
command=php /var/www/restaurant-pos-api/artisan reverb:start --host=127.0.0.1 --port=8080
user=www-data
autostart=true
autorestart=true
stdout_logfile=/var/log/pos-reverb.log
stderr_logfile=/var/log/pos-reverb.err.log

[program:pos-frontend]
directory=/var/www/restaurant-pos
command=npm start -- -p 3000
user=www-data
autostart=true
autorestart=true
stdout_logfile=/var/log/pos-frontend.log
stderr_logfile=/var/log/pos-frontend.err.log
```

Reverb can hold many connections. Raise the open file limit for its user (for example `ulimit -n 10000`) if a restaurant has many screens.

### Nginx (outline)

- `pos.example.com`: proxy to `127.0.0.1:3000`.
- `api.example.com`:
  - Normal requests go to PHP-FPM with `public/index.php`.
  - `/app` and `/apps` (the WebSocket paths) go to `127.0.0.1:8080` with the WebSocket upgrade headers:

```
location /app {
    proxy_http_version 1.1;
    proxy_set_header Host $http_host;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "Upgrade";
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_pass http://127.0.0.1:8080;
}
```

## 6. Checks before you open to staff

Run these after the install and tick each one.

- [ ] `https://api.example.com/up` answers 200.
- [ ] `php artisan about` shows `production`, debug off, and the cache lines say "cached".
- [ ] `php artisan config:show pos` shows `allow_sample_reset` as false and the right time zone.
- [ ] The owner made with `pos:create-owner` can log in at `https://pos.example.com`.
- [ ] Settings shows no "Sample data" section for the owner.
- [ ] "Forgot password?" on the login page sends an email that arrives, and its link opens `https://pos.example.com/reset-password`.
- [ ] Open the POS on two devices. Put an order on hold on one. It shows on the other within a few seconds (live updates work).
- [ ] The browser console has no CORS, 419 or WebSocket errors.
- [ ] A test bill prints on the receipt printer and the KOT shows on the kitchen display.
- [ ] Reports show today's date in the restaurant time zone.
- [ ] Database backups run and one backup was restored once to test it.
- [ ] Delete any test orders made during these checks, or note them for the owner.

## 7. Updating to a new version

### API

```
cd /var/www/restaurant-pos-api
php artisan down
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan event:cache
php artisan up
supervisorctl restart pos-reverb
```

Take a database backup before `migrate`. Plan updates outside opening hours.

### Frontend

```
cd /var/www/restaurant-pos
git pull
npm ci
npm run build
supervisorctl restart pos-frontend
```

Open screens keep working with the old version until they are reloaded. Ask staff to reload once after an update.

### Going back to the old version

1. `php artisan down`.
2. Check out the previous release tag in both projects.
3. If the new version changed the database, restore the backup taken before `migrate`. Do not use `migrate:rollback` on real data unless you have tested it on a copy.
4. Install, cache and build again as above, then `php artisan up`.

## 8. Backups and care

- Back up the MySQL database every day and keep at least 14 days. Keep a copy off the server.
- Back up the server `.env` in a safe password vault. Without `APP_KEY` the sessions cannot be read.
- Logs are in `storage/logs`. With `LOG_CHANNEL=daily`, old files can be removed after 14 days.
- The `login_attempts` table grows with every login. Clean rows older than 90 days from time to time.
- Keep PHP, MySQL, Node.js and the Composer and npm packages up to date for security fixes.
