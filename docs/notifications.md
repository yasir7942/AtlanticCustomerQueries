# Mobile notifications (Atlantic Chat)

The Inquiry Manager also sends **Atlantic Chat** mobile alerts. When a customer writes on WhatsApp,
every staff member who can see that chat in Whatomate gets a push alert on their phone, even when
the app is closed. This replaces the separate `notification-service-php` (PostgreSQL) service:
the same logic now runs inside this application, on MySQL, under this application's sign-in.

```
Customer ──WhatsApp──► Whatomate (whatsapp.atlantichealthline.com)
                           │ webhook "message.incoming", signed with the organization's secret
                           ▼
          AtlanticCustomerQueries (order.atlantichealthline.com, Hostinger)
            POST /api/notifications/v1/webhooks/whatomate/{webhook_id}
            1. check signature  2. store event (MySQL)  3. reply 202
            4. right after replying: ask Whatomate who may see the chat (API key),
               send one alert per phone through Expo  ──► FCM / APNs ──► phones
            cron every minute: retries, delivery receipts, clean-up

Phone (Atlantic Chat app) ── sign in with Whatomate email + password ──► Whatomate
      └─ POST /api/notifications/v1/devices  "Authorization: Bearer <Whatomate session>"
         ──► this app asks Whatomate GET /api/me who it is, then stores the phone's push token
```

## Who signs in where

| Person | Signs in to | Used for |
|---|---|---|
| Staff with the phone app | **Whatomate** (email + password, inside the app) | Chats and alerts |
| Developer / Director | **This application** (existing login, unchanged) | Mobile App Notification menu in the admin panel |

Phones never sign in to this application. The phone sends its current Whatomate session with each
registration call; this application forwards it only to `NOTIFY_WHATOMATE_URL/api/me` to learn the
user, and never stores or logs it.

## Mobile App Notification menu

| Page | Developer | Director | User |
|---|---|---|---|
| Overview (alerts in 24 h, phones, cron and credential status) | view | view | – |
| Organizations (webhook URL, signing secret, Whatomate API key, alert content, masking) | manage | view | – |
| Phones (who is registered; stop alerts; test alert) | manage | view | – |
| Deliveries (per message: sent / waiting / failed / not sent, with reasons) | view | view | – |
| Issues (Firebase/Expo credential problems) | resolve | view | – |
| Setup (checklist of `.env` values, cron command, app setting) | view | view | – |

Message text, push tokens, API keys and secrets are never shown on these pages. Changes are written
to the Audit log (`notify.*` actions).

## Setup on Hostinger (order.atlantichealthline.com)

1. **Upload** the updated application (see `docs/deployment-hostinger.md`, "Updating"): the new
   `src/Notifications/`, `src/Controllers/NotificationController.php`, `templates/notifications/`,
   `bin/notifications.php`, `database/`, and `public/` (changed `index.php` and `assets/app.css`
   go to `public_html/`). There are no new Composer packages, but new classes were added, so
   rebuild the autoloader once: `composer install --no-dev --optimize-autoloader` on your PC, then
   upload `vendor/`.
2. **Settings** in `inquiry-app/.env` (see `.env.example`, section "Mobile notifications"):
   ```
   NOTIFY_WHATOMATE_URL=https://whatsapp.atlantichealthline.com
   NOTIFY_ENCRYPTION_KEY=<output of: php bin/notifications.php key:generate>
   NOTIFY_EXPO_ALLOWED_PROJECT_IDS=<EAS project ID of the app>
   ```
   Keep a copy of `NOTIFY_ENCRYPTION_KEY` in your password manager. Without SSH, run
   `php bin/notifications.php key:generate` on your PC and paste the line.
3. **Tables**: SSH `php bin/migrate.php`, or phpMyAdmin → Import `database/notifications-mysql.sql`
   (adds seven `notify_*` tables, changes nothing else). Take a backup first.
4. **Cron job** (hPanel → Advanced → Cron Jobs → Custom, every minute `* * * * *`):
   ```
   /usr/bin/php /home/<user>/domains/order.atlantichealthline.com/inquiry-app/bin/notifications.php cron
   ```
   The exact path is shown on Notifications → Setup.
5. **Each Whatomate organization** (Notifications → Organizations → Add organization):
   - In Whatomate, as an Admin of that organization: Settings → API Keys → create a key (`whm_…`).
   - Paste the Whatomate organization ID and the API key; choose the name shown in alerts.
   - Copy the webhook URL and the signing secret (shown once). In Whatomate: Settings → Webhooks →
     Add, event **message.incoming**, paste both, save, **Test**. The organization page then shows
     "Last test" with the time.
   - Press **Check connection**: it lists how many members Whatomate returned.
6. **Whatomate roles**: staff who should get every alert need `chat:read` **and** `contacts:read`
   in that organization. Agents without `contacts:read` get alerts only for chats assigned to them.
7. **Mobile app**: build with `EXPO_PUBLIC_NOTIFY_URL=https://order.atlantichealthline.com/api/notifications`
   (already the default in `mobile-app/eas.json`).
8. **Check**: `https://order.atlantichealthline.com/api/notifications/v1/health` returns
   `"status":"ok"` once the cron job has run.

## Moving from the former notification-service-php

No table data has to be copied from PostgreSQL: phones re-register by themselves when the updated
app starts, and the old queue only held short-lived alerts. To keep the existing Whatomate webhooks
(same webhook id and secret):

```
php bin/notifications.php organizations:import /path/to/old/organizations.json
```

Then in Whatomate change each webhook's URL host from `whatsapp.atlantichealthline.com/api/atlantic-chat`
to the URL printed by the command (the secret stays the same). Stop the old service and its
systemd worker afterwards.

