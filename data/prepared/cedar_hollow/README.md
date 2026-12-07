# Cedar Hollow prepared history (MER-63, ML-01)

> **Simulated data.** Everything here is derived from the simulated Cedar Hollow history in
> `data/simulation/cedar_hollow/`. Label any result built on it as simulated.

The validated, reconciled, organization-wide cash flow that the forecasting tickets
(MER-64 model, MER-65 combined forecast, MER-69 evaluation, MER-66 PHP integration) build
on, and the reports that show it conforms to the data contract.

| | |
|---|---|
| Preparation | `ml/prepare.py`, preparation version 1.0.0 |
| Dataset consumed | Cedar Hollow simulated history 1.0.0 (scenario `cedar-hollow-2022-2025`, generator 1.0.0, seed 62) |
| Source namespace | `cedar-hollow-sim-v1` |
| Coverage | 2022-01-01 to 2025-12-31 (1,461 days), USD, America/Chicago |
| Opening cash | $18,750,000.00 across the six funds at the start of day 2022-01-01 |
| Result | 0 invalid records; 61 of 61 reconciliation checks match to the cent |

## Regenerate and check

```
python3 ml/prepare.py
python3 ml/test_prepare.py
```

- `prepare.py` and its test use only the Python standard library (tested with 3.14.0), so
  they run with or without the project's virtual environment.
- Rerunning writes byte-identical files. There are no timestamps, no randomness, and no
  floating point: money is integer cents in memory and dollars with two decimals in the files.
- The script exits with 1 if any record is invalid or any balance doesn't reconcile. It
  writes the reports either way.
