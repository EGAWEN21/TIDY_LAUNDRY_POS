# Phase 2 Status Addendum


Date: 2026-10-13
Status: Closed on 2026-10-18; Phase 3 remains unstarted and unauthorized

This addendum is the durable progress record for Phase 2 because `phases-1-2-data-and-authorization.md` is stored as a literal-escaped single line. It supplements that checklist and must be updated immediately after every meaningful implementation batch, verified test result, decision, discovery, blocker, or scope change.

## Authorization and transition

- The user explicitly authorized Phase 2 kickoff on 2026-10-11.
- Phase 1 was closed before this transition, with legacy draft recovery/export verification retained as a mandatory deferred gate before Phase 7 legacy POS/storage removal.
- Phase 2 implementation began only after the authorization and transition were documented.
- Phases 3–10 remain unstarted and unauthorized.

## Scope and completion gate

Phase 2 enforces authorization at mutation boundaries, separates creation from editing permissions, and verifies shared-device isolation across cached configuration, IndexedDB data, queued work, logout, reauthentication, account switching, permission changes, and legacy queue ownership.

The phase cannot close until verified evidence establishes all of the following:

- Negative tests prove users cannot read records outside policy.
- Negative tests prove users cannot modify records outside policy.
- Shared-browser account-switch tests pass.
- Unsynced work remains preserved and correctly owned.
- Every unresolved policy decision or exception is explicitly documented and accepted.

## Active work plan

### 2.1 Sensitive-operation audit

- [ ] Inventory every mutation path for order creation/editing, requests, approvals/rejections, customer creation/update, payments/refunds, void/split/merge/restore/delete, and remaining Livewire mutations.
- [ ] Map each operation to its route/controller/action/component, current authorization boundary, target-record visibility rule, and tests.
- [ ] Verify client-controlled IDs and request UUIDs cannot redirect authorization.
- [ ] Verify deactivation and permission changes affect subsequent requests.
- [ ] Make the administrator exception explicit and test it.

### 2.2 Creation/editing permission separation

- [ ] Inventory current Vue shell access and order/request editing flows.
- [ ] Record and obtain approval for order-edit and request-edit permission policy where existing product rules are insufficient.
- [ ] Authorize editing independently from creation and apply target-record visibility.
- [ ] Provision only required API abilities and reauthorize the current target at save time.

### 2.3 Shared-device isolation

- [x] Inventory cached `PosConfig`, IndexedDB catalogs, queue ownership, logout, reauthentication, account switching, permission refresh, and legacy queue migration.
- [x] Verify sensitive data is user-scoped without deleting other users' unsynced work.
- [x] Verify unowned legacy work is never silently assigned.
- [x] Detect identity changes before submitting an open edit.
- [x] Preserve queue ownership through token expiry and reevaluate abilities after permission changes.

## Progress log

### 2026-10-11 — Kickoff

- Phase 2 was explicitly authorized by the user.
- Re-read `docs/engineering-roadmap.md` and `docs/tidypos-plan/phases-1-2-data-and-authorization.md` before beginning work.
- Established this durable Phase 2 record because the combined phase checklist cannot be safely edited as normal Markdown.
- Synchronized `docs/engineering-roadmap.md` to mark Phase 2 active and Phases 3–10 unstarted/unauthorized.
- Initial repository inventory identified dedicated order/payment actions, `PosApiController`, order/request/customer/payment Livewire components, shared authorization middleware, and existing focused authorization tests.
- Route inspection found all authenticated POS API endpoints grouped behind `AuthorizePosAccess`; middleware and both login paths require `order_create`. Follow-up inspection confirmed this Vue/API surface provides catalog/customer synchronization and order creation/request resubmission, but no order-edit endpoint. The independent `/pos/edit/{id}` Livewire editor now authorizes `order_edit` without `order_create`. Broadening the creation-oriented Vue shell to edit-only users would expose unrelated data/API surface without enabling edits, so no such broadening will occur without explicit product approval and an edit API design.
- Web routes for order and request editing do not declare operation-specific route middleware; authorization therefore depends on component/action boundaries and must be verified at target load and save time.
- `PosScreen::mount()` checks `order_edit` for an order and creator/`accept_reject_order`/`edit_pending_requests` conditions for a request, but `save()` does not reload and visibility-scope the current order/request target. Public Livewire state (`order`, `request_id`) therefore requires explicit save-time target reauthorization and anti-redirection tests.
- Rejected offline requests are looked up globally by client-controlled UUID in `SyncOfflineOrdersAction`; the action can update or delete the matched request without first proving that it belongs to the synchronizing user or that the user has elevated request authority. This is a confirmed high-priority authorization gap.
- `ViewOrder::addPayment()` and `changeDeliveryDate()` mutate the loaded order without explicit operation permission checks. `changeStatus()` and `triggerSplit()` do check `order_status_change` and `order_split` respectively, but target visibility must still be revalidated for every mutation.
- `CreateOrderAction` and `UpdateOrderAction` do not authorize internally; their safety currently depends on every caller enforcing current-user permission and target visibility. Caller coverage must be complete or authorization must be centralized before Phase 2 can close.
- `OrdersList` applies staff-order visibility when loading the list, but mutation and disclosure methods (`payment`, `addPayment`, `changeOrderStatus`, `deleteOrder`, bulk status/delete/merge, receipt email/SMS/WhatsApp helpers) accept or retain client-controlled order IDs and query them without reapplying the same visibility scope. A user can therefore potentially target a hidden order despite not seeing it in the list.
- `ViewOrder` visibility-scopes the initial mount, but subsequent payment, delivery-date, status, and split mutations rely on public serialized component state and do not freshly resolve a visible target. Payment and delivery-date changes also lack explicit mutation permission checks.
- `ProcessPaymentAction`, `ChangeOrderStatusAction`, `SplitOrderAction`, and `MergeOrdersAction` enforce business/math constraints but do not authorize actor permission or target visibility internally.
- Request approval and rejection check `accept_reject_order`; request deletion permits `delete_order_requests`, `accept_reject_order`, or the request creator. These paths still require client-ID tampering, deactivation, and permission-change tests.
- The administrator exception is explicit in `User::hasPermission()` (`user_type == 1` bypasses named permission checks), but Phase 2 still requires operation and visibility tests proving the intended scope of that exception.
- Permission inventory confirmed existing names cover `payment_create`, `payment_refund`, customer create/edit/delete, order restore/force-delete, and the other audited order operations; payment hardening does not require inventing generic abilities.
- Customer listing and initial edit/delete visibility checks are scoped, but customer store/update/delete lack explicit named mutation checks, and update trusts public component state instead of freshly resolving a visible target.
- Customer recycle-bin restore/force-delete queries apply customer visibility. Order recycle-bin listing, restore, and force-delete currently do not apply staff-order visibility, so named order recycle permissions expose all trashed orders.

### 2026-10-11 — First authorization fix

- Hardened `SyncOfflineOrdersAction` so an existing order or request UUID is accepted as an idempotent replay only when its `created_by` matches the synchronizing user.
- A foreign UUID now fails before pending-request acknowledgement, rejected-request update/delete, or approved-order acknowledgement. Existing elevated request approval remains a separate server-side workflow and does not grant queue ownership through client UUID submission.
- Added `SyncOfflineOrdersApiTest::test_another_users_request_uuid_cannot_resubmit_a_rejected_request`, asserting the foreign request remains owned by its creator and retains its rejected status, reason, and payload.
- No other production authorization paths were changed in this batch.

### 2026-10-11 — Customer mutation hardening in progress

