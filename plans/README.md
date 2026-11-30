# Lakeside Hotel — Improvement Tasks

**Audit Date:** 2026-09-30  
**Commit:** `e52fe59`  
**Status:** Ready for implementation

---

## HIGH PRIORITY

### TASK-001: Add Missing Database Indexes
- **Status:** [x] Done — `2026_10_28_090000_add_booking_lookup_indexes`
- **Priority:** High
- **Effort:** S (Small)
- **Impact:** High — eliminates full table scans on booking lookups
- **Files:** `database/migrations/` (new migration)
- **Description:**
  Add indexes to columns used in WHERE clauses but currently unindexed:
  - `bookings.check_in` — used in `arrivingOn()`, `departingOn()`, `coveringDate()` scopes
  - `bookings.created_at` — used in `revenue()` metric query
  - `booking_items.room_type_id` — used in `AvailabilityService::availableRooms()`
  - `availability_blocks.starts_on` and `ends_on` — used in `overlapping()` scope (composite index)
- **Done when:** Migration created, indexes verified via `php artisan migrate` and query plan inspection
- **Corrections made while implementing:**
  - `booking_items.room_type_id` was **already indexed** — MySQL builds a btree for the foreign key (`booking_items_room_type_id_foreign`). An explicit index there would be a duplicate that only costs writes, so it was left out. This bullet of the audit was wrong.
  - The indexes on `check_in` and `created_at` would have been **dead weight**: `arrivingOn()`/`departingOn()` used `whereDate()` and `revenue()` used `whereDate('created_at')`, which wrap the column in `DATE()` and cannot use an index. Both now use a bare date / range. Verified by `EXPLAIN`: `ALL` + `key NULL` before, `ref`/`range` on the new index after.
  - `check_out` was added too — `departingOn()` and `coveringDate()` filter on it by the same argument.

---

### TASK-002: Fix N+1 in Admin Booking Detail
- **Status:** [x] Done
- **Priority:** High
- **Effort:** S
- **Impact:** High — reduces 20+ queries to 1 on booking detail page
- **Files:** `app/Http/Controllers/Admin/BookingController.php`
- **Description:**
  Line 250 triggers a separate query for each booking's guest stay count:
  ```php
  'stays' => $booking->guest->bookings()->count(),
  ```
  Fix: Eager load with `withCount('bookings')` on the guest relation, or use a subquery in the select.
- **Done when:** `stays` count is returned without triggering an extra query per booking
- **Correction:** the audit claimed 20+ queries. `detail()` renders **one** booking, so the honest saving is a single query, not twenty. The count now arrives via `withCount('bookings')` on the eager-loaded guest. Worth doing anyway: the figure would otherwise silently render `null` if the eager load were later dropped, so a test pins it.

---

### TASK-003: Fix N+1 in Homepage Dining Venues
- **Status:** [x] Done
- **Priority:** High
- **Effort:** S
- **Impact:** High — eliminates N+1 per dining venue on homepage
- **Files:** `app/Http/Controllers/Site/HomeController.php`
- **Description:**
  `diningVenues()` loads venues without eager loading menu items:
  ```php
  DiningVenue::query()->active()->get()
  ```
  Then calls `SitePresenter::diningVenue($venue, true)` which loads `menuItems()` per venue.
  Fix: Add `->with('menuItems')` to the query.
- **Done when:** Homepage loads with single query for venues + menu items
- **Correction:** the suggested `->with('menuItems')` would have **changed behaviour**. The presenter filtered to `available()`, so a plain eager load would have put sold-out dishes back on the homepage. Added an `availableMenuItems` relation carrying the same filter and eager loaded that. Measured: 3 venues now cost **1** menu query (was 3), and the query still carries `is_available = ?` scoped to all three ids.

---

### TASK-004: Extract Duplicate Outstanding Balance Logic
- **Status:** [x] Done — `Booking::outstandingTotal()`
- **Priority:** High
- **Effort:** S
- **Impact:** Medium — removes code duplication, single source of truth
- **Files:** `app/Http/Controllers/Admin/BookingController.php`, `app/Support/HotelMetrics.php`, `app/Models/Booking.php`
- **Description:**
  Outstanding balance calculation is duplicated in:
  - `BookingController::outstanding()` (line 285-295)
  - `HotelMetrics::outstanding()` (line 173-185)
  Fix: Extract to a static method on `Booking` model (e.g., `Booking::outstandingBalance()`).