## Command line

```
php bin/notifications.php cron [--verbose]          per-minute cron job
php bin/notifications.php status                    organizations, phones, queue, errors
php bin/notifications.php config:check              settings, tables, Whatomate and API keys reachable
php bin/notifications.php key:generate              new NOTIFY_ENCRYPTION_KEY
php bin/notifications.php test-push <installation>  test alert (phone must be in NOTIFY_TEST_PUSH_ALLOWED_INSTALLATIONS)
php bin/notifications.php webhook:sign <org-id> <payload.json>   signature for a local test webhook
php bin/notifications.php organizations:import <organizations.json>
php bin/notifications.php prune | run-once
```

## API (used by the phone and by Whatomate)

| Method | Path under `/api/notifications` | Auth | Notes |
|---|---|---|---|
| GET | `/v1/health` | none | Counts only; 503 when not configured, cron not running or backlog > 5 min |
| POST | `/v1/devices` | `Authorization: Bearer <whm_access>` | Body: `installation_id, expo_push_token, platform, expo_project_id, app_environment, app_version?, device_label?, preview_enabled` → `device_secret` |
| GET | `/v1/devices/{installation_id}` | Bearer | Status for the owner only |
| DELETE | `/v1/devices/{installation_id}` | Bearer or `X-Device-Secret` | Logout; works after the session expired |
| POST | `/v1/webhooks/whatomate/{webhook_id}` | `X-Webhook-Signature: sha256=<hmac>` | `message.incoming` → 202 queued; `test` → 200; duplicates → 200 |

Errors are `{"error": "<code>", "message": "..."}` (`session_required`, `session_invalid`,
`whatomate_unavailable` (503, never a logout), `invalid_signature`, `project_not_allowed`,
`rate_limited`, `not_configured`).

## What is stored (MySQL, `notify_*` tables)

| Table | Contents | Kept |
|---|---|---|
| `notify_organizations` | name, Whatomate org id, webhook id, **encrypted** secret and API key, alert options, webhook status | until removed |
| `notify_devices` | installation id, Whatomate user id/name/email, push token, platform, app version, SHA-256 of the device secret | inactive rows deleted after 90 days |
| `notify_events` | one row per incoming message: ids, account, type, short preview (name, phone, ≤240 chars text) | preview erased after 2 h, rows after 14 days |
| `notify_deliveries` | one row per alert per phone: state, attempts, Expo ticket, error code | with their event |
| `notify_provider_issues` | credential problems reported by Expo | until resolved |
| `notify_directory_cache` | Whatomate member ids and permission names, 30 s | 30 s |
| `notify_runtime` | last cron run, last clean-up | – |

Media URLs from Whatomate are never stored. Logs (`storage/logs/app-*.log`) contain ids and error
codes only: never message text, phone numbers, push tokens, sessions or secrets.

## Troubleshooting

| Symptom | Check |
|---|---|
| Notifications pages show "not fully configured" | The listed `.env` values (Setup page). |
| Organization shows "Rejected … (invalid_signature)" | The secret in Whatomate differs: rotate it here and paste the new one into Whatomate. |
| "Waiting for first webhook" | Whatomate webhook URL/event; press Test in Whatomate; Hostinger firewall must allow POST. |
| Deliveries "Could not check recipients" | Organization → Check connection (API key expired, or not created by an Admin). |
| Deliveries "Not sent · not_eligible" | The staff member's Whatomate role lacks `contacts:read` and the chat is not assigned to them. |
| Phone missing on the Phones page | App notifications permission; app built with the right `EXPO_PUBLIC_NOTIFY_URL` and an EAS project listed in `NOTIFY_EXPO_ALLOWED_PROJECT_IDS`. |
| Issues page: `InvalidCredentials` / `MismatchSenderId` | Upload the Firebase FCM v1 key to Expo again (`eas credentials`); the Firebase project must match `google-services.json`. |
| Overview: cron never ran | The hPanel cron command path; run it once over SSH with `--verbose`. |
| Alerts arrive late | Without the cron job, retries wait for the next webhook. Check the cron job. |

## Two-phone test (operator-run, real accounts)

Use two Android phones with the preview build, two Whatomate staff accounts (A in organizations 1
and 2, B only in organization 2) and a test WhatsApp number.

1. Setup page shows every item OK; health endpoint returns `ok`.
2. Sign in on phone A and phone B; allow notifications. Both appear under Phones.
3. Developer: "Send test alert" to phone A (listed in `NOTIFY_TEST_PUSH_ALLOWED_INSTALLATIONS`) → it arrives.
4. Message organization 2 from WhatsApp → both phones alert with "Org 2 · sender".
5. Message organization 1 → only phone A alerts.
6. Phone A is viewing organization 1; tap the organization 2 alert → the app switches and opens that chat.
7. Lock phone B, message again → alert on the lock screen; with previews off in the app → neutral text.
8. Reply from the alert on phone A → the reply goes out from the same WhatsApp business number.
9. Sign out on phone B → Phones shows it inactive; new messages do not reach it.
10. In Whatomate remove B from organization 2 → next message does not reach phone B (within 30 s).
11. Deliveries shows each message with "Sent"/"Delivered to Google/Apple" per phone.
12. Rotate an organization's secret without "stop immediately" → messages keep alerting; paste the new
    secret into Whatomate → still alerting.
13. Turn on airplane mode on phone A for 2 minutes, send a message, turn it off → the alert arrives
    (or, after 30 minutes, is not sent because it is too old).
14. Audit log lists the organization, rotation and test-alert actions.
