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
| `0.3.0` | Fix a customer AEAT refused: `verifactu:fix-customer`, `verifactu:correct` by uuid | `Review`   | [0.3.0-fix-the-customer.md](0.3.0-fix-the-customer.md) | —      |
| `1.0.0` | Stable: the second app in production             | `Pending`  | —                                                        | —      |

Status: `Pending` · `Planning` · `Building` · `Review` · `Done` · `Blocked`

---

## Current position

**`0.3.0` built and reviewed (2026-12-02), awaiting `package-close`.** T1–T5 `Verified` ([tracker](0.3.0-progress.md)). `verifactu:fix-customer {invoice}` shows the invoice's status and AEAT's error with the service's meaning and fix (`Verifactu::listAeatErrorCodes()`), then corrects the customer (R4 by replacement through the app's `CorrectsCustomers`) or cancels. By the owner's decisions that day it refuses no status or error and makes no tax-ID check of its own: the service judges, and its refusals reach the app. `verifactu:correct` takes the uuid and asks for the description. `composer test` green (497 tests), mutation 93.51% (before the F019 change and the fake's check order, which follows the service team's answer the same day; to be rerun by `package-close`), milestone `/code-review` clean. F019 (an R4 for a pending original) fixed the same day: the service now refuses it with `invoice_awaiting_aeat` (service `7a73677`), the fake mirrors it, and the README says to wait for the original's answer. Carried findings as before: F013 (P2), F016, F017, F018 (P3) open; F008, F009, F012 (P3) fixed, not yet verified. Nothing committed. Not to be released until the owner says so. `package-close 0.3.0` began 2026-12-02: the `laravel:laravel-simplifier` run applied five changes (integer keys `int` or `integer` and `\A\d+\z` in `FindsInvoices`; `fix-customer` catches `VerifactuException|InvalidArgumentException` like its siblings, with a missing-token test; `isNotOnVerifactu()` on the trait and the interface; `anyFilled()`; the cancel question moved into `fix()`); `composer test` green (498 tests), mutation 93.61%. `orchestra/testbench` updated to 11.3.1 (owner); `composer test` green again on the new lock. Gates 1–6 pass. Gate 4, shown in the workbench against the local service in Test (Horizon and the scheduler running, `composer serve` receiving webhooks): two invoices to `00000000T` "Wrong name" rejected by AEAT with 1239; `Verifactu::listAeatErrorCodes()` answered 19 codes, `default_fix` `correction`, equal to the fake's snapshot; `verifactu:fix-customer <uuid> --tax-id=A15022510 --name="Acme S.L." --no-interaction` showed the status, 1239 with the service's meaning and fix `corrective_invoice`, and queued an R4 (replacement, `corrected_tax_base`/`corrected_tax_amount` `0.00`, total 324.20) that AEAT accepted (CSV `A-37F89MKL9KNSRC`); `verifactu:correct <uuid> --no-interaction` sent invoice 2's record again unchanged (rejected again, same customer); `fix-customer <uuid> --cancel --no-interaction` cancelled it at AEAT (`cancelled`). The description question needs a terminal: shown by the suite only. Done when 2's tax-ID check was dropped by the owner's option A. **Next:** gate 7 (the owner's app-name grep) and gate 8 (the owner's commit), then `package-close 0.3.0` archives and records Done.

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
