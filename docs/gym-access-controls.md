# Super-admin gym access & feature controls

Two per-gym controls owned only by CLBY super-admins, managed from
**Super Admin → Gyms → (gym) → Access & Feature Controls** (`/super-admin/gyms/[id]`).

## Data model (migration `2026_12_15_170203_add_access_controls_to_gyms`)

| Column | Default | Notes |
|---|---|---|
| `gyms.operational_status` | `active` | `active` \| `suspended` |
| `gyms.suspended_at` / `suspended_by` / `suspension_reason` | null | Hidden from tenant JSON (`Gym::$hidden`) |
| `gyms.members_export_enabled` | `true` | Export has always been available, so existing gyms keep it |
| `gym_control_events` | — | Append-only platform audit trail (gym name snapshot, action, prev/new value, actor, reason, IP) |

None of these are in `Gym::$fillable`, so the gym's own Settings endpoint cannot change them.

`gyms.is_active` is **not** suspension. It only controls the public gym directory and self-registration, and it never blocked access. Reusing it would have locked out gyms that are inactive today but in use.

## Enforcement (clby-api)

- **Suspension:** enforced in `RequireGymId`, which every gym-scoped route group uses (member, admin, coach). The gym row is read on every request, never from the token or a cache, so open sessions are blocked on their next call. Response: `403 {success:false, code:"GYM_SUSPENDED", message}`. Staff roles get the "contact CLBY support" message; members get the "contact your gym management" message.
  - **Exempt:** `super_admin`; `DELETE /members/account` (account deletion right); the owner's CLBY billing reminders (`GET /billing/reminders`, `POST …/{id}/settle|dismiss`) so a gym suspended for non-payment can report payment; everything outside the gym groups: `/me`, login and logout, the Paymob webhook, scheduled jobs and queue workers.
  - While suspended, `/billing/reminders` ignores the 24h snooze.
  - Suspended gyms are hidden from `GET /gyms` and rejected as a registration `gym_id`.
  - Nothing is deleted or changed: memberships, bookings, payments and their dates stay as they are, and recurring jobs keep running.
- **Members list:** `GET /members` is capped at 100 rows per page. Pickers (attendance, payments, class bookings) use `GET /member-picker`, which returns every member but only name, number, email, photo and active plan: no phone, date of birth or gender.
- **Members export:** new routes `GET /exports/members` and `GET /exports/memberships`. They reuse the list controllers with `permission:members,view` plus the `members_export` middleware. When the switch is off they return `403 {code:"MEMBERS_EXPORT_DISABLED"}`.
- `/me` now includes `gym_access: {status, members_export_enabled}`.
- **Super-admin API:** `POST /super-admin/gyms/{id}/suspend {reason?}`, `POST …/reactivate`, `PATCH …/features {members_export_enabled}`, `GET …/control-events`. Suspending twice or reactivating an active gym returns 409.

## Gym-admin dashboard

- `app/dashboard/layout.tsx` renders `GymSuspendedScreen` **instead of** the dashboard when `/me` reports a suspension. Every `/dashboard/*` URL goes through this layout, so typing a URL can't get around it. The screen offers sign-out, and for the owner, any outstanding CLBY invoice with "I have paid" (no snooze).
- `GymAccessWatcher` re-checks `/api/gym-access` every 60s, on window focus, and after any `/api/*` 403. It refreshes the route when the status or the export switch changes, so suspension and reactivation apply without a reload.
- The Export buttons (Members list and Memberships tab) are hidden when export is off. Both exports now read their rows through `/api/members/export` and `/api/memberships/export`, which hit the gated backend routes.

## Mobile (gym_mobile_flutter) — needs a new app build

Existing builds have no global handler for these codes. Under a suspension they show per-screen error messages, but the backend still blocks all data and actions. The new code:

- `ApiService` flags `GymSuspension` on any `403 GYM_SUSPENDED`. `/api/me` sets or clears it from `gym_access`. `/me` is re-read on app resume.
- `GymSuspensionGate` (the `MaterialApp.router` builder) covers every route with a blocking screen that offers only **Retry**, **Sign out** and **Delete account** (inline confirm, since the gate sits above the Navigator). It can't be dismissed, and back gestures and deep links can't get past it.
- New l10n keys: `gymSuspendedTitle`, `gymSuspendedMessage` (en/ar).

## Known limits

- Export blocking covers the export paths and stops one-request bulk dumps. A determined user could still page through the list 100 rows at a time, or read names and emails from the picker list, i.e. copy what they're allowed to see.
- Not included (unrelated exports): payments CSV, expenses, service logs, analytics, sales.
- Users belong to one gym (`profiles.gym_id`), so there is no gym switcher to offer. Suspension never touches the account itself.
- The coach app (`coaches_mobile_flutter`) is blocked server-side but has no dedicated suspension screen yet.
- No push/real-time propagation exists. Dashboards pick up changes on their next poll, focus or request; apps pick them up on their next request or resume.
