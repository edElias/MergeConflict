# Forecast interface: Python forecast run → CivicFunds (MER-66)

For Efren, Kobe and Elias. How the saved Python forecast reaches the PHP app, what it
contains, how to read it, and what is genuine versus placeholder.

## 1. What it is and who writes it

ADR-004 and OD-07: Python writes one versioned JSON file and PHP reads it. PHP never trains
or runs the model, never calls Python, and makes no network calls. Everything stays on the
local machine.

| | |
|---|---|
| File | `data/forecast/cedar_hollow/combined_forecast.json` (repository-relative) |
| Written by | the Python combination (MER-65): posted cash + known planning records + the ML-02 estimate |
| Format | contract **v1.1**, document `civicfunds.combined_forecast` (1.1 added the ending balance range; a 1.0 file is rejected) |
| Read by | `getForecastRun()` in `public/includes/forecast_run_data.php` |
| Recalculated with the app's planning records by | `getCurrentForecast()` in `public/includes/forecast_current_data.php` (MER-68, section 5a) |
| Served to the browser by | `public/forecast_run.php` (signed-in users only; the recalculated forecast since MER-68) |

One file is the current saved run. Writing a new run replaces it; PHP picks it up on the
next request (nothing is cached).

## 2. File format

A single UTF-8 JSON object, pretty-printed with 2-space indents and LF line endings. Every
key below is required and always has the type shown; no other top-level keys are allowed.

| Key | Type | Meaning |
|---|---|---|
| `schema_version` | string | exactly `"1.1"` |
| `document` | string | exactly `"civicfunds.combined_forecast"` |
| `scenario` | string | non-empty scenario name, e.g. `"cedar-hollow-demo"` |
| `simulated` | boolean | `true` when the run is built on simulated history (Cedar Hollow) |
| `reference_date` | date | the forecast origin: the run uses information known at the end of this day |
| `timezone` | string | the organization's time zone for dates, e.g. `"America/Chicago"` |
| `horizon_days` | integer | `30` |
| `generated_at` | string | when Python wrote the run, UTC `YYYY-MM-DDTHH:MM:SSZ` |
| `currency` | string | `"USD"` |
| `dataset` | object | `source_namespace`, `version`, `preparation_version` (strings) |
| `model` | object | `id`, `version`, `artifact_sha256`, `interval_nominal_coverage` (strings) |
| `starting_cash` | money | organization cash at the end of the reference date |
| `weeks` | array of 5 | see below |
| `known_items` | array | planning records dated inside the 30 days (may be empty) |
| `overdue_items` | array | overdue planning records, dated on or before the reference date (may be empty) |
| `totals` | object | `known_inflows`, `known_outflows`, `ml_estimated_net`, `ending_balance_known_only`, `ending_balance_with_ml`, `ending_balance_with_ml_lower`, `ending_balance_with_ml_upper` (money) |

Each **week**: `week` (1–5), `first_day`, `last_day` (dates), `days` (integer),
`known_inflows`, `known_outflows`, `ml_estimated_net`, `ml_estimated_net_lower`,
`ml_estimated_net_upper`, `ending_balance_known_only`, `ending_balance_with_ml`,
`ending_balance_with_ml_lower`, `ending_balance_with_ml_upper` (money).
"Week" here is what the Python code calls a horizon "group"; week 5 is only 2 days.

Each **known item**: `planning_id`, `kind` (`"commitment"` or `"expected_inflow"`),
`fund_id` (fund code such as `"CAP"`), `name` (strings), `amount` (money), `effective_date`
(date), `week` (integer 1–5). **Overdue items** have the same fields except `week`.

**Money** is always a JSON *string* with exactly two decimals and no thousands separators or
exponent, e.g. `"21260160.02"`, `"-184048.96"`, `"0.00"`. Never a JSON number; `"-0.00"` is
not allowed. **Dates** are strings `YYYY-MM-DD`.

### Validity rules (the PHP reader enforces all of them)

1. `schema_version` is `"1.1"` and `document` is `"civicfunds.combined_forecast"`.
2. `simulated` is `true` or `false`; `scenario` is not empty; `currency` is `"USD"`.
3. `horizon_days` is `30`; `reference_date` is a real calendar date.
4. Exactly five weeks numbered 1–5 in order. Week 1 starts the day after the reference
   date; each week starts the day after the previous one ends; `days` matches the dates and
   is 7, 7, 7, 7, 2; week 5 ends 30 days after the reference date.
