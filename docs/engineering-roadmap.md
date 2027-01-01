# Engineering Roadmap and Decision Register

Last reviewed: 2026-10-24

This register preserves phased decisions and deferred work across sessions. Items must not be started early without revisiting their entry criteria.

For the durable product and architecture context, consult `docs/system-context.md`. Update both documents when confirmed understanding or constraints change.

## Completed

- Dependency and frontend security remediation merged into `main`.
- Intervention Image compatibility migration completed.
- Permission, POS API, offline-sync, PWA, migration, route, and build validation completed.
- Public storage contract standardized and committed in `dc64335`.
- Customer action/DTO workflow tests added in `91f89aa`.
- Service workflow tests and the durable roadmap added in `2338bb8`.
- POS authorization/state characterization tests added in `9cd2ba6`.
- Master-settings logo/favicon storage tests added in `9b06390`.
- Payment/report authorization tests added in the current checkpoint.
- Durable system context and clarification-question register added in `docs/system-context.md`.
- Browser/manual acceptance checklist added in `docs/browser-acceptance-checklist.md`.

## Current Phase 0–10 checkpoint

- **Phase 0:** In progress. Local baseline, isolation, dependency map, and behavior documentation exist; hosted CI confirmation, approved backup/restore, production-engine upgrade testing, and decision approvals remain open.
- **Phase 1:** Closed on 2026-10-11. Customer identity reconciliation, durable IndexedDB transactions, queue ownership, draft restoration, duplicate-submit prevention, retry state, legacy `pos_drafts` disposition/retention, payload-v1 compatibility policy, and focused backend/browser coverage are implemented. The final full Playwright regression passed on 2026-10-10 with 14 tests and 0 failures; final `git diff --check` passed on 2026-10-11 with no whitespace errors after diff review. Legacy draft recovery/export verification is an accepted deferred exception and remains mandatory before Phase 7 removal.
- **Phase 2:** Closed on 2026-10-18 under the user-approved consequential-risk scope. Sensitive-operation auditing, independent creation/editing authorization, record visibility, scoped POS access, negative read/mutation policies, shared-device isolation, shared-browser switching, reauthentication, and unsynced-work ownership/preservation gates pass. Final verification: 145 PHP tests and 444 assertions passed; the production build passed; `git diff --check` passed. The broader payment-void modal acceptance exception closed on 2026-10-22 with a passing focused real-browser test. The Phase 1 legacy recovery/export exception remains mandatory before Phase 7.
- **Phase 3:** In progress. The financial contract was approved on 2026-10-24. Standalone payment/refund locking, permission/type/amount validation, deterministic two-decimal totals, discount bounds, and creation empty-order/quantity/payment validation are implemented; update aggregate invariants, historical edit behavior, revisions, retries, and concurrency scenarios remain open.
- **Phases 4–10:** Not started or authorized.

Detailed checklists and verification evidence are maintained in `docs/tidypos-plan/`. The closed durable Phase 2 record is `docs/tidypos-plan/phase-2-status-addendum.md`; the closed Phase 1 record is `docs/tidypos-plan/phase-1-status-addendum.md`. Update the applicable phase file at every implementation/test checkpoint; do not infer completion of a later phase from foundational work delivered earlier.

## Completed phase: workflow-test expansion

Proceed incrementally and keep production behavior unchanged unless a test identifies a concrete defect.

1. Customer action tests — complete.
2. Service creation/edit/icon tests — complete.
3. POS authorization and state characterization tests — complete.
4. Master settings logo/favicon storage tests — complete.
5. Payment and report authorization tests — complete.
6. Full regression and browser/manual acceptance planning — next phase.

Do not include the unresolved customer Excel export in unrelated tests.

## Completed phase: Phase 1

Phase 1 closed on 2026-10-11. Focused automated verification passes for customer reconciliation, offline-order synchronization, storage-failure retention, full draft reload, duplicate checkout prevention, legacy queue adoption, customer-to-order mapping, and the online Livewire POS route. The production frontend build and PHP regression pass. The final full Playwright regression passed on 2026-10-10 (`npm run e2e`: 14 tests, 0 failures, approximately 2.7 minutes), and final `git diff --check` passed on 2026-10-11 with no whitespace errors after review confirmed the expected Phase 1 source, test, generated build, and documentation changes. Legacy `pos_drafts` disposition/retention and payload-v1 compatibility policies are documented. Recovery/export verification is the sole accepted deferred exception and remains mandatory before Phase 7 removes the legacy POS or storage.