- Added explicit `customer_create`, `customer_edit`, and `customer_delete` checks at the corresponding `CustomersList` mutation boundaries.
- Centralized customer target resolution through a visibility-scoped query and re-resolve the current target during update, preventing a public Livewire customer identifier from bypassing visibility.
- Limited the all-staff assignment catalog to administrators; non-admin users with customer-list access now receive an empty staff catalog.
- Added focused tests for denied creation, denied deletion, hidden-target update substitution, and staff-catalog isolation.
- Initial focused run (`herd php artisan test tests/Feature/Livewire/CustomerMutationAuthorizationTest.php`) reported 3 passed and 1 failed, with 6 assertions. The failed test expected 404 after assigning a different Eloquent model to the Livewire property, but Livewire's model synthesizer retained the originally bound model identity and returned 200. The hidden-row preservation assertion was not reached.
- A second focused run after assigning the hidden scalar ID also reported 3 passed and 1 failed, with 6 assertions. Livewire continued preserving the original Eloquent property's synthesized identity, so this approach could not exercise wire-level key substitution.
- Introduced explicit scalar `customer_id` mutation identity and a visibility-scoped save-time reload. A third focused run reported 3 passed and 1 errored (5 assertions): the hidden scalar ID correctly reached `visibleCustomer()` and raised `ModelNotFoundException`; the test incorrectly expected Livewire to convert that directly thrown exception into a 404 response.
- Corrected the test to expect `ModelNotFoundException` and separately verify the hidden row remains unchanged. That focused run passed all 4 tests and 7 assertions.
- Strengthened the boundary further by marking scalar `customer_id` with Livewire's `#[Locked]` attribute, so a browser cannot alter the update identity during hydration. The save-time visibility-scoped reload remains defense in depth for the server-owned identity.
- The first locked-property run reported 3 passed and 1 errored (5 assertions) because debug/test mode propagates `CannotUpdateLockedPropertyException` rather than rendering its production 419 response. The attempted substitution was correctly blocked before `update()` ran.
- Updated the focused test to assert the specific locked-property exception and property name and to verify both the originally selected and attempted hidden rows remain unchanged. The final focused run passed all 4 tests and 8 assertions; this customer hardening batch is verified.

### 2026-10-11 — Order mutation and disclosure hardening

- Centralized the active-order visibility scope in `OrdersList` and applied it to single/bulk delete, merge, payment target selection and submission, status changes, and receipt email/SMS/WhatsApp target resolution.
- Bulk delete and merge now require every submitted ID to resolve inside the actor's visibility scope before any mutation occurs. Mixed visible/hidden selections fail atomically rather than partially mutating visible orders.
- Added a locked scalar payment target and re-resolve it through current visibility at payment submission, avoiding trust in the serialized Eloquent model.
- `ViewOrder` now retains a locked scalar order identity and freshly resolves the target through current staff-order visibility for payment, status, delivery-date, and split mutations.
- Added explicit `payment_create` checks to payment selection/submission and `ViewOrder::addPayment()`. Added an explicit `order_edit` check to delivery-date mutation, matching the existing order-edit permission vocabulary.
- Added focused negative coverage for list-only payment denial, hidden-order single delete, atomic mixed-visibility bulk delete, view-only payment denial, and view-only delivery-date denial.
- The first focused run reported 4 passed and 1 errored with 8 assertions because the Livewire test harness propagated the expected visibility-scope `ModelNotFoundException` for hidden single delete instead of rendering a 404 response. The order remained unchanged.
- Updated the test to assert the propagated model exception and preservation directly. The final focused run passed all 5 tests and 10 assertions.
- This batch does not yet prove every order mutation path: positive permission behavior, split tampering, receipt disclosure, deactivation/permission-change reevaluation, and action-level/caller completeness remain open.
- Follow-up inspection found bulk status changes resolved visibility one order at a time, allowing a visible order to change before a later hidden ID failed. The method now prevalidates the complete unique ID set before any status mutation.
- Added hidden-target single-status denial and mixed-visibility bulk status/merge atomicity tests. The expanded focused suite passed 8 tests and 18 assertions.
- Added receipt disclosure tests proving email, SMS, and WhatsApp URL helpers cannot resolve hidden orders.
- Added a live permission-change test that mounts and opens payment state while `payment_create` is granted, removes the role permission, and verifies the subsequent payment submission is forbidden without creating a payment. This confirms permission reevaluation at the mutation boundary for this path.

### 2026-10-13 — Refund permission separation

- Found that negative payments are the application's refund mechanism, but all UI callers checked only `payment_create`; the seeded `payment_refund` permission was not enforced anywhere.
- Centralized negative-amount authorization in `ProcessPaymentAction`, so every current and future caller must have explicit `payment_refund` authority before refund math or persistence runs. Existing caller-level `payment_create` and target-visibility checks remain required for access to the payment workflow.
- Added negative and positive tests: a user with only `payment_create` is forbidden from refunding, while a user with both `payment_create` and `payment_refund` can issue a valid bounded refund.
- The expanded order mutation suite passed all 17 tests and 33 assertions.

### 2026-10-13 — Order-void permission separation

- Traced seeded void permissions. Status 4 is the existing terminal Returned/Voided order transition, but all list/detail/bulk/status-screen callers previously allowed it with generic `order_status_change` alone.
- Centralized `order_void` enforcement in `ChangeOrderStatusAction` for every transition to status 4, retaining caller-level generic status authority and target visibility requirements.
- Added negative and positive coverage: generic status authority cannot void an order, while explicit `order_void` permits the valid Returned transition. The expanded order mutation suite passed 20 tests and 39 assertions.
- No standalone payment-void mutation exists. `payment_void` and `payment_delete` currently appear only as seeded vocabulary while payment rows are cascade-soft-deleted with authorized order deletion; inventing a separate workflow or mapping requires product clarification.

### 2026-10-14 — Payment void/delete policy approved

- The user approved the recommended policy on 2026-10-14.
- `payment_void` will authorize an auditable reversal workflow: the original payment remains immutable, a linked reversing entry offsets it, the actor/time/reason are retained, and voiding does not represent money returned to the customer.
- `payment_refund` remains reserved for actual customer money movement and is independent from bookkeeping correction.
- `payment_delete` will not be exposed as a normal operational mutation and will not be retrofitted onto authorized order-deletion cascades. Financial corrections use void/reversal; any future permanent purge requires a separately approved retention and super-administrator workflow.
- Phase 3 may commence only after this implementation is verified and every other Phase 2 completion gate is either passed or explicitly accepted; the payment decision alone does not close Phase 2.
- Initial schema/action/model implementation added a linked reversal identifier, mandatory reason validation, actor/time capture, equal-and-opposite signed entry creation, row locking, and rejection of reversal-of-reversal or repeat void attempts.
- Syntax checks passed for the migration, action, and model. The first SQLite `migrate --pretend` exposed an unsafe framework table-rebuild plan for the self-referential foreign key (the temporary-table SQL retained only the new column), so no migration was applied from that version. The schema was revised to a nullable unique indexed identifier without a database FK, preserving compatibility while action-level existence checks and uniqueness enforce the link invariant.
- The revised dry run emitted only two additive columns and one unique index. `herd php artisan migrate --path=database/migrations/2026_10_14_000000_add_void_audit_fields_to_payments.php --force` then applied successfully on 2026-10-14 in 46.15 ms; migration syntax and `git diff --check` passed.
- Added the operational void entry point to the existing payment-receipts screen. It reuses customer visibility for read and mutation targeting, locks the selected payment identifier, rechecks `payment_void` both when opening and submitting, requires a reason, and visibly labels originals and linked reversals. The domain action independently rechecks permission and visibility under a transaction and row lock.
- Focused `PaymentVoidAuthorizationTest` passed on 2026-10-14: 5 tests, 17 assertions. It proves `payment_list` alone cannot void, hidden payments cannot be targeted, permission removal after modal open blocks submission, a valid void preserves the original and creates one actor/reason-linked equal-and-opposite entry with zero net balance, and neither repeat void nor reversal-of-reversal is allowed.
- The broader authorization regression passed on 2026-10-14: `herd php artisan test tests/Feature/Livewire/PaymentVoidAuthorizationTest.php tests/Feature/Livewire/PaymentReportAuthorizationTest.php tests/Feature/Livewire/OrderMutationAuthorizationTest.php tests/Feature/Livewire/CustomerMutationAuthorizationTest.php tests/Feature/Livewire/OrderRequestMutationAuthorizationTest.php tests/Feature/Livewire/OrderRecycleBinAuthorizationTest.php tests/Feature/Livewire/PosScreenTest.php tests/Feature/SecurityMiddlewareTest.php` reported 53 tests and 125 assertions. `git diff --check` also passed with no whitespace errors. This closes the broader automated regression item for the payment-void batch; browser/manual modal acceptance and the wider Phase 2 audit remain open.

