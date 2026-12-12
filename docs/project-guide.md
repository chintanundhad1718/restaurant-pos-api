# Restaurant POS: Project Guide

This guide explains how the Restaurant POS is built, how to run it on your computer, and the rules the code follows. Read it before you change the code for the first time.

Related guides:

- [Go-live guide](go-live-guide.md): putting the system on a server for a real restaurant.
- [Debugging guide](debugging-guide.md): finding and fixing common problems.

## 1. What the system does

The Restaurant POS is used by restaurant staff on tablets and computers. It covers:

- Taking orders at tables, for takeaway and for delivery.
- Sending kitchen order tickets (KOTs) to the kitchen display.
- Billing with GST, discounts, split payments and refunds.
- Menu, tables and floors, printers, taxes and branches.
- Inventory: stock, suppliers, purchases and low stock alerts.
- Customers and loyalty points.
- Staff, roles and permissions, attendance and cash drawer shifts.
- Sales reports and the dashboard.

One business can have several branches. Every screen works on one branch at a time.

## 2. The two projects

| Project | Folder | What it is |
|---|---|---|
| API | `restaurant-pos-api` | Laravel 12 on PHP 8.2 with MySQL. Holds all data and all business rules. |
| Frontend | `restaurant-pos` | Next.js 15 with React 19 and zustand. The screens staff use. |

There is also a WebSocket server, Laravel Reverb. It is part of the API project and runs as its own process. It sends live updates (new orders, KOT changes, stock changes) to every open screen.

```
 Browser (Next.js app)
   |  HTTPS + session cookie            WebSocket (live updates)
   v                                    ^
 Laravel API  ---- sends events ---->  Reverb server
   |
   v
 MySQL
```

### Sample mode and API mode

The frontend can run in two ways:

- **Sample mode:** `NEXT_PUBLIC_API_URL` is empty. The app uses sample data saved in the browser. There is no login. This is useful for design work.
- **API mode:** `NEXT_PUBLIC_API_URL` points to the API. Staff log in, and all data comes from the server.

Some screens show things only in one mode. For example, Settings > Sample data resets browser data in sample mode, but in API mode it calls the server reset and only the owner sees it.

## 3. Running it on your computer

### What you need

- WAMP (or any PHP 8.2+ and MySQL 8 setup). Composer.
- Node.js 20 or newer and npm.

### API

```
cd c:\wamp64\www\restaurant-pos-api
composer install
copy .env.example .env
php artisan key:generate
```

Open `.env` and set the database settings (`DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`) and the Reverb settings (`REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`). Make up your own Reverb values for local use. Never copy them from someone else's machine or from a server.

Create the database `restaurant_pos` in MySQL, then:

```
php artisan migrate --seed
```

This creates all tables and loads the sample restaurant: 2 branches, 11 staff, the menu, tables, inventory, customers and about 30 days of past orders.

### Set a login

The seeder gives every staff account a random password that nobody knows. Set your own in your terminal:

```
php artisan pos:staff-credentials kiran@saffrontable.example
```

It asks for a password (at least 8 characters) and a PIN. What you type is hidden. After that you can change passwords in the app (see "Passwords" in section 5). Kiran Bhat is the owner and can see every screen. Other sample staff are `manoj@` (manager), `priya@` (cashier), `rahul@` (waiter) and `arun@` (chef), all at `saffrontable.example`.

Never share passwords in chat, tickets or code.

### Frontend

```
cd c:\wamp64\www\restaurant-pos
npm install
copy .env.example .env.local
```

In `.env.local` set:

| Setting | Local value | Meaning |
|---|---|---|
| `NEXT_PUBLIC_API_URL` | `http://localhost:8000` | API address. Empty means sample mode. |
| `NEXT_PUBLIC_REVERB_KEY` | same as `REVERB_APP_KEY` in the API `.env` | Public key for live updates. Empty turns live updates off. |
| `NEXT_PUBLIC_REVERB_HOST` | `localhost` | Reverb host. |
| `NEXT_PUBLIC_REVERB_PORT` | `8080` | Reverb port. |
| `NEXT_PUBLIC_REVERB_SCHEME` | `http` | `https` on a server. |

### Start everything

Use three terminal windows:

```
cd c:\wamp64\www\restaurant-pos-api
php artisan serve --port=8000
```

```
cd c:\wamp64\www\restaurant-pos-api
php artisan reverb:start --port=8080
```

```
cd c:\wamp64\www\restaurant-pos
npm run dev
```

Open http://localhost:3000 and log in.

Do not run `npm run build` while `npm run dev` is running. Both write to the `.next` folder and the dev server breaks.