## Completed phase: Phase 2

Phase 2 closed on 2026-10-18 under the user-approved consequential-risk scope. Authorization is enforced at consequential mutation boundaries; creation-only Vue/POS API access is separated from Livewire editing; target visibility, permission changes, deactivation, client-controlled identifiers, receipt/request reads, and operational void/refund policies have focused negative evidence. Shared-device account switching, token expiry/reauthentication, explicit legacy adoption, and queue/draft/customer ownership preservation are browser-verified. Final `herd php artisan test` passed 145 tests and 444 assertions, `npm run build` passed with 97 modules and 57 PWA precache entries, and final `git diff --check` passed. The focused real-browser payment-void scenario passed on 2026-10-22 (1 test, 11.7 seconds test time; 28.8 seconds total), closing the broader modal acceptance exception.

## Active phase: Phase 3

The user explicitly authorized Phase 3 on 2026-10-21, conditional on passing payment-void browser acceptance; that condition passed on 2026-10-22. The financial contract was approved on 2026-10-24, and implementation is underway. After restoring the roadmap evidence, the focused creation/payment/authorization/totals checkpoint passed 37 tests and 88 assertions in 16.77 seconds. Update aggregate invariants, historical edit behavior, revisions, retries, and concurrency scenarios remain open. The authoritative checklist and evidence record is `docs/tidypos-plan/phases-3-4-finance-and-sync.md`. Phase 4 remains unstarted and unauthorized.

The broader browser/manual acceptance checklist in `docs/browser-acceptance-checklist.md` remains required for workflows not covered by the focused Phase 1 automation. Do not claim those behaviors are verified until manually exercised.

## Approved future architecture phase: frontend/backend alignment

Entry criteria: workflow coverage is stable and POS behavior is characterized.

1. Extract POS state-to-`OrderData` mapping into a dedicated builder/action.
2. Test new-order, edit-order, approval-request, payment, and offline payload variants.
3. Review whether child Livewire components provide measurable value.
4. If justified, extract one child component at a time: customer selection, payment UI, then cart UI.
5. Run regression tests after each extraction and browser-test the affected workflow.

Do not perform an all-at-once `PosScreen` rewrite. Do not add a third-party state-management package unless a specific requirement emerges.

## Deferred integration-hardening phase: WhatsApp

Entry criteria: current workflow phase is complete and queue/idempotency behavior is specified.

1. Extract POST signature validation into `VerifyWhatsAppWebhook` middleware.
2. Keep GET verification-token handling separate.
3. Introduce a verified payload object.
4. Introduce `ProcessWhatsAppMessage` as a queued job.
5. Define retry, duplicate-delivery, failure, and observability behavior before implementation.
6. Add mocked integration tests for valid, invalid, duplicate, malformed, and retry cases.

Current controller behavior is protected and tested; this is deferred hardening, not an unaddressed authentication gap.

## Conditional infrastructure backlog

### Redis/Horizon

Evaluate only when queue volume, latency, database contention, or operational monitoring justifies it. Requires provisioning, worker supervision, retry policy, failed-job monitoring, staging validation, and deployment documentation.

### Laravel Reverb / collaborative POS

Evaluate only after the business confirms a real multi-terminal collaboration requirement. Requires authorization channels, event design, conflict/version policy, and multi-session browser tests. Reverb alone does not solve concurrent-edit conflicts.

## Separate deferred defects and hygiene

- Customer Excel export: `CustomersList::downloadFile()` references missing `App\\Exports\\CustomersExport`; define columns and authorization before implementation.
- Pint/style cleanup: run as a separate controlled quality task, not mixed with behavior changes.
- Composer audit: retry when Packagist DNS/network access is available.
- Browser/manual authenticated workflow validation: required for UI, upload, printing, and real offline/PWA behavior.
- Remote synchronization: local `main` contains commits not yet pushed to `origin/main`.

## Change-control rules

- Keep focused commits by concern.
- Run PHPUnit, build, syntax, and diff checks after each implementation batch.
- Do not claim browser behavior from route registration or backend tests.
- Do not create deployment artifacts or alter infrastructure silently.
- Update this register when a deferred item changes status or its entry criteria are met.
- Update `docs/system-context.md` when a product rule, architecture constraint, or clarification question is confirmed or changed.
