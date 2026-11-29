# Backend fix list v3 (26 Nov 2026) — status

Source: `RAHA_Backend_Fix_List_v3.pdf`. All items were handled in code in this repository only; **nothing has been deployed**. The server needs the new code, `php artisan migrate`, and (for item 1) the repair command below.
Backend tests after the changes: 342/342 passing.

## Deploy steps on the server
1. Pull the code, then `php artisan migrate --force` (adds `services.description_en`, fills seeded English service/role names only where they are empty).
2. `php artisan raha:demo-accounts --force --create-missing` — repairs the **seeded demo accounts** (item 1, 18). Add `--only=auditor,social` to limit it. Run it only on a demo/UAT database; it sets the known demo password.
3. Make sure the server `.env` either omits `RAHA_FRONTEND_ORIGINS` (new defaults apply) or lists `https://raha.careconnectksa.com`, `https://www.raha.careconnectksa.com` and `http://localhost:8080` (item 19). Then `php artisan config:clear`.

## Items

| # | Result | What changed / why |
|---|---|---|
| 1 | Fixed | Root cause: seeded `passwordChangedAt` dates for auditor (Aug 16) and social (Aug 6) were older than the 90-day expiry, so their password was **expired**, not wrong. Seeder now caps demo password age at 30 days. `raha:demo-accounts` repairs existing databases (password, `must_change_password`, expiry, lock). |
| 2 | Fixed | A new request never saves an empty city/national ID: the profile city fills a blank city; for "myself" a blank ID is copied from the profile. For a family member only the city is borrowed, never the owner's ID. |
| 3 | Fixed | Finance and executive rejections now save `rejectReason` on the request (same field the manager path uses); the beneficiary view already exposes it. |
| 4 | Fixed | Saving a split (without a quotation) and approving it now refuse a provider that is inactive, does not offer the service or does not cover the city (422, same rule as quotation invitations). |
| 5 | Fixed | `start_service` requires `verificationCode`; missing or wrong → 422. Requests scheduled before codes existed (no stored code) are not blocked. |
| 6 | Fixed | A visit cannot be completed before its scheduled time, nor with a completion time earlier than the schedule (5-minute clock tolerance). |
| 7 | Fixed | For multi-visit services the letter quantity defaults to the approved visits and a different value is refused (issue and replace). Other services keep the entered quantity. |
| 8 | Fixed | The letter document falls back to the **current** settings when the issued letter has blanks: signatory name/title and validity (finance configuration), organisation address/phone/email. The values themselves still have to be entered in Settings / Finance configuration; nothing is invented. |
| 9 | Fixed | A provider's free-text note on schedule / finish is ignored (not refused). Staff without the internal-note permission still get 403. |
| 10 | Fixed | The "coordinating delivery" note is no longer returned once the request is delivered, in finance review, archived or not accepted. |
| 11 | Fixed | `GET /public/services` includes `nameEn` and `descriptionEn`. |
| 12 | Fixed | English names for all seeded services (wound care, doctor visit, medical devices …) and readable English role names; wallets already had names. Existing databases are filled by the migration only where empty. Saving an English name for a service already worked (`nameEn`); `descriptionEn` is new. |
| 13 | Not done (decision) | Translating every validation/server message is a large change; the API returns Arabic text plus, where available, a stable `code`. Needs a decision: Accept-Language catalogue vs. error codes for the frontend to translate. |
| 14 | Verified | Locally `GET /auth/me` without a token, with a bad token or with an empty bearer returns **401 JSON** (`code: UNAUTHENTICATED`); covered by a test. If the live server still returns 500, it is an environment issue (check `storage/logs/laravel.log`, `APP_KEY`, cache/session tables and `php artisan optimize:clear`). |
| 15 | Confirmed, unchanged | The executive role has no `beneficiaries.view` in the seed, so 403 is the current rule. Grant it only if the business wants it. |
| 16 | Confirmed, unchanged | A returned request is visible to roles that can access the stage it was returned from; the medical specialist does not for requests returned from the first review. Read-only history access would be a new rule, so it is left for a decision. |
| 17 | Documented | `provider` = PRV-0005, `provider2` = PRV-0001, `provider3` = PRV-0006 (see UAT_HANDOVER.md). Renaming would change existing accounts and tests, so the mapping is documented instead. |
| 18 | Fixed / documented | The seed already has the `relations` user (`raha:demo-accounts --create-missing` adds it to an existing database). `GET /auth/dev/accounts` exists but is deliberately **404 outside dev mode**. |
| 19 | Fixed | Default allowed origins now include the live site and `www`, plus localhost. A server `.env` value overrides the default. |
| 20 | Confirmed, made configurable | Auth endpoints allow 20 requests per minute per IP. Offices behind one IP can hit it, so it is now `RAHA_AUTH_RATE_LIMIT` (default unchanged). |

## Product decisions still open (not implemented)
- Authorization letter quantity for a replaced letter: now defaults to the approved visits (implemented as above); confirm that is the wanted rule.
- One-time services: block start/finish before the appointment date? (Only visits are blocked today.)
- Verification code: hide from staff? Require it for every visit of a multi-visit service? (It is required once, at service start.)
- Whether the finance ledger is official so the "demo" notices can go; whether `POST /uploads` stores file content (it does store files; the notice wording is a frontend/business matter).
- Only the healthcare manager can set approved visits and issue letters (the accountant gets 403) — confirm.

## Also fixed while running the tests
- The seeded demo quotation round had a fixed deadline (23 Nov) and expired on its own, failing a dashboard test as time passed; the seeder now keeps it open at least 14 days from seeding.