### 2026-10-14 — Remaining-surface inventory continuation

- Re-ran the application route inventory and enumerated public mutation methods across `app/Livewire`, controllers, and actions after the payment-void regression. The hardened order/customer/payment paths are not the complete Phase 2 surface: expense/category, service/type/addon, role, staff, recycle-bin, file/settings, and translation components expose additional Livewire mutations that require an explicit boundary-by-boundary disposition under the checklist's “remaining Livewire mutations” scope.
- `ViewOrderRequest` currently enforces the documented owner, `accept_reject_order`, or `view_all_requests` read rule during mount. Focused negative read tests are still required before treating this path as verified.
- `PrintOrder` permits reads with either `order_print` or a valid signed request and then loads order, customer, line-item, addon, and payment details. The public `/receipt/{uuid}` route does not itself carry signed middleware; unsigned access is rejected in the component unless the current user has `order_print`. The intended external receipt-sharing policy, invalid/unsigned identifier behavior, and hidden-order behavior for authenticated printers require explicit disposition and negative tests before the read-policy gate can close.
- The shell environment does not expose `rg` on `PATH`; the inventory used PowerShell `Get-ChildItem`/`Select-String` and Laravel's Herd-driven JSON route list instead. This is a tooling limitation only, not a product blocker.
- Detailed inspection confirmed concrete boundary defects. Non-admin expense and expense-category reads are owner-scoped, but edit/update/delete resolve arbitrary global IDs and all mutations rely only on mount-time list permission. Role, staff, service, service-type, and addon components likewise expose create/edit/delete or toggle mutations without reevaluating the corresponding operation permission; several retain mutable Eloquent targets in public Livewire state.
- Existing seeded permission vocabulary and Blade controls already distinguish `*_create`, `*_edit`, and `*_delete` abilities for these families. Enforcing those abilities at each server mutation boundary is therefore alignment with the existing product policy, not a new policy decision. Hardening will proceed in bounded families with focused negative tests, starting with owner-scoped expenses.

### 2026-10-14 — Expense mutation hardening

- Added operation-specific `expense_create`, `expense_edit`, and `expense_delete` authorization at the corresponding server mutation boundaries. Added equivalent `expense_category_create`, `expense_category_edit`, and `expense_category_delete` enforcement for categories.
- Centralized non-admin expense/category target resolution to the existing owner-only visibility policy; administrators retain all-record visibility through the documented exception. Edit and delete can no longer resolve another user's ID.
- Replaced trust in serialized public edit models with locked scalar expense/category identities and save-time owner-scoped reloads. Expense create/update also verifies that the selected category is visible to the actor.
- Added focused negative tests for list-only creation denial, cross-owner expense edit/delete, permission removal after opening an edit, locked expense target substitution, and cross-owner category edit/delete.
- `herd php artisan test tests/Feature/Livewire/ExpenseMutationAuthorizationTest.php` passed on 2026-10-14: 6 tests, 11 assertions. PHP syntax checks passed for both expense components and the new test; `git diff --check` passed with no whitespace errors.
- This closes the focused expense-family mutation batch, not the remaining-Livewire audit. Positive administrator behavior and broader application regression remain to be verified.

### 2026-10-14 — Role mutation hardening

- Added operation-specific `role_create`, `role_edit`, and `role_delete` authorization to every role mutation boundary rather than relying on `role_list` mount access and hidden Blade controls.
- Replaced trust in the public serialized edit-role model with a locked scalar role identity and a save-time row-locked reload. Role update and role/permission deletion now execute transactionally.
- Submitted permission names are resolved through the authoritative `permissions` table; unknown client-supplied keys are ignored rather than dereferenced or persisted.
- Added focused tests for list-only create/delete denial, edit-permission removal after opening an edit, locked role-target substitution, and unknown permission-key filtering.
- `herd php artisan test tests/Feature/Livewire/RoleMutationAuthorizationTest.php` passed on 2026-10-14: 4 tests, 9 assertions. PHP syntax checks passed for `RolesList` and the focused test; `git diff --check` passed with no whitespace errors.
- This closes the focused role mutation batch. Staff, service/type/addon, settings, translation, and other remaining Livewire boundaries are still open.

### 2026-10-15 — Staff mutation hardening in progress

- Added server-side `user_create`, `user_edit`, and `user_delete` checks to staff create, edit/update/toggle, and delete boundaries. Staff targets are now constrained to `user_type = 2`, a locked scalar identity is reloaded at update, submitted role IDs must exist, and submitted visibility lists are reduced to existing staff IDs with self-exclusion on edit.
- Updated the staff status UI so only `user_edit` actors receive the interactive toggle; list-only actors see a non-interactive status badge. Switch IDs are now unique per row.
- The first focused run (`herd php artisan test tests/Feature/Livewire/StaffMutationAuthorizationTest.php`) did not reach authorization assertions: all 5 tests failed with 0 assertions during component rendering because Livewire detected multiple root elements in `settings.staff.staff-list`. `git diff --check` passed. This exposed a pre-existing staff Blade markup/root-structure defect rather than an authorization assertion failure.
- Raw markup analysis found 48 opening `<div>` tags and 49 closing tags. An unmatched close in the create modal ended the Livewire root before the edit modal; the status-control change itself had added no divs. Removed only that unmatched close, after which counts balanced at 48/48.
- The unchanged focused suite then passed on 2026-10-15: 5 tests, 15 assertions. It proves list-only users cannot create, toggle, or delete staff; staff mutations cannot resolve a super-admin target; edit permission is reevaluated after modal open; the locked staff target cannot be substituted; and forged visibility IDs are filtered to existing staff records. PHP syntax checks and `git diff --check` passed.
- This closes the focused staff mutation batch. Service/type/addon, settings, translation, and other remaining Livewire boundaries are still open.

### 2026-10-15 — Service catalog mutation hardening

- Service/type/addon authorization changes are implemented but not yet verified.
- Icon deletion now rejects path traversal. PowerShell confirmed 25 icon files; the earlier empty workspace listing was a tool limitation.
- Selected icons now accept only an existing local basename or a lowercase Iconify `prefix:name`; service-type IDs are existence-validated and service detail replacement is transactional.
- First combined service run: 8 passed, 1 failed, 31 assertions. Existing positive workflow tests all passed. The sole failure was a test expecting a thrown 404, while Livewire returned a 404 response; production prevalidation was reached. Syntax and `git diff --check` passed.
- After correcting only that response expectation, `herd php artisan test tests/Feature/Livewire/ServiceMutationAuthorizationTest.php tests/Feature/Livewire/ServiceWorkflowTest.php` passed on 2026-10-15: 9 tests, 34 assertions. All seven PHP syntax checks and `git diff --check` passed.
- Verified coverage includes list-only mutation denial, addon/service target locking, post-mount edit-permission revocation, atomic service-type reorder rejection for unknown IDs, icon path-traversal rejection, and positive local-file/Iconify service workflows. This closes the focused service/type/addon batch; settings, translation, read-policy, and other remaining audit items stay open.

