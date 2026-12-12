# Restaurant POS: Debugging Guide

This guide helps you find out why something does not work, first on your own computer and then on a server. Start with section 1. It finds most problems in a few minutes.

Related guides: [Project guide](project-guide.md) and [Go-live guide](go-live-guide.md).

## 1. First checks

Run these before you look deeper.

| Check | How | Good result |
|---|---|---|
| API is running | Open `http://localhost:8000/up` | Status 200 |
| You are logged in | Open `http://localhost:8000/api/me` in the same browser | Your user as JSON. 401 means not logged in. |
| Reverb is running | `netstat -ano \| findstr :8080` (Windows) | A line with `LISTENING` |
| Frontend is in API mode | `NEXT_PUBLIC_API_URL` in `restaurant-pos/.env.local` is set | Login page shows instead of the dashboard |
| Right database | `php artisan tinker --execute="echo DB::connection()->getDatabaseName();"` | `restaurant_pos` for normal work |
| Settings are fresh | `php artisan config:clear` | After any `.env` change |

Then open the browser developer tools (F12):

- **Network tab:** find the request that failed. Look at the status code and the JSON answer. The API always answers with JSON and a `message`.
- **Console tab:** shows CORS, WebSocket and JavaScript errors.

## 2. Where to look

| Source | What you find there |
|---|---|
| `storage/logs/laravel.log` | API errors with the full stack trace. |
| `php artisan pail` | The same log, live in your terminal while you click. |
| Reverb terminal or log | Connections and channel errors. Start it with `php artisan reverb:start --debug` to see every message. |
| `login_attempts` table | Every login and PIN try, with the result, IP address and browser. |
| `php artisan route:list --path=api` | Every route, its controller and middleware. |
| `php artisan config:show pos` | The POS settings the API is really using. |
| `php artisan about` | Environment, debug mode, cache state, drivers. |
| `php artisan tinker` | Run small queries, for example `App\Models\Order::latest()->first()`. |

Never paste `.env` values, passwords or log lines that contain them in chat or tickets. Remove them first.

## 3. Common problems

### "Cannot reach the server. Check that the API is running, then try again."

The browser could not get any answer from the API.

1. Check `http://localhost:8000/up`. If it does not load, start the API with `php artisan serve --port=8000`.
2. Check that `NEXT_PUBLIC_API_URL` matches the API address and port. After changing it, restart `npm run dev`.
3. If the Network tab shows a CORS error instead, see "CORS error" below.

### Login says "The email or password is wrong."

- The seeders give every account a random password. Set one with `php artisan pos:staff-credentials <email>`.
- Check the email in the `users` table. Emails are saved in lower case.
- Check that the API uses the database you set the password in (see section 1). Tests and browser tests use other databases.
- Look at the latest rows in `login_attempts` for that email.

### Reset email does not arrive

- Locally the mail driver is `log`. The email is not sent. Open `storage/logs/laravel.log` and search for `reset-password?token=`. The link in the log may be split over lines with `=` at the end and `=3D` in place of `=`. Join it back before you open it.
- On a server, check `MAIL_MAILER=smtp` and the other `MAIL_*` settings, then `php artisan config:cache`. Mail errors are written to the log as "Password reset email could not be sent."
- The page always says "If this email belongs to an active staff account...", even when nothing was sent. Check `login_attempts` for a `reset_link` row with that email. `succeeded = 0` means the email is unknown, the account is inactive, or a link was already sent in the last minute.
- Look in the spam folder. If emails often land in spam, fix the sender address with the mail provider (SPF and DKIM).
- Staff can always ask the owner or a manager to change their password on the Staff screen.

### "This reset link is not valid or has expired."

The link is older than 60 minutes, was already used, or a newer link was sent after it. Only the newest link works. Ask for a new one from "Forgot password?".

### Logged out after a password change

This is expected. When a password changes, every other session of that staff member ends on its next request. Log in again with the new password. The device where someone changed their own password stays logged in.

On the device that is logged out, the browser console may show one 419 for `/api/broadcasting/auth` at that moment. Two requests left at the same time, and the first one ended the session. You can ignore it.

### "Too many tries. Please wait N seconds." (429)

More than 5 password tries (or 10 PIN tries) in one minute from the same email and IP address. Wait for the time shown. In local work you can also run `php artisan cache:clear`.

### "This account is locked..." (423)

Too many wrong PINs in a row. The lock ends by itself after `POS_PIN_LOCK_MINUTES` (default 5). An admin can also clear it by setting a new PIN with `php artisan pos:staff-credentials`. While locked, the password login is refused too.

### "This account is not active. Please ask a manager."

The staff member was turned off on the Staff screen. A manager or the owner can turn them on again.

### 419 "CSRF token mismatch" or "Page expired"

The session or XSRF cookie did not reach the API.

- The frontend must call `/sanctum/csrf-cookie` before a write. It does this by itself, so a 419 usually means a cookie problem.
- Local: open the app as `http://localhost:3000`, not `http://127.0.0.1:3000`. The cookie is set for one of them only.
- Server: `SESSION_DOMAIN` must be the shared main domain (for example `.example.com`), `SANCTUM_STATEFUL_DOMAINS` must hold the frontend host, and both sites must use HTTPS with `SESSION_SECURE_COOKIE=true`.
- Run `php artisan config:clear` (local) or `php artisan config:cache` (server) after changing these.
- Log out and in again. Old cookies from another setup can stay in the browser. Clear the site cookies if needed.