5. In every week, lower ≤ ML estimate ≤ upper, and `ending_balance_with_ml_lower` ≤
   `ending_balance_with_ml` ≤ `ending_balance_with_ml_upper`.
6. Item kinds are `commitment` or `expected_inflow`; planning IDs are unique across known and
   overdue items together; each known item's date lies inside the week it names; overdue
   items are dated on or before the reference date.
7. Exact arithmetic in cents: a week's `known_inflows` is the sum of its expected-inflow
   items and `known_outflows` the sum of its commitment items;
   `ending_balance_known_only` = starting cash + known inflows − known outflows to date;
   `ending_balance_with_ml` = `ending_balance_known_only` + ML estimates to date; the totals
   are the sums over the five weeks and the ending balances of week 5 (the
   `ending_balance_with_ml_lower` / `_upper` totals equal week 5's). **Overdue items are not in
   any week or total.**
8. `model.artifact_sha256` is 64 lowercase hex characters; `model.interval_nominal_coverage`
   is a decimal string such as `"0.80"`.

Where the contract leaves room, the reader takes the strict reading: every string must be
non-empty; overdue item kinds must also be `commitment` or `expected_inflow`; item amounts
must not be negative; `interval_nominal_coverage` must be between 0 and 1 exclusive; money
may have at most 15 digits before the point. Key order is not checked, and extra keys inside
nested objects are ignored (they are not passed on).

## 3. Signs and the simulated scenario

- `known_inflows`, `known_outflows` and item `amount` are **positive magnitudes**. Inflows
  increase cash; **outflows (commitments) decrease cash** even though they are written as
  positive numbers. Do not negate them before display unless the design shows outflows with
  a minus sign.
- `ml_estimated_net`, its lower and upper bounds are **signed**: positive raises cash,
  negative lowers it. The interval is an 80% central interval
  (`model.interval_nominal_coverage`).
- `ending_balance_known_only` uses only posted cash and known planning records;
  `ending_balance_with_ml` adds the ML estimate. Show them apart; the ML part is an
  estimate, not a scheduled amount.
- `ending_balance_with_ml_lower` and `_upper` are an 80% range for the ending balance with ML
  (signed balances). Use these, never the weekly ML intervals added up: weekly intervals can't
  be summed. The range is `ending_balance_with_ml` plus the 10th and 90th percentiles of the
  model's out-of-sample development errors of the cumulative ML residual to that week.
  **Known planning items carry no uncertainty in it**: a commitment or inflow that settles late,
  early or at another amount, or an overdue item, can put the actual balance outside it.
- **How often it held** on the 154 final evaluation origins (2025-07-01 to 2025-12-01; measured
  after that period was seen, nothing adjusted; `docs/ml_model_evaluation.md`): at week 5 /
  day 30 (the `totals` range) the actual ending cash was inside it **70.8%** of the time, not
  80%; at weeks 1 to 3 only 22% to 33%, because scheduled items slip. A truthful label for the
  totals range is "projected cash $X; in back-testing about 7 times in 10 the actual was between
  $L and $U" (simulated data). Don't call the week 1 to 3 ranges "likely".
- `scenario` and `simulated` come with every run. When `simulated` is `true` (the Cedar
  Hollow demo), any page showing the run must say it is a simulated scenario, naming
  `scenario`, and must not present it as the organization's live data. Its dates (November
  2025) and starting cash come from the simulation, not from the app database.

## 4. Reading it in PHP

```php
require_once __DIR__ . '/includes/forecast_run_data.php';
$forecast = getForecastRun();          // default: the real path
$forecast = getForecastRun($path);     // tests: any file
```

`getForecastRun(?string $path = null): array` never throws, never writes, and does not use
the database. It returns one of two shapes, always with the same six keys.

**Available**

```php
[
  'available' => true, 'state' => 'available', 'reason' => null, 'rule' => null, 'message' => null,
  'run' => [ /* every field of the file, plus <field>_cents for every money field */ ],
]
```

The run mirrors the file's structure and key names. Each money field keeps its exact string
and gains an integer-cents twin right after it: `starting_cash` `"21260160.02"` →
`starting_cash_cents` `2126016002`; `ml_estimated_net` `"-184048.96"` →
`ml_estimated_net_cents` `-18404896`; likewise in every week, item (`amount_cents`) and
`totals`. **Do arithmetic only on the `_cents` integers** (or display the strings); never
add the strings as floats. For display, `format_currency($cents / 100)` is fine.

**Unavailable**