### 2026-10-16 — Consequential settings/configuration hardening

- Master settings now reevaluates `setting_master` at save, reloads the server-owned primary administrator rather than trusting the public serialized user target, and deletes only the persisted favicon path from the public storage disk rather than a client-controlled `old_favicon` path.
- Mail, WhatsApp, SMS, theme, and file-upload writes now reevaluate their exact setting permission. Financial-year and translation edits use locked scalar identities with fresh save-time reloads; translation default changes are transactional, and translation authorization precedes target lookup.
- `herd php artisan test tests/Feature/Livewire/SettingsMutationAuthorizationTest.php tests/Feature/Livewire/MasterSettingStorageTest.php` passed on 2026-10-16: 5 tests, 24 assertions. Ten PHP syntax checks and `git diff --check` passed. This closes the consequential settings/translation mutation batch.

### 2026-10-16 — Sensitive request/receipt read hardening

- `PrintOrder` now applies staff-order visibility to unsigned `order_print` access while preserving exact signed-link sharing. Request owner/elevated-read tests pass.
- First focused run reported 2 passed and 3 failed (6 assertions). All receipt HTTP cases failed with 500 because the public route parameter is `{uuid}` while `PrintOrder::mount()` required `$id`; policy evaluation was never reached. Both syntax checks and `git diff --check` passed.
- Aligned the mount parameter with the route and reran the unchanged suite. `herd php artisan test tests/Feature/Livewire/SensitiveReadAuthorizationTest.php` passed on 2026-10-16: 5 tests, 7 assertions. Foreign request reads are denied; owner and elevated reads work; unsigned printers cannot read hidden orders; visible unsigned printing works; exact signed receipts remain public and identifier tampering is rejected. Syntax and `git diff --check` passed. This closes the consequential request/receipt read batch.

### 2026-10-17 — POS reauthentication identity gap confirmed

- Shared-device review confirmed queue synchronization itself filters by the open page's `PosConfig.user.id`, and a 401 preserves and pauses owned work rather than deleting or reassigning it.
- A consequential identity gap exists at `/admin/pos/ajax-login`: the browser UI submits the displayed account email, but the public endpoint accepts arbitrary valid account credentials, calls `Auth::login()` for that account, and issues its POS token. A forged reauthentication request from an already-open POS page can therefore switch the web/token actor while IndexedDB queue ownership remains bound to the original `PosConfig` user, creating a cross-account submission risk.
- Required invariant: POS reauthentication may refresh credentials only for the currently authenticated web-session user bound to the open page. It must reject a different submitted identity, reevaluate current activity and `order_create`, and the client must reject a response whose returned user ID differs from `PosConfig.user.id`.
- Implemented the invariant: the endpoint now requires `auth` and `single.session`, uses only `$request->user()`, rejects a mismatched submitted email, verifies that user's password, reevaluates activity and `order_create`, and refreshes only that user's POS token without calling `Auth::login()` or changing session identity. Vue verifies the returned user ID before replacing the bearer token or releasing the sync gate.
- Focused server verification passed on 2026-10-17: `herd php artisan test tests/Feature/SecurityMiddlewareTest.php` initially reported 13 tests and 52 assertions, including unauthenticated denial, cross-account credential rejection with the original session retained and no foreign token, current-user token refresh, and authenticated failure throttling. PHP syntax checks passed. Route inspection confirmed `web`, `auth`, `single.session`, and `throttle:login`; `npm run build` passed and regenerated production assets; `git diff --check` passed.
- Added direct permission-revocation coverage for reauthentication: after the POS page identity is established, removing the current user's `order_create` permission makes the refresh request fail without issuing a replacement token. The final focused security run, `herd php artisan test tests/Feature/SecurityMiddlewareTest.php`, passed on 2026-10-17 with 14 tests and 58 assertions.
- The first focused Playwright rerun of `expired POS token preserves queue and resumes after re-authentication` failed before token expiry was exercised: the shared `addFirstServiceToCart()` setup clicked Save but the service-type modal remained visible for 10 seconds. No reauthentication or queue-resume assertion ran.
- The unchanged scenario passed on its single diagnostic rerun on 2026-10-18: 1 test passed, with 14.7 seconds test time and 31.3 seconds including isolated-server setup. It verifies an expired bearer token leaves the current user's queued order intact, same-user reauthentication supplies a replacement token, synchronization resumes, and the owned queue item is removed only after successful submission. The earlier modal timeout is classified as intermittent setup timing; focused token-expiry/reauthentication browser acceptance is now closed.

### 2026-10-18 — Remaining recycle-bin authorization hardening in progress

- Reconciled the remaining Livewire mutation inventory against completed focused authorization families and identified customer/staff recycle-bin handling as the remaining consequential uncovered boundary; notification mutations are intrinsically scoped through the authenticated user's notification relation and require no cross-record policy change.
- Found that client-controlled tab state could load a recycle-bin family without that family's permission, customer/staff search predicates used ungrouped `orWhere` clauses that could escape base visibility/type constraints, staff restore/permanent-delete queries accepted any soft-deleted user ID rather than staff-only targets, and customer/staff mixed selections were not atomically validated.
- Implemented per-tab authorization on switching and every reload, grouped search predicates, centralized customer visibility and staff-only queries, and complete selected-ID prevalidation before customer/staff restore or permanent deletion.
- Focused verification passed on 2026-10-18: `herd php artisan test tests/Feature/Livewire/OrderRecycleBinAuthorizationTest.php` reported 8 tests and 18 assertions. It covers the existing order isolation plus forged cross-family tab denial, customer-search visibility isolation, atomic mixed-visibility customer restore rejection, and staff permanent-delete rejection when a forged soft-deleted administrator ID is included. PHP syntax checks for the component and test and `git diff --check` also passed. This closes the consequential recycle-bin mutation/read batch; combined authorization regression remains required.

### 2026-10-18 — Remaining shared-device identity and legacy review

- Re-read the master roadmap and this active Phase 2 record before resuming work, then traced `PosConfig`, IndexedDB ownership, synchronization, draft persistence, logout, reauthentication, and explicit legacy adoption end to end.
- An open Vue POS page retains the identity embedded in its original `PosConfig`; every draft, customer, and newly queued order write uses that identity. A logout/account switch revokes that account's `pos-pwa` tokens, so a stale page cannot submit its old-account queue under the replacement web session. A 401 pauses synchronization and preserves the owned row, and reauthentication is now session-bound and refuses a different account. Consequently, stale open work remains attributed to its original owner rather than being reassigned to the next browser user.
- Livewire order/request edits independently reload and reauthorize their locked target on every save using the actor on that request. If browser-session identity changes before submission, the new actor must independently possess the edit permission and target visibility; otherwise save fails before mutation. This is the server-authoritative open-edit identity-change control, rather than trusting client-side identity markers.
- Legacy migration leaves pre-ownership queue rows with `user_id = null` and `legacy_unassigned = true`; synchronization and ordinary delete/retry/edit controls exclude them. Adoption is available only through the explicit per-row Recover action, names the currently bound cashier in a confirmation prompt, and transactionally changes only a row that is still unowned. Legacy customer catalog rows without attributable ownership are cleared rather than assigned. No automatic login, initialization, synchronization, or account-switch path claims unowned work.
- The stale `pwa-authenticated` local-storage marker remains non-authoritative and is excluded as low-risk cleanup under the user-approved essential/consequential scope limit.
- This review found no additional consequential identity or silent-legacy-assignment defect. Focused browser reruns for explicit legacy recovery and account-switch ownership remain required before closing the shared-device gate.
- The combined focused Playwright rerun on 2026-10-18 produced 1 pass and 1 failure in approximately 1.5 minutes. `legacy offline work requires explicit review before account adoption` passed in 13.1 seconds, directly verifying explicit confirmation and current-user attribution fields. `same-browser account switching isolates and preserves each users offline work` failed during its first `addFirstServiceToCart()` setup because the service-type modal remained visible for 10 seconds after Save; it did not reach account switching or ownership assertions. This matches the previously observed intermittent modal-dismissal timing failure and is not ownership-policy evidence.
- The immediate isolated diagnostic rerun of the unchanged account-switch scenario passed on 2026-10-18: 1 test passed, 25.8 seconds test time and 43.5 seconds including isolated-server setup. It reconfirms two-account draft/customer/deferred-queue isolation and preservation through logout, switching, and switching back. Together with the passing legacy-recovery and expired-token scenarios plus the server-authoritative open-edit review, this closes the Phase 2 shared-device isolation and unsynced-work ownership/preservation gates. The intermittent modal timing remains test-harness setup noise outside the user-approved consequential-risk scope.

