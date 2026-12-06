# CarYard security review (Sprint 14)

A review of the app against the TDD's security and privacy section before full release. Each item
says what was checked, what was found and what changed. Tests that cover an item are named so the
checks keep running in CI.

## Summary

| Area | Status | Notes |
| --- | --- | --- |
| Tenancy (lot A can't reach lot B) | OK | `BelongsToLot` scope + `lot.member` + scoped bindings; a tenancy test for every seller-owned model (tests `*Tenancy*`, `VerificationTest`, `InspectionTest`, `ReviewTest`, `SocialPostTest`, `ImportTest`). |
| Authentication | Fixed | Phone OTP hashed, attempt/send limits, session regenerated on login. **New:** admin two-step sign-in (TOTP) — `SecurityTest`. Optional passwords (bcrypt, 8+ with letters and numbers, current password to change/remove, per-account lockout, one generic failure message, constant-ish timing with a dummy hash) and Google OAuth (state checked by Socialite, links by email only when Google verified it, a Google ID can't be moved between accounts). Email password reset uses Laravel's broker (hashed tokens, 60-min expiry, single use, 60-s throttle, no account enumeration) and rotates the remember token. Changes are audit-logged and notified — `PasswordSignInTest`, `PasswordResetTest`, `GoogleSignInTest`. |
| Authorisation | OK | Policies per model for sellers; the Filament panel is admin-only and authorises by role (`AdminsOnly`). `Impersonation` is audit-logged at both ends and every action in between carries `impersonator_id`; admins can't log in as admins or closed accounts, and signing out during it returns to the admin. |
| Security headers | Fixed | **New** `SecurityHeaders` middleware: CSP with per-request nonces, HSTS, `X-Frame-Options: DENY` (mini-site embeddable), `nosniff`, `Referrer-Policy`, `Permissions-Policy`. |
| Cookies and HTTPS | Fixed | Session cookie `secure` by default in production; `TRUSTED_PROXIES` so HTTPS is detected behind Caddy/Cloudflare. HttpOnly and SameSite=Lax already set. |
| Uploads | OK | Size and MIME checked; photos re-encoded to WebP (drops EXIF GPS and embedded payloads); private files (CAC documents, trade-in photos, receipts, inspection PDFs, imports) on the private `local` disk behind signed, short-lived links. |
| Payments | OK | CarYard takes no buyer money for cars (buyers pay lots directly), so only lots' own payments (subscriptions, spotlights, promotions) go through Paystack: signature check, server-side re-verification, idempotent webhooks, amounts from the database. Lots' bank details are owner-only, audit-logged, and every change is notified to the owner and managers — `BankAccountTest`. |
| Webhooks | OK | Paystack (HMAC-SHA512) and finance partner (HMAC-SHA256, `hash_equals`) refuse unsigned calls — `FinanceTest`. |
| Injection | OK | No user input reaches raw SQL: every `selectRaw`/`orderByRaw` uses constants; the distance maths casts to float and formats with `%F`. Form Requests / `validate()` everywhere; no `$request->all()` into models. |
| XSS | OK | Vue escapes output; the only `v-html` is Laravel's own pagination labels. JSON-LD is printed through `StructuredData::encode()` with `JSON_HEX_TAG` — `SeoTest`. PDFs escape through Blade. |
| Secrets | OK | Environment only. Social tokens, finance applicant details and 2FA secrets are encrypted at rest (`encrypted` casts) — `SocialPostTest`, `FinanceTest`. |
| Rate limiting | OK | OTP, booking, offers, reports, messages, search, shares, finance (5/hour), imports, 2FA (5 tries / 5 min). |
| Privacy (NDPA) | Fixed | **New** account deletion: closes now, anonymised after 30 days (`accounts:anonymise`); a seller's own sales records stay, as the seller is the data controller. Buyer location is never stored (saved searches drop distance). Finance data is only sent with explicit consent. |
| Audit log | OK | Money, statuses, staff, moderation, plans, impersonation, 2FA and social connections. |

## Details and decisions

### Content Security Policy
`default-src 'self'`; scripts from self, a per-request nonce (Vite tags and Ziggy's `@routes`) and
Google Maps; styles allow `'unsafe-inline'` because Vue binds inline `style` attributes (brand
colours) — script injection is still blocked. Images from self, data/blob, Google Maps and the media
CDN (`R2_MEDIA_URL`); `connect-src` adds the R2 upload endpoint and Reverb. Paystack checkout is a
full-page redirect, so it needs no script access. `frame-ancestors 'none'`, except `/l/{lot}` and
custom domains, which lots may embed.

The CSP is **on in production** (`LOTLINK_CSP`) and off elsewhere, because `npm run dev` serves
scripts from Vite's own port. The Filament admin (`/admin`, `/livewire`) is excluded from the CSP:
Filament and Livewire rely on inline scripts. The admin is protected by login, 2FA and the other headers.

### Admin two-step sign-in
RFC 6238 codes (verified against the RFC test vector), 30-second steps with one step of drift,
8 single-use recovery codes stored hashed, 5 attempts per 5 minutes. Setup and challenge pages run
before the Filament panel. On by default in production (`ADMIN_2FA`).

### First admin and recovery without a terminal (added later)

On cPanel without a terminal, the cron job (`lotlink:auto-update`) creates the first admin from `ADMIN_EMAIL` /
`ADMIN_PASSWORD` (`EnsureFirstAdmin`: 12+ characters outside local, never a default). A corrected `ADMIN_PASSWORD` is applied
only while the admin's hash is still the one set from `.env` (remembered in `storage/app/first-admin-password`), so a password
changed in the app is never overwritten. An empty `storage/app/reset-admin-password` resets the password from `.env` and clears
TOTP, then is deleted; `storage/app/reset-admin-2fa` (empty = `ADMIN_EMAIL`, or an admin's email) clears only TOTP
(`ResetAdminTwoFactor`, audit-logged, sessions dropped). All need write access to the app's files or `.env`, which already means full control of the site, so
they add no new attacker capability. Keep `storage/` outside the web root (it is: the document root is `public/`).

### Things to do outside the code before launch
- Set `APP_DEBUG=false`, `APP_ENV=production`, and `TRUSTED_PROXIES` to your proxy.
- Serve only over HTTPS (Caddy does this, including on-demand certificates for custom domains using
  `/internal/domains/allowed` as the `ask` endpoint).
- Put Cloudflare or the load balancer's rate limiting in front of `/auth/*` as a second layer.
- Have the privacy policy and lot data-processing terms reviewed by a lawyer (TDD).
- Rotate the Paystack, Meta, Termii and finance-partner secrets from the staging values.
- Back up the database and the private disk daily; test a restore.

### Known limits (accepted for launch)
- Sanctum API (`/api/v1`, added later): bearer tokens expire after 90 days and are pruned daily; people can revoke them per phone; a password
  reset and account deletion revoke all. Seller endpoints reuse `lot.member` and scoped bindings (tenancy tests in `tests/Feature/Api`);
  output goes through presenters (no ids, costs or unmasked buyer numbers). Sign-in shares the OTP limits and the password lockout; API
  requests are limited per user (`API_RATE_LIMIT`).
- Filament admin has no CSP (see above).
- Duplicate-photo detection compares against other sellers' covers of the same make in PHP; fine for
  launch volumes, worth moving to a dedicated index past ~100k listings.

## Web push (added later)

- Subscriptions are per user and per browser (`push_subscriptions`, unique endpoint hash). An endpoint seen again moves to
  whoever is signed in; signing out deletes the device's subscription and the service worker unsubscribes the browser.
- Only `https` endpoints are accepted. Payloads are encrypted to the browser's keys (RFC 8291) and signed with our VAPID key;
  they carry the same text and link as the in-app notification, never costs, bank details or codes.
- Devices can be removed from Notification settings; account deletion and anonymisation delete them. Expired endpoints
  (404/410 from the push service) are deleted automatically — `PushNotificationsTest`.

## Flutterwave (added later)

- `/webhooks/flutterwave` accepts only the dashboard's secret hash in `verif-hash` (constant-time compare). That's a shared
  secret, not a body signature, so the handler never trusts the body: our payments go through `FulfilPayment` (re-verified,
  amount checked) and renewals are verified with `GET /transactions/verify_by_reference` before being recorded.
- Deliveries are stored with a unique body hash (handled once). Existing payments are verified, refunded and cancelled only with
  the provider that took them — `FlutterwaveTest`, `FlutterwaveGatewayTest`.