- The test reruns the preparation twice and compares both with the committed files, checks
  the input and output hashes, recomputes the daily figures from the raw files, compares the
  fund totals with `php scripts/validate_seed.php` (skipped when `php` isn't on the PATH),
  breaks records on purpose to check they're reported and excluded, and checks for leakage.

## Files

| File | Rows | What it is |
|---|---|---|
| `validation_report.json` | 0 issues | Rows checked, valid and invalid per file, and every invalid record: file, line, record ID, field, reason |
| `reconciliation_report.csv` | 61 | Each check: scope (fund, `ALL`, or `daily_cash_flow`), check, expected, computed, difference, result |
| `daily_cash_flow.csv` | 1,461 | Organization-wide movement for every calendar day of coverage |
| `weekly_cash_flow.csv` | 210 | The daily table summed by ISO week |
| `manifest.json` | | Dataset identity and input hashes, preparation version, result, counts, chronology, conventions, transformations in order, and output hashes |

## Provenance and identity

Before anything else, `prepare()` reads `data/simulation/cedar_hollow/manifest.json` and
checks that the dataset version is 1.0.0, the source namespace is `cedar-hollow-sim-v1`, and
the SHA-256 and row count of each of the seven data files match it. Any difference stops
preparation (`DatasetError`). The dataset metadata and the hashes actually consumed are
copied into this folder's `manifest.json` (`dataset`, `inputs`), so a model can record
exactly which dataset version it was trained on. The source of the data is the MER-62
generator, `ml/simulate_cedar_hollow.py` 1.0.0 with seed 62; nothing was imported from
anywhere else.

## Transformations, in order

1. **Verify identity**: dataset version, source namespace, file hashes and row counts.
2. **Read the reference files**: coverage from the manifest, funds and openings, the
   category register, expected balances. A structural error in any of them stops preparation.
3. **Validate ledger rows** (`transactions.csv`). Invalid rows are reported and excluded.
4. **Validate planning records, then settlements, then each record's final status against its
   settlement.** A ledger row named by an invalid settlement is reported and excluded, so it
   is never silently reclassified as unscheduled.
5. **Validate transfer groups.** An Internal transfer row that isn't a leg of a valid group is
   reported and excluded.
6. **Convert amounts to integer cents** and sign them by type: inflow +, outflow −.
7. **Classify each valid ledger row**: an internal transfer leg; *scheduled* (it settled a
   planning record, per `planning_settlements.csv`); or *unscheduled* (everything else).
8. **Sum organization-wide by calendar day** over every day of coverage. Days with no
   activity stay in as zeros. Transfers are left out of inflows, outflows and net (their two
   legs cancel) and shown as the amount moved. Closing cash = opening + cumulative net.
9. **Reconcile** (below).
10. **Sum by ISO week.**
11. **Write** the files and record their hashes.

Nothing else is done. There is **no smoothing, clipping, winsorising, outlier removal,
interpolation or gap filling**, and planning records are never corrected with hindsight:
large bond draws, emergencies, and zero days are kept exactly as posted, because the model
has to face the same uncertainty a Treasurer does.

## What invalid means

Each rule is checked in Python, independently of the PHP validator. A record that breaks any
rule is listed in `validation_report.json` with its line and reason and is left out of every
prepared output. Values are compared exactly as written (not trimmed).

**Ledger rows (`transactions.csv`)**

| Field | Rule |
|---|---|
| row | Exactly 7 fields |
| `source_record_id` | Required; up to 40 letters, digits and hyphens; unique within `cedar-hollow-sim-v1` (a repeat is flagged on its later line, even if the earlier row was itself invalid); follows `CHS-<fund>-<year>-<nnnn>` for the row's fund and date |
| `transaction_date` | A real date written `YYYY-MM-DD`; within the coverage 2022-01-01 to 2025-12-31; not before the fund's opening balance date |
| `fund_id` | One of the six codes in `funds.csv` (GEN, CAP, WTR, TRN, GRT, PRK), exact case |
| `transaction_type` | `inflow` or `outflow` |
| `amount` | Digits with an optional point and 1 or 2 decimals, greater than 0: no sign, currency symbol, thousands separator, exponent or spaces. Parsed to integer cents |
| `category` | One of the 17 Phase 2B names; the type must match the register's direction (R01 to R09 inflow, E01 to E07 outflow; Internal transfer either) |
| `description` | Required; at most 500 characters |
| (link) | An Internal transfer row must be a leg of a valid transfer group; a row named by an invalid settlement is invalid |

**Transfer groups**: ID `TG-yyyy-nnn`, unique; both legs exist as valid ledger rows and belong
to no other group; the outflow leg is an outflow from `source_fund_id`, the inflow leg an
inflow to `destination_fund_id`, both categorised Internal transfer; the funds differ; both
legs are dated `settlement_date` and equal `amount`.

**Planning records**: ID `CHS-PC-nnnn` (commitment) or `CHS-PI-nnnn` (expected inflow), unique
and matching `kind`; a known fund; a category of the right direction (commitments outflow,
expected inflows inflow); a positive scheduled amount; real effective and known dates, known
within coverage; a status allowed for the kind, with `status_date` empty while open and
otherwise a real date from `known_date` to the end of coverage; a name. Completed or Received
records need exactly one valid settlement on `status_date`; other statuses need none.

**Settlements**: name a valid planning record and a valid ledger row, each only once; the
settlement date and amount equal the ledger row's; the row's fund and category equal the
record's; a commitment settles with an outflow, an expected inflow with an inflow; the row is
not dated before the record was known.

The reference files (`manifest.json`, `funds.csv`, `category_register.csv`,
`expected_balances.csv`) aren't records: a problem there raises `DatasetError` instead.

## Reconciliation

For each fund, opening balance + signed valid amounts must equal `expected_balances.csv` at
every balance date it carries (2022-12-31, 2023-12-31, 2024-12-31, 2025-10-31, 2025-12-31),
and the fund's total inflows and outflows must match. The same checks run on the six-fund
total (`ALL`), and the daily table's closing cash is checked against the expected
organization total on each of those dates. All 61 checks match with a difference of 0.00.

| Fund | Opening | Inflows | Outflows | Ending 2025-12-31 |
|---|---|---|---|---|
| GEN | 7,050,000.00 | 37,568,455.14 | 36,923,239.15 | 7,695,215.99 |
| CAP | 4,250,000.00 | 18,850,000.00 | 14,888,564.00 | 8,211,436.00 |
| WTR | 3,600,000.00 | 22,490,939.96 | 20,381,965.84 | 5,708,974.12 |
| TRN | 1,650,000.00 | 8,506,592.35 | 8,097,550.03 | 2,059,042.32 |
| GRT | 1,000,000.00 | 3,562,497.07 | 3,815,703.84 | 746,793.23 |
| PRK | 1,200,000.00 | 5,700,954.54 | 6,349,068.33 | 551,886.21 |
| **All** | **18,750,000.00** | **96,679,439.06** | **90,456,091.19** | **24,973,347.87** |

Inflows and outflows here include the transfer legs, as in `expected_balances.csv`. The
test also compares each fund's opening, inflows, outflows and ending with what
`php scripts/validate_seed.php ... --profile=phase2b` prints, a separate implementation;
they agree. Efren's review of the reconciliation is still to come.

## Daily and weekly tables

Columns, all organization-wide and in dollars:

| Column | Meaning |
|---|---|
| `transactions` | Valid ledger rows posted (transfer legs included) |
| `inflows`, `outflows`, `net` | Cash in, cash out, and in − out, excluding internal transfers |
| `scheduled_inflows`, `scheduled_outflows`, `scheduled_net` | The part that settled a planning record |
| `unscheduled_inflows`, `unscheduled_outflows`, `unscheduled_net` | Everything else: the routine and irregular activity the model learns |
| `internal_transfers` | Amount moved between funds (each transfer counted once); it doesn't change organization cash |
| `opening_cash` (weekly), `closing_cash` | Organization cash before the period and at the end of its last day |

`inflows = scheduled_inflows + unscheduled_inflows`, likewise for outflows and net, on every row.

**Daily**: one row per calendar day, 2022-01-01 to 2025-12-31, including weekends and
holidays (438 days have no activity and are zero).

**Weekly**: ISO 8601 weeks, Monday to Sunday, labelled by `iso_year` and `iso_week`, with
`week_start`, `week_end` and `days`. Coverage starts on a Saturday and ends on a Wednesday,
so the first week (2021-W52: 2022-01-01 to 2022-01-02, 2 days) and the last (2026-W01:
2025-12-29 to 2025-12-31, 3 days) are partial; leave them out of anything that assumes 7 days.

**Forecast horizon groups are a different convention.** For a forecast origin t (the end of
local day t), targets are days t+1 to t+30 in five groups: t+1..t+7, t+8..t+14, t+15..t+21,
t+22..t+28, and the partial t+29..t+30. These follow the origin, not the calendar week. Use
`horizon_groups(t)` and `outcomes(p, t)` for them; the weekly table is for reading history.

## Scheduled activity and the residual (ADR-004)

Projected cash = posted cash at t + known inflows − known outflows + ML-estimated residual.
To keep the parts from overlapping:

- `as_of(p, t)["open_planning"]` gives the known part: each record known by t and still open
  at t, with its amount and effective date **as recorded** (`scheduled_amount`,
  `signed_amount`, `effective_date`), not what later posted.
- `outcomes(p, t)` gives, per horizon group, the actual `net`, the `known_settled_net` (posted
  settlements of records that were known at t), and `residual_net = net − known_settled_net`,
  the target for the model. A planning record that only became known after t isn't in the
  known part, so its settlement stays in the residual, where the forecast has to absorb it.
- The difference between a known record's schedule and what actually settled (slips, amount
  changes, cancellations) is not in the residual: it is forecast error the combined forecast
  carries, not something the model is trained to absorb. MER-65 decides how to place open
  records whose effective date is already past at t.