### 2026-10-13 — Deactivation reevaluation gap discovered

- Confirmed `CheckUserIsActive` is globally appended to web/API middleware and existing API tests prove token requests are denied after deactivation.
- Added a focused mounted-Livewire payment test that deactivates staff before the next mutation request. The first run failed: 1 failed test, 1 assertion; the update returned HTTP 200 instead of 403. This proves the existing middleware evidence does not establish deactivation safety for Livewire mutation requests.
- Added authorization-level deactivation enforcement: every named permission lookup now checks the persisted current `is_active` value for non-admin staff, while the documented super-admin bypass remains first.
- The second focused run blocked the mutation with HTTP 403 and created no payment, but failed only on an extra `assertGuest()` because the Livewire test harness retained its synthetic authenticated actor. Session invalidation remains a separate middleware behavior already covered by `SecurityMiddlewareTest`; the focused mutation test now asserts the authorization and persistence guarantees only.
- Final combined verification passed: the mounted Livewire mutation is forbidden after deactivation, API/session middleware behavior remains green, and the inactive-super-admin exception is preserved.

### 2026-10-11 — POS order-edit target reauthorization

- Added the active staff-order visibility scope to regular `PosScreen` order-edit mount, closing the gap where `order_edit` alone could load another staff member's hidden order.
- Added a locked scalar edit-order identity and re-resolve the target through current visibility at every save. `order_edit` is also reevaluated before payload validation or mutation.
- Added tests proving hidden orders cannot load, permission removal after mount forbids save, and reassignment outside the editor's visibility after mount prevents save.
- `PosScreenTest` passed all 9 tests and 16 assertions, including the existing calculation, draft, payment-state, create-denial, and edit-denial behavior.
- Request-edit hardening now centralizes the existing owner, `edit_pending_requests`, or `accept_reject_order` policy and re-resolves the locked request ID at save; authorized models are used for update and approval-conversion deletion.
- The first request-edit focused run reported 9 passed and 2 errored (16 assertions). Both new tests failed in the Livewire harness before authorization because the synthetic named route produced an invalid update snapshot structure.
- A second run after restoring the original route resolver again reported 9 passed and 2 errored (16 assertions) with the same snapshot error.
- Replaced only the two transport-dependent tests with direct authenticated component-boundary invocation. The final suite passed 11 tests and 20 assertions, proving revoked elevated request editing and lost request ownership both fail before cart validation or mutation.

### 2026-10-11 — Shared-device isolation inventory started

- IndexedDB queue rows, drafts, and customer catalogs are keyed/scoped by `PosConfig.user.id`; synchronization selects only current-user queue work, and customer mapping/draft retirement remain inside owner-filtered transactions.
- Static services, service types/details, addons, and settings are intentionally device-shared catalogs. User-visible customer rows are held in the owner-keyed `userCustomers` table.
- Legacy queue rows remain unowned after schema migration and require explicit `adoptLegacyQueueItem()` action; legacy unowned customer catalog rows are cleared rather than assigned to the next cashier.
- Reauthentication fixes the submitted email to the current `PosConfig` identity and the server rechecks account activity and `order_create`, preventing a password prompt from silently switching queue ownership to another account.
- Logout preserves IndexedDB work as intended. The discovered bearer-token gap is now fixed across `/logout`, `Navbar::logout()`, and `Sidebar::logout()`: each revokes only the current user's `pos-pwa` tokens, clears `current_session_id`, logs out, invalidates the web session, and regenerates the CSRF token.
- The `pwa-authenticated` local-storage marker can remain stale after logout, but current inspection found it is not used as an authorization source. It remains cleanup/UX hygiene rather than evidence of an access bypass.
- Added an isolated-server second-account fixture and a real same-browser Playwright account-switch scenario covering owner-scoped draft, customer, and deferred queue preservation/visibility. The first focused run did not start because PowerShell quoting corrupted the Herd PHP binary probe and therefore Playwright's web-server command; no browser assertions ran.

### 2026-10-12 — Shared-browser account-switch acceptance passed

- Corrected the isolated Playwright server invocation so the Herd PHP runtime probe and server setup execute without PowerShell quote corruption.
- The focused same-browser scenario passed with two real authenticated sessions in one browser. It verifies each account sees only its own restored draft and customer, cannot see the other account's customer, and preserves both accounts' draft, customer, and deferred queue rows through logout, account switching, and switching back.
- This closes the focused shared-browser account-switch acceptance item and provides direct preservation/ownership evidence. Broader shared-device review remains open for permission refresh, token expiry/reauthentication, identity changes during an open edit, and legacy ownership handling.

### 2026-10-13 — Order status-screen mutation hardening

- Continued from the durable Phase 2 checkpoint after re-reading the master roadmap and this active addendum.
- Found that `OrderStatusScreen::changestatus()` trusted a client-supplied order ID, relied only on its mount-time permission check, and called the globally resolving status action without reapplying staff-order visibility.
- Centralized the component's existing active-order visibility rule and now use it for both status-screen reads and mutation target resolution.
- The mutation boundary now reevaluates `order_status_change` on every call, resolves the submitted ID inside current staff visibility, and rejects unknown client-controlled status strings with HTTP 422 instead of silently treating them as pending.
- Added focused tests for hidden-order targeting, post-mount permission removal, and unknown status submission. The expanded order mutation suite passed all 15 tests and 29 assertions.

### 2026-10-13 — Customer invoice authorization hardening

- Found that the nested `CustomerInvoice` Livewire component trusted the customer model supplied at mount, listed orders from serialized customer state, and allowed payment selection/submission without checking `payment_create`.
- The child now independently requires `customer_view`, resolves its customer through current staff-customer visibility, and uses a locked scalar customer identity for subsequent pagination and payment requests.
- Payment selection and submission now reevaluate `payment_create`; a locked scalar order identity is constrained to the authorized customer and freshly resolved before processing. This prevents direct hidden-customer mounts, cross-customer order-ID targeting, and stale post-revocation payment submission.
- Initial expanded customer authorization coverage passed all 8 tests and 15 assertions.
- Hardened the adjacent `CustomerPayments` nested read component: it now independently requires and reevaluates `customer_view`, uses a locked scalar customer identity, and resolves current customer visibility for mount, pagination, and reload requests.
- Added tests for hidden-customer payment-history mount denial and post-mount `customer_view` revocation. The final expanded suite passed all 10 tests and 17 assertions.

