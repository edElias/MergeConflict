# MergeConflict
A local web-based public treasury dashboard for tracking funds, commitments, transactions, cash availability, alerts, and ML-assisted cash-flow forecasts.

## Running locally

Requires PHP 8.1 or newer. From the repository root:

```
php -S localhost:8000 -t public
```

Then open http://localhost:8000 (redirects to the login page).

## Project layout

```
public/              Web root served by PHP
  index.php          Entry point (redirects to login)
  login.php          Login page (MER-7)
  dashboard.php      Authenticated dashboard shell (MER-7)
  includes/          Shared header, navigation, and footer partials
  assets/css/        App styles layered on Bootstrap 5
  assets/js/         Client-side scripts
```

### Login form contract (frontend ↔ PHP auth, MER-7 / MER-9)

- `login.php` POSTs `username` and `password` to `authenticate.php`.
- On failed login, redirect to `login.php?error=1` (shows a non-specific error).
- `logout.php` ends the session and redirects to `login.php?logged_out=1`.
- Protected pages redirect to `login.php?expired=1` when there is no valid session.



## Authentication database setup

Requires PHP 8.1 or newer with PDO SQLite enabled.
From the repository root, initialize the database before starting the app:

```powershell
& "C:\xampp\php\php.exe" scripts/init_db.php
```

If PHP is on your PATH, use `php scripts/init_db.php`.

This creates `data/app.sqlite`, creates the `users` table, and adds
a mock admin with a hashed password. Running it again preserves
the existing user.

### Local mock login

- Username: `admin`
- Password: `password123`

These credentials are for local demonstration only.

### Run authentication tests

```powershell
& "C:\xampp\php\php.exe" tests/auth_test.php
```

Expected result: five PASS messages confirming:

- Exactly one mock admin exists.
- The stored value is a recognized password hash.
- The stored value differs from the mock password.
- The correct password passes verification.
- An incorrect password fails verification.

The generated database is excluded from Git. Each teammate should
initialize their own local database.
## Fund summaries (MER-29)

`funds.php` lists active standard and custom funds with their current
balance, committed amount, and projected 30-day balance. Each fund opens
`fund.php?id=…`.

Projected 30-day balances are **dummy values** in the `fund_projections`
table (`source = 'dummy'`) until the ML forecast is ready. The forecast
should overwrite those rows and set `source = 'ml'`.

Re-run `php scripts/init_db.php` after pulling to add the sample custom
funds and dummy projections; it doesn't touch other data.

```powershell
php tests/fund_summary_test.php
```

## Edit fund information (FUND-04)

The **Edit fund** button on `fund.php` opens `fund_edit.php?id=…`, where the
fund name, type (standard/custom), restriction designation
(unrestricted/restricted), and description can be changed. Balances and the
fund's transactions, commitments, and expected inflows are never modified.
Blank or duplicate names, unknown types or designations, and descriptions over
500 characters are rejected with a message and nothing is saved.

The `restriction` and `description` columns are added automatically (schema
version 2 in `public/includes/schema.php`); existing funds start as
unrestricted with no description.

```powershell
php tests/fund_edit_test.php
```

## Profile & settings and password reset (MER-26)

- `profile.php` (user menu → Profile & settings): profile photo, first/last
  name, phone number, read-only username and role, and change password.
  Photos are stored in `data/avatars/` (not in Git) and served by `avatar.php`
  to signed-in users only.