- In dataset 1.0.0 every settlement posted at least 30 days after its record was known, so
  the residual over any horizon group equals the sum of the daily `unscheduled_net` over it.
  The test checks this; don't rely on it for other datasets.

## Leakage rules

Everything `as_of(p, t)` returns depends only on ledger rows dated on or before t and
planning records known on or before t:

- the history is the daily table up to and including t;
- a planning record is known at t when `known_date <= t`;
- it is open at t unless it was settled (settlement date `<= t`) or cancelled
  (`status_date <= t`) by then. The final `status` column is never used for this, and
  `status`, `status_date` and anything about a later settlement aren't returned;
- a ledger row counts as scheduled only through its own settlement link, which exists from
  the day it posted.

The tests delete everything dated or known after t from a copy of the dataset and check that
`as_of` returns exactly the same result at six origins, check every planning record's open
state the day before and on its known and closing dates (records that end Cancelled,
Completed or Received were open before that date), and check that a record known after t
stays in the residual. `outcomes(p, t)` is about after t by design: use it only for targets
and scoring, never as a feature.

## Chronology (Phase 2B, fixed)

Shared as constants in `ml/prepare.py` so MER-64 and MER-69 use the same boundaries.

| Constant | Value | Meaning |
|---|---|---|
| `TRAIN_OUTCOMES_START`, `TRAIN_OUTCOMES_END` | 2022-01-01, 2023-12-31 | Initial training: target days must fall in this range |
| `DEV_ORIGIN_START`, `DEV_ORIGIN_END` | 2024-01-01, 2025-06-01 | Development origins; their 30-day outcomes end by 2025-07-01 |
| `FINAL_ORIGIN_START`, `FINAL_ORIGIN_END` | 2025-07-01, 2025-12-01 | Final scoring origins; targets 2025-07-02 to 2025-12-31 |
| `DEMO_ORIGIN` | 2025-10-31 | Demonstration: forecasts 2025-11-01 to 2025-11-30 |
| `HORIZON_DAYS` | 30 | Targets t+1 to t+30 |

`outcomes` refuses origins whose 30 days run past 2025-12-31, and `as_of` refuses origins
outside coverage.

## Using it from Python

```python
import sys; sys.path.insert(0, "ml")
import prepare

p = prepare.prepare()              # raises DatasetError on a wrong dataset
assert p.conforms                  # no invalid records, everything reconciles
known = prepare.as_of(p, prepare.DEMO_ORIGIN)
known["posted_cash"]               # 2126016002 (cents) = $21,260,160.02
known["open_planning"]             # 17 records known and open at 2025-10-31
prepare.outcomes(p, prepare.DEMO_ORIGIN)  # five groups: net, known_settled_net, residual_net
```

Money is in integer cents in memory and dates are `datetime.date`. To get a pandas frame:
`pandas.DataFrame(p.daily).set_index("date")`. The module docstring lists the full public
surface.

## Known limitations

- The data is simulated (see the dataset README's limitations); preparing it doesn't make it
  more realistic.
- The input hashes are of the files' bytes. A Git checkout that converts line endings
  (`core.autocrlf=true` on Windows) changes them, so identity verification and the
  committed-output test fail. The repository has no `.gitattributes` yet; clone with
  `core.autocrlf=false` or add one that keeps `data/**` as LF.
- Category checks cover the name and direction, not whether a category is plausible for a
  fund (a Water service collection posted to GEN would pass).
- Planning records are never revised in this dataset, so the record as stored is the record
  as known. A dataset with revisions would need dated versions of each record.
- Duplicate detection is stricter than the PHP validator's: PHP only counts accepted rows as
  seen, this flags any repeat.
- The v0.2 category mapping (U02) and how the app marks transfers (issue 10) are still open;
  neither affects these outputs.