### 2026-10-13 — Order-request lifecycle hardening

- Confirmed that `accept_reject_order` intentionally grants global approval authority, while regular request visibility remains owner-only unless `view_all_requests` or approval authority is present.
- Found lifecycle and client-state defects: rejected requests could be accepted, rejection could be reopened for non-pending rows, and the public rejection target could be substituted after opening the modal.
- Approval and rejection now require a pending request under a database row lock, preventing stale/concurrent double transitions. The rejection modal also reevaluates approval authority and only binds a pending request.
- Marked the scalar rejection target as locked and retained submission-time permission reevaluation, preventing wire-level target redirection and stale post-revocation rejection.
- Added focused request lifecycle coverage; the initial 4 tests and 10 assertions passed.
- Added foreign-owner request deletion denial and post-mount elevated delete-permission revocation coverage. The existing deletion boundary already freshly resolves the target and reevaluates owner/elevated authority, so no production change was required; the final request suite passed 6 tests and 14 assertions.

### 2026-10-11 — Order recycle-bin visibility hardening

- Centralized a trashed-order visibility query in `RecycleBin` using the same administrator and `viewable_staff_orders` policy as active orders.
- Applied the scope to order listing, restore, permanent deletion, and order empty-bin operations. Customer and staff recycle-bin policies were intentionally unchanged.
- Bulk restore and permanent deletion now validate the complete submitted ID set before mutation, so mixed visible/hidden selections fail atomically.
- Added focused coverage for hidden-order listing, mixed-selection restore and deletion denial, and visibility-scoped empty-bin behavior.
- Focused verification passed all 4 tests and 10 assertions. Recycle-bin order visibility is covered, while related-data restoration/deletion and administrator positive behavior still need broader regression evidence.

## Payment-void browser acceptance follow-up

- On 2026-10-21 the user authorized completing the broader payment-void browser acceptance and then commencing Phase 3 if it passes.
- Added an isolated E2E payment/customer/order fixture and a focused Playwright scenario covering the actual receipt-list Void action, modal explanation and required reason input, submission, modal close, original-payment `Voided by` state, linked reversal row and reason, and absence of repeat/reversal Void actions.
- First focused run reached and displayed the real modal but failed before submission because the installed Playwright matcher set does not implement `toBeRequired()` (`TypeError`, 1 failed). This was test-assertion compatibility only; the application had not failed. The assertion was replaced with a direct HTML `required` attribute check.
- The next focused attempt did not reach the modal because unusually slow isolated-server asset handling left login on `/`; the test and command hit their time ceilings. This was an environment/setup timeout, not acceptance evidence or an application failure.
- Controlled rerun on 2026-10-22 passed: `npx playwright test tests/e2e/pos-smoke.spec.js --grep "payment void modal records and displays an audited reversal"` reported 1 passed, 11.7 seconds test time and 28.8 seconds total. The run retained application CSS/JavaScript and the real Livewire request while blocking only images/fonts. This closes the broader payment-void modal acceptance exception.

## Verification evidence