- **Done when:** Both callers use the shared method; no logic duplication remains
- **Constraint honoured:** the per-booking clamp (`max(total - amount_paid, 0)` each, then a floor of zero on the sum) was preserved. A tidier-looking `SUM(total - amount_paid)` in SQL would let an overpayment on one booking cancel out another guest's debt and report less than is owed.

---

### TASK-005: Add Tests for Admin Booking Lifecycle
- **Status:** [x] Done
- **Priority:** High
- **Effort:** M (Medium)
- **Impact:** High — protects critical state machine from regressions
- **Files:** `tests/Feature/Admin/BookingManagementTest.php` (extend existing)
- **Description:**
  The booking lifecycle state machine (`BookingLifecycle`) has no test coverage for:
  - Confirm a pending booking
  - Cancel a booking (with/without reason)
  - Check-in a confirmed booking
  - Check-out a checked-in booking
  - No-show marking (before/after arrival date)
  - Invalid transitions (e.g., confirm a cancelled booking)
  Follow existing test patterns in `BookingEngineTest.php`.
- **Done when:** All lifecycle transitions and edge cases have passing tests
- **What was actually missing:** most of this list was **already covered** — confirm, cancel with reason, check-in, check-out, no-show both sides of the arrival date, and the blanket refusal map all had tests. Added the genuine gaps: cancelling with no reason, confirming a cancelled booking, and cancelling a guest already in house. Also pinned the guest stay count so TASK-002 cannot silently regress to `null`.

---

## MEDIUM PRIORITY

### TASK-006: Fix N+1 in ResourceController Media Loading
- **Status:** [x] Done
- **Priority:** Medium
- **Effort:** S
- **Impact:** Medium — reduces queries on CMS content lists
- **Files:** `app/Http/Controllers/Admin/ResourceController.php`
- **Description:**
  `mediaFor()` iterates records and loads media separately per record per collection:
  ```php
  foreach ($records as $record) {
      $collections[$collection] = $record->getMedia($collection)
  ```
  Fix: Use Spatie's `loadMedia()` on the collection, or eager load media before iterating.
- **Done when:** CMS index pages load media with minimal queries
- **Measured:** on `/admin/content/dining-venues`, media queries went from **3** (one per record) to **1** — `select * from media where model_id in (1, 2, 3)` — and total queries from 5 to 3. The fix is `with('media')` on the index query; Spatie's `getMedia()` reads the loaded relation and only falls back to querying when it is absent. Both sides now go through `carriesMedia()`, which also checks the trait exists, because `with('media')` throws on a model that never got it.

---

### TASK-007: Optimize ResourceController Move Operation
- **Status:** [x] Done
- **Priority:** Medium
- **Effort:** M
- **Impact:** Medium — improves CMS performance for large lists
- **Files:** `app/Http/Controllers/Admin/ResourceController.php`
- **Description:**
  `move()` loads ALL records to reorder two:
  ```php
  $ordered = $definition->model::query()->orderBy(...)->get()->all();
  ```
  Then saves every record after swapping. For 100+ items, this is wasteful.
  Fix: Use database-level position swapping or only update affected rows.
- **Done when:** Move operation only updates necessary rows
- **Implemented, with a complication the task did not anticipate:** `sort_order` is `unsignedSmallInteger` defaulting to **0**, so every freshly created record ties with every other one. Exchanging two equal numbers changes nothing, and the move would have failed silently. `move()` now finds its neighbour by `(sort_order, id)` — so a tie still has exactly one defined neighbour — and exchanges the two values, which is two writes instead of one per row. Only when the two values are equal does it fall back to numbering the list. A test asserts the two-write path; another pins the tie path.

---

### TASK-008: Cache Hotel Settings
- **Status:** [x] Done — `Setting::values()`, 2026-11-18
- **Priority:** Medium
- **Effort:** S
- **Impact:** Medium — reduces database queries on every page load
- **Files:** `app/Models/Setting.php`, `app/Support/SitePresenter.php`
- **Description:**
  `Setting::value()` is called on every request for hotel configuration (currency, rates, contact info). Each call hits the database.
  Fix: Cache settings with `Cache::remember()`, invalidate on update in the CMS.