### 401 right after a successful login

The login worked but the next request had no session. This is the same cookie problem as 419. Check `SANCTUM_STATEFUL_DOMAINS` and `SESSION_DOMAIN` first.

### CORS error in the console

The API did not allow the frontend address.

- `FRONTEND_URL` in the API `.env` must be exactly the frontend address, with scheme and port, for example `http://localhost:3000`. Use a comma list for more than one.
- Run `php artisan config:clear` and try again.

### 403 "You do not have permission to do this."

The user's role does not have the permission that the route needs. Check the route's `permission:` middleware with `php artisan route:list --path=api`, and the role's permissions on the Staff screen. The owner always has every permission.

If a role was just changed on another screen, the menu updates by itself through live updates. If it does not, live updates are not working (see below), so reload the page.

### 422 with field messages

The input did not pass validation. The JSON answer has an `errors` object with one message per field. This is normal behavior and not a bug, unless the frontend sent something wrong. Compare the request body in the Network tab with the validation rules in the controller.

### 409 Conflict

The action does not fit the current state. Examples:

- Deleting a supplier that ingredients still use.
- Starting a sample data reset while one is running.

Read the `message` in the answer.

### Live updates do not arrive

Changes on one screen do not show on another until you reload.

1. Is Reverb running? (Section 1.)
2. Is `NEXT_PUBLIC_REVERB_KEY` set, and the same as `REVERB_APP_KEY`? If it is empty, live updates are turned off in the frontend. Restart `npm run dev` after changing it.
3. Do `NEXT_PUBLIC_REVERB_HOST`, `PORT` and `SCHEME` point to Reverb? Locally: `localhost`, `8080`, `http`.
4. In the Network tab, filter by `WS`. You should see an open connection to Reverb. If it closes at once, check `REVERB_ALLOWED_ORIGINS` or the host of `FRONTEND_URL`.
5. Look for `POST /api/broadcasting/auth`:
   - 403 means the user may not join that branch channel. Staff can join only their own branch, and the owner can join all branches. See `routes/channels.php`.
   - 419 or 401 is the cookie problem above.
6. Can the API reach Reverb? If not, `laravel.log` shows a broadcast error. The change is still saved, and only the live message is lost. Check `REVERB_HOST`, `REVERB_PORT` and `REVERB_SCHEME` in the API `.env`.
7. Start Reverb with `--debug` and repeat the action. You should see the event go out on `private-branch.<branch id>`.

After a connection break, screens load all data again by themselves when they reconnect.

### Reverb stops by itself

Locally, Reverb stops when the terminal that started it closes. Start it again in its own terminal window. On a server, Supervisor restarts it. Check `/var/log/pos-reverb.err.log` for the reason.

### Wrong date in reports, "today" or invoice numbers

The database stores UTC. The restaurant date comes from `POS_TIMEZONE`. Check it with `php artisan config:show pos`. In code, use `BusinessDay` or `config('pos.timezone')`, never `now()->toDateString()`.

### The POS refuses payments: no open cash shift

A terminal needs an open cash drawer shift before it can take payments. Start one from the shift button at the top of the screen. After `migrate:fresh --seed`, the sample data has one open shift for terminal POS-01.

### "Only N kg in stock."

Stock cannot go below 0. Record a purchase or adjust the stock first.

### Sample data reset refused

- "Only the owner can reset the sample data.": log in as the owner.
- "Resetting the sample data is turned off on this server.": `POS_ALLOW_SAMPLE_RESET` is false, or `APP_ENV` is not `local`. This is on purpose on servers.

### The frontend shows old data or a blank screen after code changes

- If you ran `npm run build` while `npm run dev` was running, both wrote to `.next`. Stop the dev server, delete the `.next` folder and start `npm run dev` again.
- The first visit to a page in dev mode compiles it, and that can take a few seconds.
- In sample mode, old browser data can stay. Use Settings > Sample data to reset it.

### Hydration warning in the console

The page looked different on the server and in the browser on first load. This usually comes from reading `localStorage`, the current time or `window` during the first render. Move that code into a `useEffect`, or wait for the store to load before you use the value.

## 4. Tests that help

| Command | What it shows |
|---|---|
| `php artisan test` | All API feature tests. |
| `php artisan test --filter=PaymentTest` | One test file. |
| `php artisan test --filter=test_a_purchase` | One test. |
| `npx tsc --noEmit` (frontend) | Type errors. |
| `npm run lint` (frontend) | Lint errors. |

API tests use the database `restaurant_pos_testing`, and the tests empty it on every run. Never point `phpunit.xml` at the dev database.

To check a bug, first write a feature test that fails because of it. Then fix the code until the test passes. The test stops the bug from coming back.

## 5. Reset your local data

- **From the app:** log in as the owner, go to Settings > Sample data, click Reset and type `RESET`. This keeps staff logins.
- **From the terminal:** run `php artisan migrate:fresh --seed` in `restaurant-pos-api`. This deletes everything, including the passwords you set, so run `php artisan pos:staff-credentials` again afterwards.

Never run either of these on a server with real data.

## 6. Asking for help

When you report a problem, include:

1. What you did, step by step, and what you expected.
2. What happened instead, including the message on the screen.
3. The failing request from the Network tab: method, path, status code and the JSON answer.
4. The matching lines from `storage/logs/laravel.log`.
5. Local or server, and which branch and role you were logged in as.

Remove passwords, cookies, tokens, `.env` values and personal data of customers before you share anything.
