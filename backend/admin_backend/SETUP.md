# Admin backend setup

The admin portal shares the database, its login (`backend/db_credentials.php`) and the
booking rules with the rep app. `backend/setup/setup.sh` sets everything up locally.

## How admin sign-in works
1. **Invite.** The system owner (someone with access to the server) invites each admin from the terminal:
   ```bash
   php backend/admin_backend/bin/admins.php invite someone@wiuc-ghana.edu.gh
   ```
   This adds the email to the allowlist (`admins` table) and prints a one-time **invite code** (`XXXX-XXXX-XXXX`, valid 48 hours). Give the code to the person directly (in person or by phone), not by email. Only emails ending in `admin_email_domain` can be invited.
2. **Create the account** (`admin.signup`). In the portal the admin picks "Create your account" and enters their email, the invite code and a passphrase (12+ characters). The code works once. Knowing an allowlisted email is not enough to take the account.
3. **Every sign-in** (`admin.login`). Email + passphrase. After 5 wrong passphrases or invite codes in a row the account is locked for 15 minutes (`config/settings.php` → `login`).
4. A sign-in starts a PHP session (cookie `crf_admin`). It ends after **30 minutes without activity**, and always after **12 hours** (`config/settings.php` → `session`). It also ends straight away if the admin is disabled.
5. When the page loads, the frontend calls `admin.session` and skips the form if the browser is still signed in. `admin.logout` ends the session.

Other commands (`bin/admins.php`):

| Command | What it does |
|---|---|
| `list` | All admins, their status and last sign-in |
| `reset <email>` | Forgotten passphrase: clears it and prints a new invite code |
| `disable <email>` / `enable <email>` | Remove / restore access (an open session ends on the next request) |
| `unlock <email>` | Lift a lockout early |

## Protecting dashboard actions
Every admin-only action starts with `require_admin()` (`helpers/session.php`). It refuses the request with a 401 and `session_expired: true` when nobody valid is signed in, and counts as activity. On the frontend, a failed `sendRequest` then has `error.sessionExpired === true`: send the user back to sign in.

## Dashboard
**Overview**, **Timetable** (today's bookings), **Booking History** and **User Management** (course reps), plus the profile drawer. API actions (all need a signed-in admin):

| Action | What it does |
|---|---|
| `meta.options` | Departments, cohorts, rep email domain, rep password minimum |
| `overview.summary` | Admin details, rep counts, 5 newest reps, today's booking counts |
| `admin.profile` / `admin.profile.update` | Read / save full name, staff ID, passphrase |
| `reps.list` | Search, status filter, page of reps, counts for the cards and tabs |
| `reps.create` | Add a rep with their **first password** (the admin gives it to them) |
| `reps.update` | Edit a rep; a non-empty `password` resets their password |
| `reps.suspend` / `reps.reinstate` | Remove / restore access (a suspended rep can't sign in) |
| `reps.delete` | Delete a rep with their bookings and notifications. Their uploaded timetables are kept, so the halls they use stay blocked |
| `timetable.today` | Today's bookings grouped by hall, plus the stat cards |
| `bookings.revoke` | Release an **overdue** booking (`id`); the rep gets a notification |
| `bookings.history` | Past bookings: `from`, `to` (YYYY-MM-DD), `outcome` (completed, no_show, revoked, cancelled), `search`, `page` |

### Departments and cohorts
Edit `backend/shared/academics.php`. It's the only list: both backends validate against it, the portal loads it through `meta.options` and the rep app shows the names. Keep each code (e.g. `'FCIS'`) once reps use it; names can change freely.

### Course reps
- An admin adds a rep and sets their first password. The rep signs in with it (they can change it in Account Settings).
- **Pending** until their first sign-in, then **Active**. **Suspended** reps can't sign in. Reinstating returns them to Active (or Pending if they never signed in).

### Booking rules
They live in `backend/shared/booking_rules.php`, shared with the rep app. For a 10:00–12:00 booking:

| Time | What happens |
|---|---|
| from 06:00 | Booking for today opens (today only, at most 2 bookings per rep per day; the rep types the course code and title) |
| until 10:30 | A free period can still be booked |
| 09:55 | The rep's **Start lecture** button opens |
| 10:30 | Not started yet: **Overdue**. The admin may **Revoke Now** (or leave it) |
| 12:00 | Start lecture closes. Never started: **No-show** |

Stored statuses are `booked`, `activated` (started), `revoked` and `cancelled`; what the timetable shows (Scheduled, Activation open, Overdue, In session, Completed, No-show) is worked out from them and the clock (campus time, `Africa/Accra`).

### Clean-up
Bookings older than `bookings.retention_months` (5) are deleted automatically, at most once a day, the first time the timetable or history is opened that day (`app_jobs` records when). No cron job is needed.

## Run locally
`sudo bash backend/setup/setup.sh` creates the database, `backend/db_credentials.php`, `config/settings.php` (from `settings.example.php`) and the Apache site `admin.backend`. Then `npm run dev` in `frontend/` and open `http://localhost:5173/admin`. The Vite dev server forwards `/admin-api/` to the admin backend, so the session cookie stays first-party.

## Going live
- Serve over **HTTPS** (the session cookie becomes `Secure` automatically).
- Put the real frontend origin in `allowed_origins`.
- Point the web server's document root at `public/` so `config/`, `bin/` and the rest aren't downloadable.
- Keep `config/settings.php` and `backend/db_credentials.php` out of git (already ignored).