- `herd php artisan test --filter=another_users_request_uuid_cannot_resubmit` passed on 2026-10-11: 1 test, 7 assertions. This verifies a client-controlled foreign request UUID cannot resubmit or mutate another user's rejected request.
- `herd php artisan test tests/Feature/Api/SyncOfflineOrdersApiTest.php` passed on 2026-10-11: 6 tests, 28 assertions. Existing authentication, valid synchronization, approval-request creation, embedded-customer authorization, rejected-request retrieval, and the new cross-user UUID denial all pass together.
- `herd php artisan test tests/Feature/Livewire/CustomerMutationAuthorizationTest.php` passed on 2026-10-11 before invoice expansion: 4 tests, 8 assertions. It verifies customer-list access alone cannot create or delete, Livewire rejects wire-level substitution of the locked customer update identity while both records remain unchanged, and non-admin customer-list users do not receive the staff catalog.
- `herd php artisan test tests/Feature/Livewire/CustomerMutationAuthorizationTest.php` passed on 2026-10-13 before payment-history expansion: 8 tests, 15 assertions. It additionally verifies hidden customers cannot mount the invoice child, `customer_view` alone cannot initiate payment, cross-customer order IDs fail, and revoked payment permission blocks submission.
- Final `herd php artisan test tests/Feature/Livewire/CustomerMutationAuthorizationTest.php` run passed on 2026-10-13: 10 tests, 17 assertions. It additionally verifies hidden customers cannot mount the payment-history child and revoked `customer_view` blocks a later child reload.
- `herd php -l app/Livewire/Customers/Partials/CustomerInvoice.php`, `herd php -l app/Livewire/Customers/Partials/CustomerPayments.php`, and `herd php -l tests/Feature/Livewire/CustomerMutationAuthorizationTest.php` passed on 2026-10-13 with no syntax errors.
- Combined `herd php artisan test tests/Feature/Livewire/CustomerMutationAuthorizationTest.php tests/Feature/Livewire/OrderMutationAuthorizationTest.php tests/Feature/Livewire/OrderRecycleBinAuthorizationTest.php` passed on 2026-10-13: 29 tests, 56 assertions. This verifies the current customer child, active-order/status-screen, and recycle-bin authorization changes together.
- `git diff --check` passed on 2026-10-13 after the status-screen and customer nested-component batches with no whitespace errors.
- `herd php artisan test tests/Feature/Customers/CustomerActionsTest.php tests/Feature/Api/SyncCustomersApiTest.php` passed on 2026-10-11: 11 tests, 45 assertions. Customer action mapping, UUID reconciliation, server-owned fields, permission enforcement, and hidden-customer conflict behavior remain green after Livewire hardening.
- `herd php artisan test tests/Feature/Livewire/OrderMutationAuthorizationTest.php` passed on 2026-10-11 before status-screen expansion: 12 tests, 23 assertions. It verifies covered payment/delete/delivery-date denial, hidden status and receipt targeting, atomic mixed-visibility bulk delete/status/merge rejection, and post-mount payment-permission revocation.
- `herd php artisan test tests/Feature/Livewire/OrderMutationAuthorizationTest.php` passed on 2026-10-13 before refund expansion: 15 tests, 29 assertions. It additionally verifies the dedicated status screen cannot mutate a hidden order, reevaluates permission after mount, and rejects an unknown client-controlled status.
- Final `herd php artisan test tests/Feature/Livewire/OrderMutationAuthorizationTest.php` run passed on 2026-10-13: 17 tests, 33 assertions. It additionally proves `payment_create` alone cannot refund and explicit `payment_refund` permits a valid bounded refund.
- `herd php -l app/Actions/Payments/ProcessPaymentAction.php` and `herd php -l tests/Feature/Livewire/OrderMutationAuthorizationTest.php` passed on 2026-10-13 with no syntax errors after refund separation.
- Final `herd php artisan test tests/Feature/Livewire/OrderMutationAuthorizationTest.php` run after order-void separation passed on 2026-10-13: 20 tests, 39 assertions. It additionally proves generic status authority cannot void and explicit `order_void` permits the Returned transition.
- `herd php -l app/Actions/Orders/ChangeOrderStatusAction.php` and `herd php -l tests/Feature/Livewire/OrderMutationAuthorizationTest.php` passed on 2026-10-13 with no syntax errors after order-void separation.
- Combined `herd php artisan test tests/Feature/Livewire/OrderMutationAuthorizationTest.php tests/Feature/SecurityMiddlewareTest.php` passed on 2026-10-13 after authorization-level deactivation enforcement: 28 tests, 73 assertions. It proves a mounted Livewire payment mutation is denied after staff deactivation with no payment created, existing web/API deactivation behavior remains green, and inactive super admins retain the documented bypass.
- `herd php -l app/Models/User.php`, `herd php -l tests/Feature/Livewire/OrderMutationAuthorizationTest.php`, and `git diff --check` passed on 2026-10-13 after the deactivation batch.
- `herd php -l app/Livewire/Orders/OrderStatusScreen.php` and `herd php -l tests/Feature/Livewire/OrderMutationAuthorizationTest.php` passed on 2026-10-13 with no syntax errors.
- `herd php artisan test tests/Feature/Livewire/OrderRequestMutationAuthorizationTest.php` passed on 2026-10-13 before deletion expansion: 4 tests, 10 assertions. It verifies rejected requests cannot transition again, the rejection target cannot be substituted, and approval permission is reevaluated after modal open.
- Final `herd php artisan test tests/Feature/Livewire/OrderRequestMutationAuthorizationTest.php` run passed on 2026-10-13: 6 tests, 14 assertions. It additionally verifies owners cannot delete foreign requests and revoked elevated delete permission is enforced on a subsequent request.
- Combined `herd php artisan test tests/Feature/Livewire/OrderRequestMutationAuthorizationTest.php tests/Feature/Livewire/PosScreenTest.php` passed on 2026-10-13: 15 tests, 30 assertions. Request list lifecycle/deletion and request/order editor authorization remain green together.
- `herd php -l app/Livewire/Orders/OrderRequestsList.php` and `herd php -l tests/Feature/Livewire/OrderRequestMutationAuthorizationTest.php` passed on 2026-10-13 with no syntax errors.
- `herd php -l app/Livewire/Orders/OrdersList.php`, `herd php -l app/Livewire/Orders/ViewOrder.php`, and `herd php -l tests/Feature/Livewire/OrderMutationAuthorizationTest.php` passed on 2026-10-11 with no syntax errors, including after bulk-status prevalidation was added.
- `herd php artisan test tests/Feature/Livewire/PaymentReportAuthorizationTest.php tests/Feature/Livewire/PosScreenTest.php` passed on 2026-10-11 before edit-target expansion: 12 tests, 19 assertions.
- Final `herd php artisan test tests/Feature/Livewire/PosScreenTest.php` run passed on 2026-10-11: 11 tests, 20 assertions. It includes hidden-order mount denial, order save-time permission/visibility reevaluation, and request save-time elevated-permission/ownership reevaluation.
- `herd php -l app/Livewire/Orders/PosScreen.php` and `herd php -l tests/Feature/Livewire/PosScreenTest.php` passed on 2026-10-11 with no syntax errors.
- `herd php artisan test tests/Feature/Livewire/OrderRecycleBinAuthorizationTest.php` passed on 2026-10-11: 4 tests, 10 assertions.
- Combined `herd php artisan test tests/Feature/Livewire/OrderMutationAuthorizationTest.php tests/Feature/Livewire/OrderRecycleBinAuthorizationTest.php` passed before the status/merge expansion on 2026-10-11: 9 tests, 20 assertions.
- `herd php -l app/Livewire/Settings/RecycleBin.php` and `herd php -l tests/Feature/Livewire/OrderRecycleBinAuthorizationTest.php` passed on 2026-10-11 with no syntax errors.
- `herd php artisan test tests/Feature/SecurityMiddlewareTest.php` passed on 2026-10-11: 10 tests, 38 assertions. Logout revokes the current user's POS bearer token, preserves unrelated/current-other-user tokens, clears the session pointer, and makes the old bearer token return 401.
- Focused Playwright run for `same-browser account switching isolates and preserves each users offline work` passed on 2026-10-12: 1 test, 0 failures, 24.9 seconds test time and 41.7 seconds including isolated-server setup. The real browser scenario verifies owner-only draft/customer visibility and preservation of both users' draft, customer, and deferred queue rows.
- PHP syntax checks passed for all three logout components and `SecurityMiddlewareTest.php`; `git diff --check` also passed after logout hardening.
- `git diff --check` passed on 2026-10-11 after the first two Phase 2 implementation batches, after locking the customer mutation identity, and after order mutation hardening, with no whitespace errors.
- Final combined authorization checkpoint on 2026-10-13 passed: `herd php artisan test tests/Feature/Livewire/OrderMutationAuthorizationTest.php tests/Feature/Livewire/OrderRequestMutationAuthorizationTest.php tests/Feature/Livewire/CustomerMutationAuthorizationTest.php tests/Feature/Livewire/OrderRecycleBinAuthorizationTest.php tests/Feature/Livewire/PosScreenTest.php tests/Feature/SecurityMiddlewareTest.php` reported 61 tests and 138 assertions; `git diff --check` also passed.
- `herd php artisan test tests/Feature/Livewire/PaymentVoidAuthorizationTest.php` passed on 2026-10-14: 5 tests, 17 assertions. PHP syntax checks passed for `VoidPaymentAction`, `Payment`, `PaymentsReceiptView`, the migration, and the focused test; `git diff --check` passed.
- Broader payment-void authorization regression on 2026-10-14 passed: `herd php artisan test tests/Feature/Livewire/PaymentVoidAuthorizationTest.php tests/Feature/Livewire/PaymentReportAuthorizationTest.php tests/Feature/Livewire/OrderMutationAuthorizationTest.php tests/Feature/Livewire/CustomerMutationAuthorizationTest.php tests/Feature/Livewire/OrderRequestMutationAuthorizationTest.php tests/Feature/Livewire/OrderRecycleBinAuthorizationTest.php tests/Feature/Livewire/PosScreenTest.php tests/Feature/SecurityMiddlewareTest.php` reported 53 tests and 125 assertions; `git diff --check` passed with no whitespace errors.
- `herd php artisan test tests/Feature/Livewire/ExpenseMutationAuthorizationTest.php` passed on 2026-10-14: 6 tests, 11 assertions. PHP syntax checks passed for `ExpenseList`, `ExpenseCategoryList`, and the focused test; `git diff --check` passed.
- `herd php artisan test tests/Feature/Livewire/RoleMutationAuthorizationTest.php` passed on 2026-10-14: 4 tests, 9 assertions. PHP syntax checks passed for `RolesList` and the focused test; `git diff --check` passed.
- `herd php artisan test tests/Feature/Livewire/StaffMutationAuthorizationTest.php` initially failed before assertions on 2026-10-15 with 5 `MultipleRootElementsDetectedException` errors and 0 assertions. After removing one confirmed unmatched create-modal closing div, the unchanged suite passed: 5 tests, 15 assertions. The staff view's raw div counts balance at 48/48; PHP syntax checks and `git diff --check` passed.
- Combined remaining-surface/security checkpoint on 2026-10-15 passed: `herd php artisan test tests/Feature/Livewire/ExpenseMutationAuthorizationTest.php tests/Feature/Livewire/RoleMutationAuthorizationTest.php tests/Feature/Livewire/StaffMutationAuthorizationTest.php tests/Feature/SecurityMiddlewareTest.php` reported 25 tests and 73 assertions. This verifies the three new families together with persisted deactivation, token/session revocation, POS access, throttling, and super-admin exception behavior; `git diff --check` passed.
- `herd php artisan test tests/Feature/Livewire/ServiceMutationAuthorizationTest.php tests/Feature/Livewire/ServiceWorkflowTest.php` passed on 2026-10-15: 9 tests, 34 assertions. Seven PHP syntax checks and `git diff --check` passed.
- `herd php artisan test tests/Feature/Livewire/SettingsMutationAuthorizationTest.php tests/Feature/Livewire/MasterSettingStorageTest.php` passed on 2026-10-16: 5 tests, 24 assertions. Ten PHP syntax checks and `git diff --check` passed.
- `herd php artisan test tests/Feature/Livewire/SensitiveReadAuthorizationTest.php` passed on 2026-10-16: 5 tests, 7 assertions. `PrintOrder` and test syntax checks plus `git diff --check` passed.
- `herd php artisan test tests/Feature/SecurityMiddlewareTest.php` initially passed on 2026-10-17 after session-bound POS reauthentication with 13 tests and 52 assertions. After adding direct `order_create` revocation coverage, the final focused run passed with 14 tests and 58 assertions. Controller/route/test syntax, route middleware inspection, `npm run build`, and `git diff --check` passed.
- Focused Playwright command `$env:E2E_PHP_BINARY='C:\Users\DELL\.config\herd\bin\php84\php.exe'; npx playwright test tests/e2e/pos-smoke.spec.js --grep "expired POS token preserves queue and resumes after re-authentication"` passed on 2026-10-18: 1 test passed, 14.7 seconds test time and 31.3 seconds total. This closes focused expired-token queue-preservation and same-user reauthentication/resume acceptance.
- Combined focused Playwright command for account switching and legacy recovery on 2026-10-18 reported 1 passed and 1 failed in approximately 1.5 minutes. Legacy explicit recovery passed in 13.1 seconds. Account switching stopped before its ownership assertions at the known intermittent service-type modal dismissal timeout and therefore did not invalidate the prior 2026-10-12 pass.
- Isolated Playwright rerun `$env:E2E_PHP_BINARY='C:\Users\DELL\.config\herd\bin\php84\php.exe'; npx playwright test tests/e2e/pos-smoke.spec.js --grep "same-browser account switching isolates and preserves each users offline work"` passed on 2026-10-18: 1 test passed, 25.8 seconds test time and 43.5 seconds total. This reconfirms the account-switch acceptance after the combined-run setup failure.
- Combined Phase 2 authorization checkpoint on 2026-10-18 passed: `herd php artisan test tests/Feature/Livewire/CustomerMutationAuthorizationTest.php tests/Feature/Livewire/ExpenseMutationAuthorizationTest.php tests/Feature/Livewire/OrderMutationAuthorizationTest.php tests/Feature/Livewire/OrderRecycleBinAuthorizationTest.php tests/Feature/Livewire/OrderRequestMutationAuthorizationTest.php tests/Feature/Livewire/PaymentVoidAuthorizationTest.php tests/Feature/Livewire/RoleMutationAuthorizationTest.php tests/Feature/Livewire/SensitiveReadAuthorizationTest.php tests/Feature/Livewire/ServiceMutationAuthorizationTest.php tests/Feature/Livewire/SettingsMutationAuthorizationTest.php tests/Feature/Livewire/StaffMutationAuthorizationTest.php tests/Feature/Livewire/PosScreenTest.php tests/Feature/SecurityMiddlewareTest.php` reported 102 tests and 253 assertions with 0 failures in 14.69 seconds.
- Final full PHP regression on 2026-10-18 passed: `herd php artisan test` reported 145 tests and 444 assertions with 0 failures in 33.55 seconds.
- Final production frontend build on 2026-10-18 passed: `npm run build` transformed 97 modules in 15.96 seconds and generated the PWA service worker with 57 precache entries (5827.99 KiB).
- Final `git diff --check` and reviewed working-tree diff passed on 2026-10-18. The reviewed changes match the documented Phase 2 authorization, shared-device, test, generated-build, and documentation scope; unrelated pre-existing untracked scratch/handoff files remain outside the phase changes.
- Existing Phase 1 evidence is foundational only and will not be treated as completion of remaining Phase 2 audit or acceptance gates.

