# Phase 1 Status Addendum
Date: 2026-10-11
Status: Phase 1 closed with documented deferred exceptions; Phase 2 not started or authorized

This addendum is the durable progress record for Phase 1 because `phases-1-2-data-and-authorization.md` is stored as a literal-escaped single line and concurrent editor state repeatedly reverted direct checklist edits. It supplements that checklist and must be updated immediately after every meaningful implementation, verification, decision, discovery, or blocker.

## Implemented and verified

### Customer identity and reconciliation

- Canonical customer UUID reconciliation is centralized for standalone customer synchronization and embedded offline-order customers.
- Creation and profile edits enforce their respective permissions.
- Unchanged replay does not require edit permission.
- Customer visibility is enforced during lookup and mutation.
- Local-to-server customer ID and canonical UUID mappings are applied transactionally to the local customer, dependent queued orders, and matching draft.
- Queued orders replace temporary customer identity before submission.

### Failure-safe offline persistence

- Customer cache data is scoped by POS user.
- Customer creation and queue insertion use one IndexedDB transaction.
- Customer catalog replacement is transactional and retains pending local customers.
- Order queue insertion and draft retirement use one IndexedDB transaction.
- Checkout waits for serialized draft persistence before queueing, preventing an in-flight write from recreating a retired draft.
- Queue write failure leaves the draft/cart intact.
- Customer queue write failure rolls back the customer and preserves form input.
- Duplicate checkout handlers are guarded by submission state.
- Stable logical order UUID is assigned when the draft begins and retained through reload and checkout.
- Draft persistence/restoration includes items, quantities, color, addons, customer, payments, per-payment notes, order note, order/delivery dates, discount, and discount type.
- Synchronization classifies authentication, permanent, and retryable failures; applies retry backoff; and uses a renewable IndexedDB lock lease.
- Legacy unowned queue work requires explicit user adoption and is not automatically assigned to the next cashier.

## Verification evidence