- `forgot.php` → `reset.php`: reset with a 6-digit code that expires in
  5 minutes. Five wrong codes lock that account's reset for 15 minutes
  (tracked in `password_resets`, so resending doesn't clear it). The code is still the AUTH-05 demo code `123456` until real SMS
  is added. Unknown usernames get the same screens, so the page doesn't reveal
  which accounts exist.
- Passwords must be at least 8 characters.

New columns and tables (profile fields, fund type, projections, reset
attempts) are added automatically the first time the app opens an older
database (`public/includes/schema.php`). Re-run `php scripts/init_db.php`
to get the sample data.

```powershell
php tests/account_test.php
```

## Archived funds (MER-36)

- `funds_archived.php` lists archived funds; the Funds page links to it.
- `fund.php` shows an archived fund read-only, with all of its preserved
  records. `fund_edit.php` sends archived funds back to that page.
- `fund_reactivate.php` confirms and returns a fund to active use. Only the
  fund's active flag and archive date change.

Re-run `php scripts/init_db.php` after pulling to add the sample archive date
and history for Riverfront Festival 2025.

```powershell
php tests/fund_reactivate_test.php
```

## Page shells (MER-15, MER-16, MER-17, MER-18)

`transactions.php`, `inflows.php`, `alerts.php`, and `forecast.php` follow the
Figma layouts and are linked from the sidebar. They show no data yet, and their
buttons and filters stay disabled until each page is connected.

## Fund information (MER-34)

`fund.php` shows a fund's balances plus its expected inflows and expected
outflows (commitments) due in the next 30 days, and tabs for its transactions,
commitments, and expected inflows. The queries are in
`includes/fund_info_data.php`.

Re-run `php scripts/init_db.php` after pulling to add sample records for the
active funds. Their dates are relative to the day you run it, and each fund's
commitments add up to its committed amount.

```powershell
php tests/fund_info_test.php
```

## Filter transactions (MER-54)

`transactions.php` filters by fund (including archived funds), type, and a
date range, and searches descriptions and categories. Filters combine and are
kept in the URL; **Clear filters** returns to the full history. Invalid values
are ignored with a message. The filter logic is in `includes/transaction_data.php`.

```powershell
php tests/transaction_filter_test.php
```

## Transaction history (MER-53)

`transactions.php` lists every posted transaction, newest first, with its date,
description, fund, category, type, and amount. Transactions of archived funds stay
listed, labeled **Archived**. Posted values are read-only: no page edits them and
the database refuses changes.

```powershell
php tests/transaction_history_test.php
## Shared financial source of truth (MER-49)

The dashboard and fund pages read the same calculated balances (FIN-01).
Restricted cash is the balance of funds whose restriction designation is
**Restricted**; the rest is unrestricted, so the two always add up to total
cash. The old hand-entered `funds.restricted_cash` value is no longer used.
Committed amounts never change total cash.

Re-run `php scripts/init_db.php` once after pulling: it marks the sample
special-purpose funds (Special Revenue, Capital Projects, Debt Service,
Downtown Parks Grant) as restricted. Change a fund's designation on its Edit
page.

```powershell
php tests/financial_source_test.php
```

## SQLite schema (MER-51)

| Table | Relationship and purpose |
|---|---|
| `funds` | `id` is the internal primary key. `fund_code` is an optional, unique identifier for matching funds during CSV imports. `opening_balance_date` stores the effective date of the existing `opening_balance`. |
| `transactions` | Each posted transaction belongs to one fund through `fund_id`. Imported transactions store `import_source` and `source_record_id` together. The pair must be unique. Manual and legacy transactions can leave both fields empty (`NULL`). |
| `commitments` | Each commitment belongs to one fund through `fund_id` and records a planned expense. |
| `expected_inflows` | Each expected inflow belongs to one fund through `fund_id` and records anticipated revenue. |

One fund can have many transactions, commitments, and expected inflows.
Commitments and expected inflows are planning records and do not post cash activity.

Schema version 9 extends the existing tables. The approved municipal fund
configuration, including assigning fund codes and opening balance dates,
is part of MER-52.


## Cedar Hollow seed dataset (MER-61)

`data/seed/cedar_hollow/` holds a small development dataset of posted transactions
across the six FUND-02 funds, with expected balances, a 15-row importer sample,
test rows for duplicate and invalid-record handling, and the data contract (v0.2,
confirmed with MER-60). Its README lists the issues found before the full simulation.

```powershell
php scripts/validate_seed.php data/seed/cedar_hollow/transactions.csv
php tests/cedar_hollow_seed_test.php
```

## Cedar Hollow simulated history (MER-62)

`data/simulation/cedar_hollow/` holds the simulated 2022 to 2025 history for the ML
work: 4,161 posted transactions across the six funds in the seven contract columns,
opening at $18,750,000.00 on 2022-01-01, plus the planning records known in advance,
transfer pairs, expected balances, and a manifest with versions and hashes. Categories
use the 17 Phase 2B names; their mapping to contract v0.2 is proposed, not approved. The
data is simulated and separate from the 2026 fixtures in `data/seed/cedar_hollow/`. Its
README documents the openings, patterns, files, and the handoff to ML-01.

```powershell
python3 ml/simulate_cedar_hollow.py
python3 ml/test_simulate_cedar_hollow.py
php scripts/validate_seed.php data/simulation/cedar_hollow/transactions.csv --source=cedar-hollow-sim-v1 --profile=phase2b
```

## Prepared history for forecasting (MER-63, ML-01)

`ml/prepare.py` checks the simulated history's version and file hashes, validates every
record (invalid ones are reported with line and reason and left out), reconciles all six
funds to the cent, and writes the organization-wide daily and weekly cash flow, split into
scheduled and unscheduled activity, to `data/prepared/cedar_hollow/` with a validation
report, a reconciliation report, and a manifest of versions, hashes, and transformations.
Its `as_of`, `horizon_groups`, and `outcomes` functions give the forecasting tickets the
leakage-safe view at any forecast origin. Its README documents the rules, the week
conventions, the chronology, and the limitations.

`prepare.py` and its test need only Python 3. The model tickets use the pinned packages in
`ml/requirements.txt`; create the virtual environment once (`.venv/` is ignored by Git; on
macOS use `python3 -m venv .venv` and `.venv/bin/python`):

```powershell
py -3 -m venv .venv
.venv\Scripts\python -m pip install -r ml/requirements.txt
```

```powershell
python ml/prepare.py
python ml/test_prepare.py
```

## Organization-wide ML prediction (MER-64, ML-02)

`ml/model.py` predicts the organization-wide residual net cash movement (activity not already in
known planning records) for the five horizon groups after a forecast origin (t+1..t+7, t+8..t+14,
t+15..t+21, t+22..t+28, t+29..t+30), each with an 80% interval. The model is a ridge regression
on calendar counts: payroll cycle, day of month, month, and tax-distribution days. It was chosen
on 2024 to mid-2025 development origins against same-days-last-year and other simple references,
refit once on outcomes through 2025-07-01, and frozen. `data/models/cedar_hollow/` holds the
model, its record (versions, dataset hashes, development results), and the ML forecast for
November 2025 from 2025-10-31. Its README documents the choice (OD-06), the protocol, the
results, including where the simple references do better, and the limitations. The data is
simulated.

```powershell
.venv\Scripts\python ml/model.py train
.venv\Scripts\python ml/model.py predict
.venv\Scripts\python -m unittest discover -s ml -p "test_*.py"
```

`.gitattributes` turns off line-ending conversion for `data/simulation/`, `data/prepared/` and
`data/models/cedar_hollow/`, whose files are checked by their byte hashes.

## Combined cash forecast (MER-65, ML-03)

`ml/combine.py` combines posted organization cash at a forecast origin, the commitments and
expected inflows still open then (Planned or Expected; each counted once, in the week of its
effective date), and the ML estimate, into five weekly ending balances over 30 days: one known
only, one with the ML estimate. Overdue open records are listed but not added. It only reads
data. `data/forecast/cedar_hollow/combined_forecast.json` is the saved forecast from
2025-10-31 that the app reads (contract v1.1); its README documents the rules, the file format,
the evidence on overdue records, and the limitations. The data is simulated.

```powershell
.venv\Scripts\python ml/combine.py
.venv\Scripts\python ml/combine.py check
.venv\Scripts\python -m unittest discover -s ml -p "test_*.py"
```

## Saved forecast run in CivicFunds (MER-66)

`getForecastRun()` in `includes/forecast_run_data.php` reads and validates the saved forecast
(`data/forecast/cedar_hollow/combined_forecast.json`), and `forecast_run.php` returns the same
result as JSON to signed-in users. PHP only reads the file: it never runs Python. A missing or
invalid file is reported as "forecast unavailable" with a reason and no numbers. The Forecast
page and dashboard preview are not connected yet (MER-67, MER-71). The interface is documented
in `docs/forecast_interface.md`.

MER-68 (ML-05): `forecast_run.php` now returns `getCurrentForecast()`
(`includes/forecast_current_data.php`): the saved run with the app's Planned commitments and
Expected inflows on active funds layered on top, recalculated on every request. Records dated
inside the run's 30 days are added to their week, earlier ones are listed as overdue, and the
ML estimate is unchanged. A failure is reported as `recalculation_failed` with no numbers.

```powershell
php tests/forecast_run_test.php
php tests/forecast_run_real_test.php
php tests/forecast_run_endpoint_test.php
php tests/forecast_recalculation_test.php
php tests/forecast_current_test.php
```

## ML model evaluation (MER-69, ML-06)

`ml/evaluate.py` scores the frozen model once on the final period (forecasts made 2025-07-01
to 2025-12-01) against non-ML baselines on the same origins, inputs, and targets, and
evaluates the November demo forecast. The initial comparison (December 6, 2026) is in
`docs/ml_model_evaluation.md`: the "same days last year" baseline beat the model on that
period. Results are in `data/evaluation/cedar_hollow/`. Accuracy figures stay in that report
and the presentation, not on any page of the app. The data is simulated.

```powershell
.venv\Scripts\python ml/evaluate.py
.venv\Scripts\python -m unittest discover -s ml -p "test_*.py"
```

## Edit planning records (PLAN-03)

Each row on **Inflows & Commitments** has an **Edit** link that opens
`planning_edit.php?type=commitment|inflow&id=…`. The name, amount, date, fund,
description, and status can be changed; the existing record is updated in place.

- Commitment statuses are Planned, Completed, and Cancelled; inflow statuses are
  Expected, Received, and Cancelled. Only Planned commitments and Expected inflows
  count in the 30-day totals on the Inflows, fund, and Forecast pages.
- A commitment counts toward its fund's committed total while it is Planned, so
  changing its amount, fund, or status adjusts that total (and the dashboard).
  As on create, a commitment can't grow past the fund's uncommitted cash.
- Editing never creates or changes a posted transaction, and balances don't change.
- Records on archived funds are read-only until the fund is reactivated.

Schema version 8 adds no new columns: it re-applies MER-38's `expected_inflows`
`source` and `status` columns, which databases already at version 7 never received.

```powershell
php tests/planning_edit_test.php
```

## Planning records in the financial model (MER-59)

Commitments and expected inflows are plans, not cash. A fund's balance still comes
only from its opening balance and posted transactions (FIN-01).

- A fund's **committed** amount is calculated: the total of its **Planned**
  commitments (`fund_committed_sql()` in `includes/fund_balance.php`). The dashboard,
  Funds page, and fund pages all use it, and uncommitted = balance - committed.
  Completed and Cancelled commitments don't count. The stored
  `funds.committed_funds` value is no longer used.
- Only Planned commitments and Expected inflows count in the 30-day totals.
- Every planning record must point at an existing fund (database foreign key), and
  new or edited records must use an active fund. The Inflows & Commitments list
  shows records on active funds only, like its totals; records on archived funds
  stay stored and appear on that fund's page.

Re-run `php scripts/init_db.php` once after pulling if a fund shows less committed
than before: older databases may have a stored committed amount with no commitment
records behind it, and the script adds the sample commitments that match it.

```powershell
php tests/planning_model_test.php
```

## Transaction details (MER-76)

Select a transaction's description on `transactions.php` to open `transaction.php`,
which shows its amount, direction, date, fund, category, description, and ID, plus
where it came from: entered in CivicFunds, imported, or a **simulated import**
(Cedar Hollow). Import source fields are shown once the transactions table has
them (`TRANSACTION_SOURCE_FIELDS` in `includes/transaction_data.php`). The page is
read-only, and **Back to transactions** keeps the list's filters.

```powershell
php tests/transaction_details_test.php
```
