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
| Served to the browser by | `public/forecast_run.php` (signed-in users only) |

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

`GET /forecast_run.php` returns the reader's result as JSON, for the Forecast page and the
dashboard. It requires a session like every page (`includes/auth.php`): without one it
redirects (302) to `login.php?expired=1`, and each call refreshes the 10-minute idle clock.

- `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`.
- **200** with the available shape when the run is valid.
- **503** with the unavailable shape when it is missing or invalid.
- Client code should branch on `available`, not on the status alone.

Available (week and item lists shortened):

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
php tests/forecast_run_endpoint_test.php  # endpoint over PHP's built-in server (any state of the real file)
php tests/forecast_run_real_test.php      # the real file: present, valid, genuine ML-02 values
```

`tests/fixtures/forecast/combined_forecast.TEST_FIXTURE.json` is a **test fixture** built
to the contract from the verified demo figures. It is not a forecast run; never copy it to
the real path except briefly to test, and never commit a file at
`data/forecast/cedar_hollow/combined_forecast.json` from it.