- `npm run build` passed on 2026-09-28 with Vite 6.4.3, 97 modules transformed, and 57 PWA precache entries.
- `herd php artisan test --filter=SyncCustomersApiTest` passed on 2026-09-28: 8 tests, 36 assertions.
- `herd php artisan test --filter=SyncOfflineOrdersApiTest` passed on 2026-09-28: 5 tests, 21 assertions.
- Targeted Playwright on 2026-09-28 passed: 2 tests covering complete draft reload/queued payload retention and customer mapping before dependent order submission.
- Earlier focused Playwright verification passed for duplicate checkout, failed order queue writes, failed customer queue writes, and explicit legacy work adoption.
- `git diff --check` passed after the production build and before the latest documentation edits.
- Final closeout `git diff --check` passed on 2026-10-11 with no whitespace errors. The accompanying diff review confirmed the expected Phase 1 source, tests, generated build outputs, and documentation changes were present; unrelated pre-existing/untracked artifacts were left untouched.
- Full PHP regression passed on 2026-09-28: `herd php artisan test` completed 57 tests and 225 assertions with no failures.
- Final `git diff --check` passed on 2026-09-28 after the closeout implementation and documentation batch.
- Full Playwright regression on 2026-09-28 did not pass: 12 tests passed and 2 tests timed out. The failures remain under investigation and block Phase 1 closure; no affected browser behavior is considered verified by this run.
- Failure-artifact review found both timeouts reached expected application states but lacked reliable test synchronization: the legacy-adoption test snapshot showed the recovered/claimed queue state and recovery toast at timeout, while the re-authentication test attempted Cash while the service-type modal was still visible and intercepting pointer events. These are test-timing diagnoses only until focused reruns pass.
- A 2026-09-28 attempt to query `PHP_BINARY` with `herd php -r` failed because PowerShell stripped/misparsed the inline PHP quoting; no application or data change occurred.
- Focused Playwright reproduction on 2026-09-30 used `E2E_PHP_BINARY=C:\Users\DELL\.config\herd\bin\php84\php.exe` (Herd PHP 8.4.25) and passed both previously timed-out tests unchanged: 2 tests passed in 38.2 seconds. This confirms the earlier failures were intermittent.
- The shared `addFirstServiceToCart` browser helper now waits for the Bootstrap service-type modal to become hidden before returning. This directly removes the observed race where the modal intercepted the next checkout click; no production behavior changed.
- Latest full Playwright regression on 2026-09-30 completed with 13 passed and 1 failed in 4.0 minutes. The remaining failure is `tests/e2e/pos-smoke.spec.js:73:5 › POS route smoke coverage › authenticated user can open the online Livewire POS`; its trace is at `test-results/pos-smoke-POS-route-smoke--a470b-pen-the-online-Livewire-POS/trace.zip`. This supersedes the earlier 12-passed/2-timeout result for the closeout gate. Per user instruction, the suite was not rerun after this result.
- Trace diagnosis on 2026-10-01 established that the failed test never submitted login and never requested `/admin/online-pos`: the initial `page.goto('/')` spent approximately 30.5 seconds waiting for the asset-heavy login page's full `load` event, exhausting the test's 30-second timeout. The final snapshot consequently showed the login form rather than an online-POS route failure. This is a Playwright cold-load synchronization defect.
- The shared Playwright login helper now navigates to `/` with `waitUntil: 'domcontentloaded'`, allowing interaction once the login DOM is ready instead of waiting for unrelated page assets. This is test-only synchronization hardening.
- Focused Playwright verification on 2026-10-01 passed the previously failing `authenticated user can open the online Livewire POS` case: 1 test passed in 27.4 seconds (test body 9.9 seconds) using Herd PHP 8.4.25. This verifies login, dashboard navigation, `/admin/online-pos`, and a visible Livewire mount in the isolated browser environment.
- Final full Playwright regression reported on 2026-10-10 via `npm run e2e`: 14 tests passed, 0 failures, in approximately 2.7 minutes. Coverage included online/offline POS route smoke tests, IndexedDB customer/order isolation, offline checkout and synchronization, draft restoration and rollback, duplicate checkout protection, batch synchronization and item-failure isolation, token-expiration recovery, and service-worker registration. This closes the previously pending full browser-regression evidence; no Phase 2 work has started.
- `/admin/online-pos` remains preserved; Phase 2 has not started.

## Data inventory evidence

- `herd php artisan db:show --counts` on 2026-09-28 identified the active local database as SQLite at `database/database.sqlite` and reported 2 rows in `pos_drafts`.
- `herd php artisan db:table pos_drafts` confirmed columns `id`, `user_id`, nullable `payload`, `created_at`, and `updated_at`.
- This is a local development database inventory, not an approved production-data inventory, backup, or restoration test.
- Attempts to obtain distinct-user/date/null-payload details through inline Tinker were blocked by Windows shell quoting or produced no output; no database writes occurred.
- The `sqlite3` CLI is not installed in the current environment; a read-only CLI inventory attempt on 2026-09-28 failed before opening the database.
- A temporary read-only Herd PHP inventory script succeeded on 2026-09-28 without printing payload values: 2 rows, 2 distinct users, 0 null payloads, both payloads valid JSON, oldest creation `2026-07-21 21:17:29`, and newest update `2026-07-25 07:58:30`.
- User 1 has a meaningful legacy draft containing 2 cart items; user 4 has an empty-cart draft. Both rows use the known legacy payload keys. This confirms that at least one local row represents recoverable work.

## Legacy draft discovery and disposition

- `PosDraft` is active storage for `/admin/online-pos`, not an orphaned historical table.
- `PosScreen::mount()` restores the signed-in user's draft; `calculateTotal()` updates it; `clearAll()` deletes it.
- The payload can contain service/type selections, prices, quantities, addons, colors, customer ID, discount, payments, and payment notes. A non-empty row can therefore represent recoverable cashier work.
- Automatic conversion to the Vue draft is not safe: server code cannot directly write browser IndexedDB, and importing without an explicit conflict workflow could overwrite an existing Vue creation draft.
- **Disposition decision:** preserve controlled recovery through `/admin/online-pos` while that route remains supported. Before Phase 7 removes the legacy POS, inventory affected users and provide an explicit export or supervised manual recovery path for every remaining meaningful draft.
- **Retention decision:** do not delete the `pos_drafts` table or rows during Phases 1–6. Retain them through Vue editor acceptance and Phase 7 legacy-removal preparation. Any later deletion requires a separately verified inventory, recovery/export completion, backup/rollback plan, and explicit approval.

