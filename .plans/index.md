# Laravel Verifactu delivery board

The single place that answers **"where am I and what do I run next?"** for this package.

- **Findings ledger:** `.reviews/findings.md`
- **History:** `.plans/done/`
- **The API it wraps:** the Verifactu service's public docs and OpenAPI file, through the `verifactu-docs` MCP server (`.mcp.json`)

Run `/package-status` at the start of any session. It reads this file and tells you the next command.

This repository is public: no file ever names the company's apps. They are "the first app" and "the second app".

---

## The loop

| #   | Step   | Command                                                    | Gate                                                                                         |
| --- | ------ | ---------------------------------------------------------- | -------------------------------------------------------------------------------------------- |
| 1   | Orient | `/package-status`                                          | —                                                                                            |
| 2   | Plan   | `create-plan` → `.plans/<id>-<slug>.md`, then `decomplex`  | **The owner reviews the plan before any code is written**                                    |
| 3   | Build  | `implement-plan` (tracker `.plans/<id>-progress.md`)       | Each task: `composer test` green                                                             |
| 4   | Review | `/code-review`, `/security-review`                         | Unfixed findings land in `.reviews/findings.md`                                              |
| 5   | Close  | `/package-close <id>`                                      | Simplifier run · no open/fixed P0/P1 · `composer test` and mutation green · Done when shown   |

**Everything happens on `main`:** no branches, no PRs. Commits are pushed when the owner asks. GitHub's `tests.yml` runs only when started by hand; local `composer test` is the gate.

### Skills by step

Load every matching skill **before** writing. Each plan task names its skills and agents.

| Step   | Skills and agents                                                                                                                         |
| ------ | ----------------------------------------------------------------------------------------------------------------------------------------- |
| Plan   | `create-plan`, `decomplex`, `kiss-dry-yagni`, `grill-me`; docs through the `verifactu-docs` MCP and the `docs-explorer` agent              |
| Build  | `laravel-best-practices`, `spatie-laravel-php`, `testing-best-practices`, `package-scaffold`, `package-testing`; `spatie-security` for webhooks, tokens and secrets; `spatie-version-control` for commits |
| Review | `/code-review`, `/security-review`                                                                                                        |
| Close  | `/package-close <id>`, agent `laravel:laravel-simplifier`; `package-release` to tag                                                       |

---

## Milestones

| ID      | Milestone                                        | Status     | Plan                                                     | Closed |
| ------- | ------------------------------------------------ | ---------- | -------------------------------------------------------- | ------ |
| `0.1.0` | First release: issue, batch, fix, cancel, webhooks | `Done`     | [done/0.1.0-laravel-package.md](done/0.1.0-laravel-package.md) | 2026-11-20 |
| `0.2.0` | Laravel's helpers, references by full number | `Done`     | [done/0.2.0-laravel-helpers.md](done/0.2.0-laravel-helpers.md) | 2026-11-25 |
| `0.3.0` | Fix a customer AEAT refused: `verifactu:fix-customer`, `verifactu:correct` by uuid | `Done`     | [done/0.3.0-fix-the-customer.md](done/0.3.0-fix-the-customer.md) | 2026-12-02 |
| `0.4.0` | Fix an invoice, or its customer, by number: `verifactu:fix-invoice`, `verifactu:fix-customer` for the customer's data | `Done`     | [done/0.4.0-fix-the-invoice.md](done/0.4.0-fix-the-invoice.md) | 2026-12-02 |
| `1.0.0` | Stable: the second app in production             | `Pending`  | —                                                        | —      |

Status: `Pending` · `Planning` · `Building` · `Review` · `Done` · `Blocked`

---

## Current position