```php
[
  'available' => false, 'state' => 'unavailable',
  'reason' => 'rule_violation', 'rule' => 7,
  'message' => 'Forecast unavailable: week 3 known_outflows is 707023.80 but the week\'s commitment items add up to 707023.81 (contract rule 7).',
  'run' => null,
]
```

There are no numbers at all when the run is unavailable: show "Forecast unavailable" and the
message, never zeros or placeholder values. The first problem found is reported.

| `reason` | Meaning | Usual fix |
|---|---|---|
| `file_missing` | no file at the path | generate the forecast (section 7) |
| `file_unreadable` | the path is not a readable file | check permissions |
| `invalid_json` | not JSON, or not a JSON object | regenerate |
| `wrong_version` | `schema_version` / `document` not 1.1 / `civicfunds.combined_forecast` (`rule` = 1); a 1.0 file is `wrong_version` | regenerate, or update the reader for the new version |
| `missing_field` | a required key is absent | fix the Python writer |
| `wrong_type` | a key has the wrong JSON type (e.g. money as a number) | fix the Python writer |
| `unexpected_field` | a top-level key that v1.1 does not define | fix the writer, or agree a new version |
| `invalid_value` | a malformed money, date or `generated_at` value, an empty string, or a negative item amount | fix the Python writer |
| `rule_violation` | one of rules 2–8 fails; `rule` says which | fix the Python combination |

## 5. The endpoint: `forecast_run.php`

`GET /forecast_run.php` returns the current forecast (`getCurrentForecast()`, section 5a) as
JSON, for the Forecast page and the dashboard. It requires a session like every page (`includes/auth.php`): without one it
redirects (302) to `login.php?expired=1`, and each call refreshes the 10-minute idle clock.

- `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`.
- **200** with the available shape when the run is valid.
- **503** with the unavailable shape when it is missing or invalid, or when the
  recalculation fails (`recalculation_failed`, section 5a).
- Client code should branch on `available`, not on the status alone.

Available (week and item lists shortened; the MER-68 additions, `origin` on each item and
`planning_adjustment`, are shown in section 5a):

```json
{
  "available": true, "state": "available", "reason": null, "rule": null, "message": null,
  "run": {
    "schema_version": "1.1", "document": "civicfunds.combined_forecast",
    "scenario": "cedar-hollow-demo", "simulated": true,
    "reference_date": "2025-10-31", "timezone": "America/Chicago", "horizon_days": 30,
    "generated_at": "2026-12-07T00:00:00Z", "currency": "USD",
    "dataset": { "source_namespace": "cedar-hollow-sim-v1", "version": "1.0.0", "preparation_version": "1.0.0" },
    "model": { "id": "cedar-hollow-org-residual", "version": "1.0.0",
               "artifact_sha256": "f89c85fde42d1bfd7425a8cf6bfbc90b9afe7d60ef76934dcc4b0f3409f82b12",
               "interval_nominal_coverage": "0.80" },
    "starting_cash": "21260160.02", "starting_cash_cents": 2126016002,
    "weeks": [
      { "week": 1, "first_day": "2025-11-01", "last_day": "2025-11-07", "days": 7,
        "known_inflows": "0.00", "known_inflows_cents": 0,
        "known_outflows": "0.00", "known_outflows_cents": 0,
        "ml_estimated_net": "-184048.96", "ml_estimated_net_cents": -18404896,
        "ml_estimated_net_lower": "-326119.47", "ml_estimated_net_lower_cents": -32611947,
        "ml_estimated_net_upper": "-36943.55", "ml_estimated_net_upper_cents": -3694355,
        "ending_balance_known_only": "21260160.02", "ending_balance_known_only_cents": 2126016002,
        "ending_balance_with_ml": "21076111.06", "ending_balance_with_ml_cents": 2107611106,
        "ending_balance_with_ml_lower": "20934040.55", "ending_balance_with_ml_lower_cents": 2093404055,
        "ending_balance_with_ml_upper": "21223216.47", "ending_balance_with_ml_upper_cents": 2122321647 }
    ],
    "known_items": [
      { "planning_id": "CHS-PI-0180", "kind": "expected_inflow", "fund_id": "CAP",
        "name": "2025 general obligation bond proceeds, draw 2",
        "amount": "2500000.00", "amount_cents": 250000000, "effective_date": "2025-11-12", "week": 2 }
    ],
    "overdue_items": [
      { "planning_id": "CHS-PC-0190", "kind": "commitment", "fund_id": "CAP",
        "name": "Public works facility expansion, pay application 4",
        "amount": "497619.05", "amount_cents": 49761905, "effective_date": "2025-10-21" }
    ],
    "totals": {
      "known_inflows": "2803658.13", "known_inflows_cents": 280365813,
      "known_outflows": "707023.81", "known_outflows_cents": 70702381,
      "ml_estimated_net": "1540850.36", "ml_estimated_net_cents": 154085036,
      "ending_balance_known_only": "23356794.34", "ending_balance_known_only_cents": 2335679434,
      "ending_balance_with_ml": "24897644.70", "ending_balance_with_ml_cents": 2489764470,
      "ending_balance_with_ml_lower": "24513000.25", "ending_balance_with_ml_lower_cents": 2451300025,
      "ending_balance_with_ml_upper": "25380918.90", "ending_balance_with_ml_upper_cents": 2538091890
    }
  }
}
```