## 4. API folder map

| Folder | What is in it |
|---|---|
| `app/Http/Controllers/AuthController.php` | Login with password, PIN switch, logout, `/api/me`, staff tiles for the PIN switch. |
| `app/Http/Controllers/Catalog` | Settings, branches, taxes, menu, tables, printers. |
| `app/Http/Controllers/Orders` | Orders, KOTs, payments, refunds, notifications, the POS snapshot. |
| `app/Http/Controllers/Backoffice` | Inventory, customers, staff, cash shifts, reports. |
| `app/Http/Controllers/SampleDataController.php` | Owner-only reset of the sample data. |
| `app/Services/StaffAuthService.php` | Password and PIN checks, throttling, account lock. |
| `app/Support` | Shared helpers: `Billing` (bill maths), `Money`, `BusinessDay` (restaurant date), `Live` (sends live events), `OrderView` and `BackofficeView` (JSON shapes), `Phone`, `BranchAccess`. |
| `app/Events` | Live update events sent through Reverb. |
| `app/Http/Middleware` | `active.staff` (account must be active) and `permission:<id>` (role must have the permission). |
| `app/Console/Commands` | `pos:create-owner` (first owner on a new server) and `pos:staff-credentials` (set a password or PIN). |
| `config/pos.php` | POS settings: permission list, default role permissions, time zone, PIN lock, sample reset switch. |
| `database/seeders` | Sample data. `data/catalog.json` holds the sample menu and settings. |
| `routes/api.php` | All API routes. `routes/channels.php` has the live channel rule. |
| `tests/Feature` | Feature tests, grouped as Auth, Catalog, Orders and Backoffice. |

## 5. How the main parts work

### Login and sessions

- The frontend uses Laravel Sanctum with the session cookie (SPA login). There are no API tokens in the browser.
- Before any write, the frontend calls `/sanctum/csrf-cookie` and sends the `X-XSRF-TOKEN` header.
- `POST /api/auth/login` checks email and password. A wrong email and a wrong password get the same message, so nobody can find out which emails exist.
- Limits:
  - 5 password tries per minute per email and IP address. After that the API answers 429.
  - 10 PIN tries per minute.
  - 5 wrong PINs in a row lock the account for 5 minutes (423). Both numbers can be changed with `POS_PIN_MAX_ATTEMPTS` and `POS_PIN_LOCK_MINUTES`.
- Every try, good or bad, is saved in the `login_attempts` table.
- On a shared terminal, staff can switch user with their PIN (`POST /api/auth/pin`) without logging out.

### Passwords

All password changes are in `app/Http/Controllers/PasswordController.php`. The rules:

| Who | What | Where in the app | API |
|---|---|---|---|
| Any staff member | Change their own password. Needs the current one. This device stays logged in. | User menu > Change password | `PUT /api/me/password` |
| Owner | Change anyone else's password, other owners included. | Staff screen > Password on the row | `PUT /api/employees/{id}/password` |
| Manager (any role with `staff.manage`) | Change anyone else's password, except an owner's. | Staff screen > Password on the row | same |
| Any active staff member | Reset a forgotten password with an email link (valid 60 minutes, works once). | Login page > Forgot password? | `POST /api/auth/forgot-password`, `POST /api/auth/reset-password` |

- Nobody changes their own password from the Staff screen. They use the user menu.
- New passwords need at least 8 characters, typed twice.
- After any change, the staff member is logged out on their other devices. Sanctum's `AuthenticateSession` middleware does this: each session keeps a hash of the password, and a session with an old hash is ended on its next request.
- A change by an owner or manager also clears a PIN lock.
- The staff member gets an email that their password was changed, and by whom.
- "Forgot password" always gives the same answer, so nobody can find out which emails belong to staff. Inactive accounts get no email.
- Every change and reset is saved in `login_attempts`:
  - `method` is `pwd_change`, `pwd_admin`, `reset_link` or `pwd_reset`.
  - `actor_id` is who made a change for someone else.
- The reset email links to `FRONTEND_URL/reset-password`. Locally the mail driver is `log`, so the email (with the link) is written to `storage/logs/laravel.log`.
- PINs are still set with `php artisan pos:staff-credentials`.

### Roles and permissions