**`0.4.0` released (2026-12-02) as `v0.4.0`, GitHub and Packagist.** Plan and tracker in [done/](done/0.4.0-fix-the-invoice.md). `verifactu:fix-invoice` (0.3's `fix-customer`, now also correcting the customer on a real sale), a new `verifactu:fix-customer` that corrects only the customer in the app, `CorrectsCustomers` split into `correctCustomer()` and `correctiveInvoiceTo()`, and every command finds an invoice by its number as printed. Carried findings: F013 (P2), F014, F016, F017, F018, F020 (P3) open; F008, F009, F012, F019 (P3) fixed, not yet verified. **Next:** the first app upgrades and implements the hook's two methods, and the service's alerts and docs move to `fix-invoice <number>` in its own repository, after the release.

---

## Held dependencies

Packages `composer outdated --direct` lists that stay where they are, and why. `package-close` accepts these.

| Package             | Held at  | Available | Blocker                                                                                                                       | Since      |
| ------------------- | -------- | --------- | ----------------------------------------------------------------------------------------------------------------------------- | ---------- |
| `laravel/framework` | 13.44.1  | 13.45.0   | A problem with `laravel-json-api/laravel` on 13.45 ([PR #333](https://github.com/laravel-json-api/laravel/pull/333#discussion_r4731071443)). Owner's decision. | 2026-12-01 |

---

## Open decisions

A decision the owner has not made is a stop, not an assumption.

None.

---

## History

| Date       | Event                                                                                                     |
| ---------- | --------------------------------------------------------------------------------------------------------- |
| 2026-11-19 | `0.1.0` plan approved (owner); decomplex review folded in (DEX-001–003 applied, DEX-004 kept).            |
| 2026-11-19 | Package scaffolded from Laravel's official skeleton; workflow, board and skills set up (T1).              |
| 2026-11-20 | `0.1.0` released (`v0.1.0`, GitHub and Packagist) and closed; plan archived to `.plans/done/`.            |
| 2026-11-24 | `0.1.1` released (`v0.1.1`, GitHub and Packagist): `Verifactu::fake()` numbers invoices `SERIES-YYYY-NNNNN` by issue year, as the service now does. `composer test` green (418 tests), `composer test:mutate` 94.59%; Laravel simplifier and code simplifier run. |
| 2026-11-25 | `0.2.0` released (`v0.2.0`, GitHub and Packagist) and closed; plan archived to `.plans/done/`. Laravel's helpers through Rector and an arch rule, Laravel 13.44+, references by full number, `taxLines()` a collection, retries through `$backoff`, the Boost guideline and skill checked in a scratch app. `composer test` green (436 tests), `composer test:mutate` 94.41%. |
| 2026-11-25 | `0.2.1` (from the service's docs audit, point 8): `Verifactu::fake()` answers tax-ID checks as the service does in the token's environment (`not_checked` in Test, `identified` in Live); `taxIdCheck()` still plays any answer with any token (owner's decision). README and Boost skill: the wizard's seven columns, and Test vs Live (no AEAT tax-ID lookup in Test; Live's own numbering). Laravel simplifier review applied. `composer test` green (442 tests), mutation 94.44%. Released as `v0.2.1` (GitHub and Packagist); close gate passed afterwards, Done when shown by a real Test check answering `not_checked`. |
| 2026-11-26 | `0.2.2` released (`v0.2.2`, GitHub and Packagist): Laravel 13.43 or later (was 13.44); the package needs only `releaseUsingBackoff()`, added in 13.43.0. Not recorded on the board at the time. |
| 2026-12-01 | `0.2.3` released (`v0.2.3`), a patch: `Verifactu::fake()` works in an app whose dates are immutable (`VerifactuFake::now()` typed `CarbonInterface`). Laravel simplifier review: nothing to change. `composer test` green (443 tests), mutation 94.44%. `laravel/framework` held at 13.44.1 (owner: `laravel-json-api/laravel` on 13.45). Gates 6 (skills) and 7 (app names) not run before the release. |
| 2026-12-02 | `0.3.0` plan written (Draft) from the owner's brief: `verifactu:fix-customer`, `InvoiceData::correctingCustomer()`, the `CorrectsCustomers` hook, `verifactu:correct` by uuid. Decomplex DEX-001 applied. Revised for the service's `GET /aeat-error-codes` (`Verifactu::listAeatErrorCodes()`); approved by the owner. |
| 2026-12-02 | `0.3.0` built: T1–T5 verified, option A (no status or error gate), the command's tax-ID check removed, milestone review clean. |
| 2026-12-02 | `0.3.0` closed. `laravel:laravel-simplifier`: five changes applied (integer keys `int`/`integer` and `\A\d+\z` in `FindsInvoices`; `fix-customer` catches `VerifactuException\|InvalidArgumentException`, with a missing-token test; `isNotOnVerifactu()`; `anyFilled()`; the cancel question moved into `fix()`). `orchestra/testbench` 11.3.1 (owner). `composer test` green (498 tests), mutation 93.61%. Done when shown in the workbench against the local service in Test: two invoices rejected by AEAT with 1239; `listAeatErrorCodes()` 19 codes, equal to the fake's snapshot; `fix-customer` by uuid issued an R4 by replacement (`0.00`/`0.00`) that AEAT accepted (CSV `A-37F89MKL9KNSRC`); `verifactu:correct` by uuid sent a record again; `fix-customer --cancel` cancelled the other at AEAT. Skills equal the service's copies; no app names. Committed `73f8954`; plan archived. |
| 2026-12-02 | `0.3.0` released (`v0.3.0`, GitHub and Packagist). The changelog's Unreleased section named `v0.3.0` before the tag and used as the release notes; the `update-changelog` workflow then had nothing to add. |
| 2026-12-02 | `0.4.0` plan written (Draft) from the owner's brief: `verifactu:fix-invoice` (no alias: no app code calls the old name), `findInvoice()` by number between the uuid and the key, a duplicate number asks for the uuid. Revised: `fix-customer` stays to correct the customer's data, the hook splits into `correctCustomer()` and `correctiveInvoiceTo()`, a customer id is out of scope (owner). The service's alert lines are planned in the service's repository, after the release. |
| 2026-12-02 | `0.4.0` plan approved by the owner: `fix-customer {invoice}` corrects the customer in the app it is installed in, found through one of their invoices. |
| 2026-12-02 | `0.4.0` closed. Built T1–T4, reviewed (T1–T3 review: two P3s applied, two plan rewordings, F020 logged; milestone `/code-review`: nothing to change). `laravel:laravel-simplifier`: two changes applied (`askForCustomer()` throws, `findInvoice()`'s key lookup returns early), no behaviour change. `composer test` green (509 tests), mutation 93.72%. Done when shown in the workbench against the local service in Test: `verifactu:correct PACKAGET01-2026-00001` by number; `PACKAGET01-2026-00004` rejected by AEAT with 1239, `verifactu:fix-invoice` by its number corrected an unsent invoice of the customer and issued the R4 `PACKAGET01-2026-00005`, which AEAT accepted (CSV `A-K6RJQAH9UHF9Y4`); `verifactu:fix-customer PACKAGET01-2026-00002` corrected an unsent invoice and queued nothing. Skills equal the service's copies; no app names; `laravel/framework` still held at 13.44.1. Plan archived; not committed (owner's call). |
| 2026-12-02 | `0.4.0` released (`v0.4.0`, GitHub and Packagist): committed `fba7320`, the changelog's Unreleased section named `v0.4.0` and used as the release notes; the `update-changelog` workflow had nothing to add. |