## Decisions and exceptions

- On 2026-10-16 the user directed that Phase 2 be completed now rather than frozen or deferred, while limiting remaining work to essential and consequential risks. Remaining implementation/audit work is therefore prioritized to authorization or visibility bypasses, client-controlled target/file identifiers, financial/order/user/permission/configuration mutations, deactivation/permission/token/session/queue ownership, and externally shareable sensitive reads. Cosmetic defects, broad refactors, style cleanup, and low-risk UI-only behavior are excluded from Phase 2 unless they directly expose one of those risks.
- Approved on 2026-10-14: payment corrections use an immutable original plus linked reversal authorized by `payment_void`; actual money returned requires `payment_refund`; `payment_delete` is not an operational permission and does not govern order-deletion cascades.
- Current implementation interpretation: creation/edit separation is provided by the `order_create` Vue POS and the `order_edit` Livewire editor. Whether a future unified Vue shell should support edit-only users is an unresolved product/architecture decision, not a safe middleware-only change.
- The Phase 1 legacy draft recovery/export exception remains deferred to the mandatory pre-Phase-7 gate and is not part of Phase 2 scope.

## Current blockers and risks

- No unresolved consequential authorization or shared-device blocker remains under the user-approved Phase 2 scope. Final full-suite/build/diff verification and gate synchronization are still required before closure.
- A future unified Vue edit shell remains a deferred product/architecture decision requiring an edit API and ability design. The current Vue/API surface is creation-only, requires `order_create`, issues only `pos:access`, and does not expose editing; the independent Livewire editor requires `order_edit` and reauthorizes visible targets at save.
- Browser/manual payment-void modal acceptance remains broader UI acceptance work. The permission, visibility, immutable-reversal, audit, and duplicate/reversal-of-reversal guarantees are covered by focused and combined automated tests.
- The Phase 1 legacy draft recovery/export exception remains mandatory before Phase 7 and is not a Phase 2 blocker.

## Phase 2 gate

| Gate | Status |
|---|---|
| Sensitive-operation mutation audit | Passed under the approved consequential-risk scope: order/request/customer/payment/refund/void/split/merge/restore/delete plus expense, role, staff, service, settings, translation, recycle-bin, and sensitive receipt/request boundaries have documented dispositions and focused evidence |
| Creation/editing permission separation | Passed: creation-only Vue/API access requires `order_create` and scoped `pos:access`; independent Livewire order/request editing uses edit authority and save-time target reauthorization; a future unified Vue edit shell is explicitly deferred |
| Shared-device isolation | Passed: owner-scoped queue/draft/customer behavior, logout token revocation, same-browser account switching, session-bound reauthentication, permission refresh, expired-token preservation/resume, server-authoritative open-edit identity changes, and explicit legacy adoption are verified |
| Negative read-policy tests | Passed under the approved scope: staff catalog, customer children, active/trashed records, request ownership/elevated reads, receipt signature/staff visibility, recycle-bin family/tab/search isolation, and shared-device identity are covered |
| Negative mutation-policy tests | Passed under the approved scope: foreign UUID/client IDs, permission revocation/deactivation, order/request/customer/payment/refund/void/recycle-bin operations, expense/category, role, staff, service/type/addon, and consequential settings/translation mutations are covered; combined checkpoint passed 102 tests and 253 assertions |
| Shared-browser account-switch tests | Passed: focused real-browser two-account scenario on 2026-10-12 |
| Unsynced work ownership/preservation | Passed: account-switch, expired-token/reauthentication, explicit legacy recovery, and open-edit identity review establish preservation without cross-account reassignment |

Phase 2 **closed on 2026-10-18** under the user-approved consequential-risk scope. Every gate above passes. Final full regression, production build, syntax, and diff verification pass, and the closure is synchronized with `docs/engineering-roadmap.md`. The broader payment-void modal acceptance exception closed on 2026-10-22 with a passing real-browser test. The sole carried exception is the Phase 1 legacy draft recovery/export gate before Phase 7. On 2026-10-21 the user explicitly authorized commencing Phase 3 after payment-void acceptance passed; that transition condition is now satisfied.