- **Done when:** Settings are cached; CMS edits invalidate cache
- **Measured:** `SitePresenter::settings()` on its own issued **6** queries — one pluck of the table, then five more from `Tax` asking for the two rates, their sum and the "show separately" flag, each through `Setting::value()`. Three bare `value()` calls cost 3. Now the table is plucked once and held: **1** query on a warm request, **0** for every later read in the same request, and 3 on the very first request after a cache clear (cache read, pluck, cache write).
- **Correction:** the audit's fix, taken literally, would have **moved the problem rather than solved it**. `CACHE_STORE` is `database` on this host, so a `Cache::remember()` per `value()` call is still one query per call — six settings-table reads would have become six cache-table reads. The cache is therefore paired with an array held for the life of the application instance, keyed to the container so a test or a worker that swaps applications cannot inherit the previous one's settings.
  - Invalidation is model events (`saved`, `deleted`) plus `Setting::flushCache()` for anything writing through the query builder. The TTL of an hour is a backstop for a row changed by hand in SQL, not the mechanism.
  - One operational consequence, written into `DEPLOYMENT.md`: a migration that changes a setting must be followed by `php artisan cache:clear`, because query-builder writes fire no event.

---

### TASK-009: Eager Load Room Counts in SitePresenter
- **Status:** [x] Done — `withCount('rooms')`, 2026-11-18
- **Priority:** Medium
- **Effort:** S
- **Impact:** Low-Medium — reduces queries on room detail pages
- **Files:** `app/Support/SitePresenter.php`, `app/Http/Controllers/Site/RoomController.php`
- **Description:**
  `roomType()` calls `$roomType->rooms()->count()` when `$withDetail = true`, triggering a COUNT query per room type.
  Fix: Use `withCount('rooms')` in controllers that pass `$withDetail = true`.
- **Done when:** Room detail pages don't trigger extra COUNT queries
- **Measured:** the audit called this a room-detail problem; the listing was the
  worse case, because it passes `$withDetail = true` for every category.
  `/rooms`: **24 queries → 17**, with the seven per-category COUNTs replaced by
  one counting subquery inside the query that lists them. `/rooms/{slug}`
  (one category plus three suggestions): **15 → 12**. Seven categories, one
  `count(*)` in total, asserted in `PublicPagesTest`.
- **Note:** the presenter still falls back to `rooms()->count()` when the
  attribute is absent, so a future caller that forgets `withCount` prints the
  right figure rather than nothing - it costs a query and the test above catches
  the drift. `rooms_count` is declared on `RoomType`'s docblock for Larastan.

---

### TASK-010: Write Tests for Settings/Profile Updates
- **Status:** [x] Done — 2026-11-18
- **Priority:** Medium
- **Effort:** S
- **Impact:** Medium — protects auth-related user flows
- **Files:** `tests/Feature/Settings/` (new test file)
- **Description:**
  Profile update and settings changes have no test coverage:
  - Profile update (name, email, phone)
  - Email change requires re-verification
  - Two-factor enable/disable
  Follow patterns in existing `ProfileUpdateTest.php` and `SecurityTest.php`.
- **Done when:** Settings/profile flows have passing tests
- **Correction — two of the three bullets were already covered, and one describes
  a form that does not exist:**
  - *Profile update, email change re-verification, account deletion, password
    change, password confirmation* were all already tested in
    `ProfileUpdateTest.php` and `SecurityTest.php` before this task. What was
    missing there was the refusals: a duplicate address, a blank name, a guest.
    Those are added.
  - *Phone* is not on the self-service profile form at all. It belongs to staff
    accounts (`StoreUserRequest`/`UpdateUserRequest`) and to guest bookings, and
    `PhoneValidationTest` covers both, including normalisation and the message.
    Nothing to test on `profile.update`, so nothing invented.
  - *Two-factor* was the genuine hole: nothing exercised enable, confirm or
    disable, so a switch that failed to clear the secret on the way out would
    have shipped silently. That is now covered end to end, including the
    password-confirmation gate.
- **Coverage added:** 5 tests (2 two-factor, 3 profile refusals).

---

## LOW PRIORITY

### TASK-011: Add Rate Limiting to Payment Webhook
- **Status:** [x] Done — `throttle:60,1`, 2026-11-18
- **Priority:** Low
- **Effort:** S
- **Impact:** Low — prevents abuse of public webhook endpoint
- **Files:** `routes/web.php`
- **Description:**
  The PayChangu webhook endpoint has no rate limiting. While it validates signatures, rate limiting would prevent brute-force signature attempts.
  Fix: Add `throttle:` middleware to the webhook route.