(These values are from the test fixture, which uses the verified Cedar Hollow demo
figures.)

Unavailable (503):

```json
{
  "available": false, "state": "unavailable", "reason": "file_missing", "rule": null,
  "message": "Forecast unavailable: no saved forecast run was found at data/forecast/cedar_hollow/combined_forecast.json. Generate it with the Python forecast (see data/forecast/cedar_hollow/README.md).",
  "run": null
}
```

## 5a. The current forecast: the saved run plus CivicFunds planning records (MER-68, ML-05)

ML-05: "The system shall recalculate affected forecast results after relevant financial data
changes." PHP recalculates **on every read**: no Python runs at page time, nothing is stored,
there is no trigger and no schema change, and the saved file is never changed.

```php
require_once __DIR__ . '/includes/forecast_current_data.php';
$forecast = getCurrentForecast($pdo);          // the real saved run
$forecast = getCurrentForecast($pdo, $path);   // tests: any file
$run = recalculateForecastRun($savedRun, $records);   // pure: no database, no clock
```

`getCurrentForecast(PDO $pdo, ?string $path = null): array` returns the same six keys as
`getForecastRun()`. It reads the saved run; if that is unavailable it returns that result
unchanged. Otherwise it loads the planning records (`forecast_planning_records()`) and passes
both to `recalculateForecastRun(array $run, array $records): array`.

**Rules.** The saved run is the baseline: its starting cash, ML estimates and ML intervals are
never changed. The run's `reference_date` plays the role of "today" (never the real date).

- A record **counts** when its status is the active one in `PLANNING_TYPES`
  (`public/includes/planning_edit_data.php`: the first status, `Planned` for commitments and
  `Expected` for expected inflows) and its fund is active (`f.is_active = 1`), the same rules as
  the planning totals and the dashboard's upcoming activity. Completed, Received, Cancelled and
  any other status, and records on archived funds, are ignored.
- A counting record dated inside one of the five weeks is added to that week as a known item
  (commitment = outflow, expected inflow = inflow).
- One dated **on or before** `reference_date` is listed in `overdue_items` and counted in no
  week or total, the same rule as the saved run.
- One dated after the last forecast day is ignored.
- Amounts are stored as REAL; they become cents with `seed_cents()` (`scripts/seed_contract.php`,
  rounded to the cent), as the app's balance checks do.

Then each week's `known_inflows` and `known_outflows`, the four ending balances and `totals` are
recomputed in integer cents. The 80% range moves by the same cumulative known change as the
balance (it is the known balance plus the cumulative ML range). Before it is returned, the
recalculated run is checked against every rule in section 2 (`forecast_validate()`), like a
saved file.

**Added fields** (additions only; every existing key keeps its meaning and format):

- every item in `known_items` and `overdue_items` has `origin`: `"saved_run"` or
  `"planning_records"`;