- Roles: owner, manager, cashier, waiter, chef (`app/Enums/StaffRole.php`).
- Permissions are listed in `config/pos.php`, for example `pos.billing`, `inventory.edit` and `reports.view`. The same ids are used in the frontend (`src/types/backoffice.ts`).
- The owner always has every permission. Other roles get theirs from the `role_permissions` table, which can be changed on the Staff screen.
- Routes are protected with the `permission:<id>` middleware. The frontend hides buttons the user cannot use, but the server check is the real protection.
- Staff rules that the API enforces:
  - Only the owner can create or edit owners.
  - Nobody can change their own role or deactivate themselves.
  - Nobody can change their own role's permissions, or give a permission they do not have.
  - There is always at least one active owner.

### Branches and data scope

- Per branch: orders, KOTs, payments, tables, printers, inventory, suppliers, purchases and cash shifts.
- Shared by the whole business: menu, taxes, settings, customers, staff and role permissions.
- Staff belong to one branch. The owner can switch branches. Owner requests send `?branchId=` where needed.

### Ids, retries and snapshots

- Every record has a `public_id` (for example `ord_...`, `po_...`, `ing_...`). The API never exposes the database number id for these.
- For actions that may be sent twice after a timeout (orders, payments, stock movements, purchases, loyalty entries, attendance), the **frontend creates the id**. If the same id arrives again, the API does not apply it twice.
- Numbers that must be unique (order numbers, KOT numbers, PO numbers, auto invoice numbers) are always **made by the server** inside a database transaction.
- Back office writes return a full snapshot of what the user may see, and the frontend applies it with `applyBackoffice`. This keeps every screen in step with the server.
- In API mode the frontend waits for the server before it changes the screen. If the server refuses, a message is shown. For errors other than 422 the data is also loaded again.

### Money, tax and dates

- Bills are calculated in `app/Support/Billing.php`. The frontend shows the same maths, but the server value is the one that counts.
- The database stores times in UTC. The restaurant date (for reports, "today", invoice numbers) uses `POS_TIMEZONE`, default `Asia/Kolkata`. Use `BusinessDay` or `config('pos.timezone')`, never the server clock date.
- Stock is stored with 3 decimals and never goes below 0. Loyalty points never go below 0.

### Live updates

- Events implement `ShouldBroadcastNow`, so they are sent at once and do not need a queue worker.
- Each branch has one private channel, `branch.{branch public id}`. The rule in `routes/channels.php` lets staff join their own branch, and lets the owner join every branch.
- The frontend logs in to the channel through `POST /api/broadcasting/auth` with the session cookie.
- Event names: `.order.changed`, `.order.removed`, `.notification.created`, `.backoffice.changed` (with an `area`) and `.sample-data.reset`.
- `app/Support/Live.php` sends the events. If Reverb is down, the change is still saved and the error is only logged. Screens catch up when they reconnect.

### Sample data reset

- `POST /api/sample-data/reset` clears the business tables and runs the seeders again. Staff accounts, passwords, PINs and sessions are kept.
- Only the owner can use it, and only when `POS_ALLOW_SAMPLE_RESET` is on. By default it is on only when `APP_ENV=local`. It must be off on any server with real data. The setting is shown, commented out, in `.env.example`.

## 6. Tests and code checks

### API

```
cd c:\wamp64\www\restaurant-pos-api
php artisan test
vendor\bin\pint --test
```

- Tests use the database `restaurant_pos_testing` (see `phpunit.xml`). Create it once in MySQL. The tests empty it on every run.
- Run one file or one test with `php artisan test --filter=InventoryTest`.
- Fix formatting with `vendor\bin\pint`.

### Frontend

```
cd c:\wamp64\www\restaurant-pos
npx tsc --noEmit
npm run lint
```

The frontend has a Prettier config (`.prettierrc.json`). Most older files were written before it, so format only the files you change. Do not reformat the whole project in a feature change.

## 7. Rules for new code

- Put business rules in the API. The frontend may check input early for a better message, but the API must check it again.
- Protect every new route with `auth:sanctum`, `active.staff` and the right `permission:` middleware.
- Validation messages are written in plain English, and they are the same as the frontend messages.
- Write a short comment above every class and public method that says what it does and why.
- Add a feature test for every new endpoint: the happy path, a refused user, and bad input.
- When a change must appear on other screens, send an event through `App\Support\Live`.
- Never put passwords, keys or other secrets in code, tests, docs or commit messages.

### Checklist for a new endpoint

1. Add the route in `routes/api.php` inside the right `permission:` group.
2. Add the controller method with validation and a database transaction where it writes more than one row.
3. Return the same JSON shape the frontend already uses (see `OrderView` and `BackofficeView`).
4. Send a live event if other screens need to know.
5. Add feature tests.
6. Add the call in the frontend service (`src/services/*.service.ts`) and the store.
7. Run the API tests, Pint, the frontend type check and lint.