- **Done when:** Webhook endpoint has rate limiting
- **Correction:** it is not signature brute force. The signature is an HMAC-SHA256
  against a server-side secret - there is nothing to guess, only to be spent.
   What the open endpoint actually costs is a `payments` lookup on every request,
  and a gateway call for every reference that resolves: capacity, not secrecy.
  - Limit: **60 a minute per caller**, which is far above one-notification-per-payment
    and far below what makes a flood worth starting.
  - A throttled request is not a 200, so PayChangu retries on its normal
    half-hour schedule, by which time the bucket has emptied. The limit cannot
    silently swallow a real payment.
  - Test: 60 bad-signature posts answer 401, the 61st answers 429 - proving the
    middleware sits in front of the signature check rather than behind it.

---

### TASK-012: Improve Search Index Usage
- **Status:** [ ] Pending
- **Priority:** Low
- **Effort:** M
- **Impact:** Low — relevant at scale (1000+ guests/users)
- **Files:** `app/Models/User.php`, `app/Models/Guest.php`
- **Description:**
  Search scopes use `LIKE %term%` with leading wildcard, preventing index usage:
  ```php
  ->where('name', 'like', "%{$term}%")
  ```
  For production scale, consider full-text indexes or a search service (Laravel Scout).
  Note: Acceptable for current scale; defer until guest count exceeds 1000.
- **Done when:** Search uses indexes or external search service (if needed at scale)

---

### TASK-013: Add CMS Resource Controller Tests
- **Status:** [x] Done — four edge cases added, 2026-11-19
- **Priority:** Low
- **Effort:** S, not M — see below
- **Impact:** Medium — protects generic CMS layer
- **Files:** `tests/Feature/Admin/ContentManagementTest.php` (extend existing)
- **Description:**
  The generic `ResourceController` serves 17 content types but has minimal test coverage. Add tests for:
  - CRUD operations via the generic routes
  - Permission enforcement per resource type
  - Media upload/destroy
  - Publish toggle
  - Sort order operations
- **Done when:** CMS resource operations have passing tests
- **Correction — the file already held 21 tests covering every bullet:**
  listing and create/edit forms for every type in the registry, unknown type as
  404, hub filtering by permission, module mismatch refused, guest refused, field
  round-trip, slug generation and collision, four reorder cases including both
  ends of the list and duplicate sort values, publish across three different
  publish columns, "not publishable" as 404, delete, upload/replace/remove, and an
  undeclared collection refused. The audit's "minimal coverage" was wrong.
- **What was actually missing, and is now covered (4 tests):**
  - a non-image posted as a cover — `image` rule never exercised;
  - an image past `max:8192` — the size ceiling never exercised;
  - destroying a media id through a *different* record — `$record->media()->find()`
    is the guard that stops one record's photo being deleted from another's form,
    and nothing proved it;
  - a move direction other than up/down — the route is public to any signed-in
    editor and the UI hides the rest.

---

### TASK-014: Pin the Booking Email Test That Flaked Once
- **Status:** [x] Done — root cause found, 2026-11-19
- **Priority:** Low
- **Effort:** S
- **Impact:** Low — one assertion in the suite is not trustworthy yet
- **Files:** `tests/Feature/Mail/BookingEmailsTest.php`
- **Description:**
  `the guest's confirmation reads as a letter, not a data dump` failed once at
  line 51 on a full run (516 passed, 1 failed, 3131 assertions), then passed on
  the next identical run (517 passed, 3135 assertions) and passes on its own.
  Something in it depends on order or on the clock, and neither is pinned.
  Two suspects, both cheap to remove:
  - `Booking::query()->with(...)->firstOrFail()` picks a seeded booking with no
    `orderBy`, so it takes whatever the database returns first.
  - The seeder builds stays relative to `now()`, so the total it stores can
    change shape across a day boundary (a stay that gains or loses a weekend
    night), which is when the failing run happened.
  Fix: order the booking selection explicitly, and assert against the value the
  letter actually printed rather than one recomputed beside it.