- an item from the planning records has `planning_id` `CF-COMMITMENT-<id>` or `CF-INFLOW-<id>`
  (the app's record id; saved-run ids look like `CHS-PC-0190`), `fund_id` the fund's code
  (`funds.fund_code`, e.g. `GEN`) or `FUND-<numeric id>` when the fund has no code, and, if
  its name is blank, a name like `Commitment #12`;
- `run.planning_adjustment` summarises what was added.

```json
{ "origin": "planning_records", "planning_id": "CF-COMMITMENT-12", "kind": "commitment",
  "fund_id": "GEN", "name": "Road salt contract", "amount": "4321.09", "amount_cents": 432109,
  "effective_date": "2025-11-18", "week": 3 }

"planning_adjustment": {
  "records_applied": 1, "records_overdue": 0,
  "known_inflows_added": "0.00", "known_inflows_added_cents": 0,
  "known_outflows_added": "4321.09", "known_outflows_added_cents": 432109
}
```

`records_applied` counts records added to a week; `records_overdue` those listed as overdue.
Items are ordered by effective date; on the same day the saved run's items come first. With no
counting records the run is the saved run plus these fields. A fresh database from
`scripts/init_db.php` has no commitments or expected inflows, so the current forecast then
equals the saved run (`records_applied` 0, `records_overdue` 0).

**Caution.** The saved Cedar Hollow run already contains its own (simulated) planning records.
A commitment entered in CivicFunds is added on top; if the same commitment is in both, it is
counted twice. CivicFunds records are dated in the real calendar, so only records dated in
November 2025 or earlier affect the demo run.

**Failure.** If the recalculation fails (the planning records can't be read, a record can't be
placed, or the result fails its check), the result is unavailable with no numbers:

```php
[
  'available' => false, 'state' => 'unavailable', 'reason' => 'recalculation_failed', 'rule' => null,
  'message' => 'Forecast unavailable: the forecast could not be updated with the current commitments and expected inflows: the commitments and expected inflows could not be read from the database (SQLSTATE[HY000]: General error: 1 no such table: commitments). No forecast numbers are shown until this is fixed.',
  'run' => null,
]
```

**How ML-05's acceptance criteria are met**

1. *Adding or editing a commitment or expected inflow updates the combined forecast*: every
   read recalculates from the current records, so the next call after a save reflects it.
2. *Importing new historical transactions updates affected financial information*: the app's
   balance pages already calculate balances from posted transactions on every read (FIN-01,
   `fund_balance.php`). The forecast's starting cash stays the saved run's `starting_cash`,
   from the simulated history; nothing was built for this criterion.
3. *No manual browser refresh*: the data source always returns the current result
   (`forecast_run.php`, `Cache-Control: no-store`, nothing cached). Re-requesting it from the
   open page is the Forecast page's auto-refresh, MER-73.
4. *A failed recalculation produces an understandable error*: `recalculation_failed` above.

## 6. Genuine versus placeholder

- **Genuine ML output** is only what `getForecastRun()` returns with `available: true`: the
  `ml_estimated_net*` values come from the frozen ML-02 model identified by `model.id`,
  `model.version` and `model.artifact_sha256`, and `tests/forecast_run_real_test.php`
  checks them against `data/models/cedar_hollow/ml_forecast_<reference_date>.json`.
- The ML forecast is **organization-wide only**; there are no per-fund predictions.
- **Placeholders, not ML output:** the `fund_projections` table rows with
  `source = 'dummy'` (the "projected 30-day" balance per fund on the Funds and fund pages)
  are hand-entered dummy values from `scripts/init_db.php`. The reader does not read or
  change them. The Forecast page's "—" cards and chart placeholder are page-shell
  placeholders too.
- When no valid run exists, the app must say "Forecast unavailable" and show no forecast
  numbers.

## 7. Startup and regenerating the forecast

Run the app as usual from the repository root:

```
php scripts/init_db.php        # once, creates data/app.sqlite
php -S localhost:8000 -t public
```

Sign in, then open http://localhost:8000/forecast_run.php to see the saved run as JSON.
The app works without the forecast file; it then reports `file_missing`.

The forecast file is produced by Python, separately from the app and never by PHP. The
commands, virtual-environment setup and the order to run them are in
`data/forecast/cedar_hollow/README.md` and the root `README.md` (MER-65). After
regenerating, reload the page; nothing in PHP needs restarting.

## 8. Tests

```
php tests/forecast_run_test.php           # reader: valid fixture, every failure class, no writes
php tests/forecast_run_endpoint_test.php  # endpoint over PHP's built-in server (any state of the real file);
                                          # adds one test commitment for one request, then deletes it
php tests/forecast_recalculation_test.php # MER-68: recalculateForecastRun(), no database
php tests/forecast_current_test.php       # MER-68: getCurrentForecast() on the database (rolled back)
php tests/forecast_run_real_test.php      # the real file: present, valid, genuine ML-02 values
```

`tests/fixtures/forecast/combined_forecast.TEST_FIXTURE.json` is a **test fixture** built
to the contract from the verified demo figures. It is not a forecast run; never copy it to
the real path except briefly to test, and never commit a file at
`data/forecast/cedar_hollow/combined_forecast.json` from it.