## Stored-payload compatibility policy

- Existing unversioned IndexedDB draft, customer, and order queue records are designated **payload version 1 (v1)**. They must not be rejected merely because they lack an explicit version field.
- Phase 1 supports the current unversioned v1 shape consumed by `OrderData`, `SyncCustomersRequest`, and the synchronization actions. Unknown additive fields may be ignored; existing required fields and meanings must remain compatible.
- A deployment must not introduce a new mandatory field or reinterpret an existing v1 field without either deriving a safe default or introducing an explicit newer payload version and an IndexedDB migration/upgrade path.
- v1 support remains required while queued work from the current PWA can reasonably survive on devices. Phase 6 must test old tabs, cached assets, browser restart during storage upgrade, and queued v1 records before setting any retirement date.
- No v1 retirement date is approved in Phase 1. Removal requires an inventory/recovery plan, explicit upgrade-required handling for unsupported operations, staging evidence, and user approval.
- Current compatibility evidence: unversioned order synchronization and replay are accepted by the API; current customer payloads are validated without a version field; and the complete draft reload test restores and queues the unversioned stored shape.

## Open Phase 1 decisions and blockers

- [x] Determine whether the 2 local `pos_drafts` rows represent recoverable work and inspect only non-sensitive metadata safely.
- [x] Decide and document legacy `PosDraft` conversion, controlled recovery, or export procedure.
- [x] Define legacy draft retention requirements.
- [ ] Verify the selected recovery/export procedure before removing old storage. This is an explicitly accepted deferred exception and remains mandatory before Phase 7 legacy POS/storage removal; it does not block Phase 1 closure.


- [x] Define the supported stored-payload/client-version window.
- [x] Document and verify compatibility behavior for supported queued payload versions.
- [x] Rerun final `git diff --check` after all closeout implementation and documentation edits.
- [x] Resolve the 2 timeout failures from the 2026-09-28 full Playwright regression; both passed in focused reproduction, and the latest full run passed those tests.
- [x] Diagnose and resolve the remaining `/admin/online-pos` route-smoke failure from the 2026-09-30 full Playwright regression; focused verification passed after hardening cold-load synchronization.
- [x] Run the final full Playwright regression after the shared login-helper change: `npm run e2e` passed on 2026-10-10 with 14 tests and 0 failures in approximately 2.7 minutes.

## Phase 1 gate

| Gate | Status |
|---|---|
| Customer identity reconciliation | Complete with focused API and browser evidence |
| Failure-safe local saves and draft restoration | Complete with focused browser evidence |
| Duplicate checkout and draft retirement safety | Complete with focused browser evidence |
| Customer catalog replacement safety | Implemented and focused behavior verified |
| Legacy draft disposition and retention | Meaningful local work confirmed and decision documented; recovery procedure verification is an accepted deferred exception and remains mandatory before Phase 7 removal |
| Supported payload/client version policy | v1 policy documented and verified against current API/draft tests; retirement remains a Phase 6 gate |
| Final closeout regression and diff review | Complete: full Playwright regression passed (14 tests, 0 failures, 2026-10-10), and final `git diff --check` passed with no whitespace errors on 2026-10-11 after diff review |

Phase 1 is **closed** as of 2026-10-11. The legacy draft recovery/export verification is the sole accepted deferred exception and remains a mandatory gate before Phase 7 removes the legacy POS or `pos_drafts` storage. Phase 2 has not started and must not begin until the user explicitly authorizes the transition and that authorization is recorded here and in `docs/engineering-roadmap.md`.