- **Done when:** the file runs green ten times in a row, in suite and alone
- **Root cause, found by reading the line rather than by resampling:** line 51
  is in *the desk's copy* test, and it compared the rendered letter against the
  **raw** guest name. The letter escapes its variables, so any guest called
  O'Brien renders as `O&#039;Brien` and the assertion misses. Whether the run
  passed depended on which booking `first()` happened to return - which is real
  guest data from the seeder, not a fixture. Both halves are now fixed:
  - the selection is ordered by `id`, so the same booking is tested every run;
  - the assertion compares against `e(...)`, the same escaped string the letter
    contains. The price assertion uses `Money::format()` for the same reason.
  A regression test seals it: a guest renamed to `O'Brien Mwale` must still
  arrive in the desk's copy.
- **Evidence:** 9 tests / 39 assertions in the file, 10 consecutive green runs
  standalone (0 failures), plus a full-suite run. The clock and the seeder were
  innocent; the comment above records that so the next reader does not re-derive
  it from the failure time.

---

## DIRECTION (Future Considerations)

### DIR-001: Add Event Dispatching to Booking Lifecycle
- **Status:** [ ] Deferred
- **Priority:** Future
- **Description:**
  Consider dispatching events from `BookingLifecycle` for:
  - Audit logging (who changed what and when)
  - Notification triggers (email/SMS on status changes)
  - Integration hooks (channel manager, revenue management)
  This would decouple side effects from state transitions.

### DIR-002: Document CMS Resource Registry Contract
- **Status:** [ ] Deferred
- **Priority:** Future
- **Description:**
  The `ResourceRegistry` and `ResourceDefinition` classes power the generic CMS. Consider:
  - Adding type-safe field definition helpers
  - Documenting the registration contract for new content types
  - Adding integration tests that verify the full CMS workflow

---

## Execution Notes

- **Dependency:** TASK-001 (indexes) should land first — other performance fixes benefit from it
- **Dependency:** TASK-004 (extract logic) should precede TASK-005 (tests) to avoid testing duplicated code
- **Verification:** Run `php artisan test --compact` after each task
- **Formatting:** Run `vendor/bin/pint --dirty --format agent` after PHP changes
- **Types:** Run `composer phpstan` (Larastan, level 7). `php artisan types:check` **does not exist** — `npm run types:check` is the TypeScript check and a different tool.

### Pass log

**2026-10-28 — all five high-priority tasks.** TASK-001 → TASK-005 complete.
Three of the audit's prescriptions were wrong or incomplete and were corrected
in place above (a redundant index, a behaviour-changing eager load, and an
overstated N+1). The remaining medium/low tasks were not touched.

Observation, out of scope: the public homepage still runs ~209 queries in total,
1 of which is now menu-related. The bulk is elsewhere (site sections, media) and
is a separate, larger job than anything on this list.

**2026-11-18 — TASK-008.** Settings are cached and held per request; six queries
per page load became one. As with the first pass, the audit's prescription was
incomplete on its own: on a database cache store, `Cache::remember()` per lookup
is still a query per lookup, so the cache needed a per-application array beside
it. Also noted above that a deploy which changes a setting through a migration
has to clear the cache, because those writes fire no model event.

The remaining medium tasks are TASK-009 (room counts), TASK-010 (settings/profile
tests) and then the low-priority four. TASK-009 is the last of the small
performance items and is the natural next one.

**2026-11-18 — TASK-009.** Room counts come from `withCount('rooms')`; the
listing's seven per-category COUNTs are one subquery now. Third time the audit
was right about the symptom and short on the scope: it described a room-detail
cost, but `/rooms` was paying it seven times over.

The last medium task is TASK-010: profile and security settings have no tests at
all, and they are the flows most likely to break silently - an email change that
skips re-verification, a two-factor switch that turns itself off.

**2026-11-18 — TASK-010.** Half the task was already done and a third of it was
describing something that does not exist. Profile refusals and the whole
two-factor cycle are now covered. Two-factor was the real gap: enable, confirm
and disable had no test between them, which is the one place a mistake leaves a
secret behind on an account the guest believes they have switched off.

That clears the medium list. What is left is the four low-priority items, and of
those TASK-011 (a rate limit on the payment webhook) is the only one with a
security edge.

**2026-11-18 — TASK-011.** The webhook is limited to 60 requests a minute per
caller. The audit called this defence against brute-forcing the signature; it is
not - an HMAC cannot be guessed, it can only be made expensive, and the expense
lands on the `payments` table. Worth saying plainly because a limit justified by
the wrong threat gets tuned by the wrong number later.

Three items left, all of them honestly low: search index usage at scale
(TASK-012), then TASK-013's CMS controller tests.

**2026-11-19 — TASK-014.** The flake was not the clock. The desk's letter test
compared the rendered HTML against the raw guest name, and the letter escapes
its variables - so a guest called O'Brien failed it, and whether that guest was
in the row `first()` returned was luck. Ordered the selection, compared against
the escaped string, and added a guest with an apostrophe as a standing case.

Worth noting the method: re-running the suite to gather evidence would have
taken half an hour and proved nothing, because the failure rate is a property of
the seed data. Reading line 51 - which the stack trace had already named - found
it in a minute. When a test is intermittent, the trace still points at the line;
the rarity is in the data, not in the location.

**2026-11-19 — TASK-013.** The CMS audit undercounted a file that already had 21
tests across all five of its bullets, so the "M" was really an S. The four tests
added are the ones nobody had exercised: a non-image as a cover, an image past
the size ceiling, a media id destroyed through the wrong record, and a move
direction that is not up or down. Each is a guard that exists in the controller
and had no test standing behind it.

Both lists are now clear except TASK-012, which is the only item left and is
deliberately deferred: `LIKE '%term%'` is fine at this size, and the fix wants a
decision about MySQL full-text against a sqlite test suite.

**2026-11-30 — media loading, and one label.** With the list empty, the homepage
was measured rather than guessed at: 69 queries, of which 46 were the media
table. Every card asked for its own images because none of the public
controllers eager-loaded them. Adding `with('media')` to the eight homepage
queries, the rooms controllers and the list pages takes it to **31 queries,
11 media** - one per content type instead of one per record.

A test guards the shape rather than the number: fewer than fifteen media queries
on the homepage. A new section will not fail the build; falling back to
per-record loads will.

Also renamed the hero's first button from "Book Your Stay" to "Book now", which
is what the header beside it has said since the navigation rework - two names
for the same action, on the same screen. Seeder, factory, component fallback and
a migration for rows already in the database.

**2026-11-30 — the 404 page.** While checking the deploy, a mistyped URL was
requested on the live site and came back as **one byte**: no header, no footer,
no link home, nothing that said whose site it was. Every old wedding link and
renamed room lands there.

A 404 for a browser is now `public/error` - inside the normal shell, with the
booking button still in the header and two ways out. The rule is narrow on
purpose: only `GET`, only non-JSON, and not for `admin/*` (staff get the plain
404, not the marketing shell), `build/*`, `bucket/*` or `storage/*` (a missing
asset is not a page). Everything else keeps the response it expects, and a
failed render falls back to the original rather than throwing on the way out.

The first run of the tests failed with "Unable to locate file in Vite manifest:
resources/js/pages/public/error.tsx" - a reminder that a new page is not usable
until the assets are rebuilt, which is why `public/build` ships in the same
commit.

**Same day — 419, the one that costs a booking.** Reading the error page's own
brief turned up a worse case than the 404. Sessions live two hours
(`config/session.php`), which is shorter than a real booking conversation: the
guest goes to find a passport, comes back, submits, and gets Laravel's stock
"Page Expired" page - no indication that nothing was charged, no route back to
the form.

`abort(419)` now renders the same page with copy written for it: nothing was
sent, nothing was charged, start again - the primary button goes back to
`/booking`, not the homepage. Verified through the kernel: `POST /booking`
returns 419 with `component public/error` and `status 419`; the test asserts the
prop rather than the English, so rewording the page will not break it.

**And 500, with one rule the others did not need.** A crash only gets the branded
page when `app.debug` is off. In production that means the guest sees the site and
the desk's phone number instead of a white page; on a developer's machine the
stack trace stays exactly where it was, which is the difference between a site
that is pleasant to visit and one that is possible to fix.

**503 is not wired, on purpose.** It only appears under `artisan down`, and this
project never enters maintenance mode - there is no such step in the runbook and
no command that calls it. A page nobody can reach is not worth the code path.

Live measurement that prompted all three: `POST /booking` with an expired token
returns **419 and one byte** against the deployed build, so the blank screen is
what a guest gets today, not the stock template seen locally with debug on.
