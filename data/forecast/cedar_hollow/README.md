# Cedar Hollow combined cash forecast (MER-65, ML-03)

> **Simulated data.** Built only from the simulated Cedar Hollow history
> (`data/simulation/cedar_hollow/`, dataset 1.0.0) and the model trained on it. Label every
> result built on it as simulated.

`combined_forecast.json` is the saved forecast run the app reads: organization cash at the end of
October 31, 2025, plus the known planning records and the ML estimate for November 1 to 30, 2025,
as five weekly ending balances. MER-66 shows it in the app; MER-79 (low projected balance alerts)
reads it too. The file follows **contract v1.1** (`civicfunds.combined_forecast`), owned by the
orchestrator; neither side changes it without agreement.

| | |
|---|---|
| Code | `ml/combine.py` (combination, file writer, self-check), tested by `ml/test_combine.py` |
| Formula | ADR-004: projected cash = starting cash + known inflows − known outflows + ML-estimated residual |
| Inputs | `prepare.as_of(p, t)` (posted cash, open planning records) and `model.predict(model, p, t)` |
| Model | `cedar-hollow-org-residual` 1.0.0 (frozen, MER-64) |
| Demo reference date | 2025-10-31, end of local day (America/Chicago) |

## Commands

```
.venv/bin/python ml/combine.py                        # write combined_forecast.json for 2025-10-31
.venv/bin/python ml/combine.py 2025-08-15 out.json    # another origin; needs an output path
.venv/bin/python ml/combine.py check [FILE]           # validate a file against contract v1.1 (exit 1 if not)
.venv/bin/python ml/combine.py backtest               # the overdue-rule evidence below
.venv/bin/python ml/test_combine.py                   # or: .venv/bin/python -m unittest discover -s ml -p 'test_*.py'
```

- Re-running writes identical content apart from `generated_at` (the test compares a fresh
  document with the committed file, key order included).
- The writer refuses to run if `prepare()` reports any invalid record or reconciliation mismatch,
  and refuses to write a document that fails its own self-check.
- It is read-only: nothing in `data/simulation/`, `data/prepared/`, `data/models/` or
  `data/app.sqlite` is written. The test hashes those files before and after a run.
- A run for any origin other than 2025-10-31 must be given an output path, so the saved demo
  forecast is never overwritten by accident. Its `scenario` is `cedar-hollow-backtest`.

## Algorithm

For an origin t (the end of local day t), with the five weeks t+1..t+7, t+8..t+14, t+15..t+21,
t+22..t+28 and the partial t+29..t+30 (`prepare.horizon_groups`):

1. **Starting cash** = `as_of(p, t)["posted_cash"]`: organization cash at the end of day t across
   all six funds, reconciled to the cent. Posted cash is never changed; the forecast only adds to
   a copy of it.
2. **Known items** = the planning records eligible at t (below) whose effective date falls inside
   one of the five weeks. Each is assigned to the one week that contains its effective date and
   counted there once, at its **scheduled amount** (as recorded, never what later posted).
   `known_inflows` sums the expected inflows of the week and `known_outflows` the commitments,
   both as positive amounts.
3. **ML estimate** = the frozen model's predicted residual net movement for the week, with its
   80% interval (`model.predict`). Signed: positive means cash increases.
4. **Ending balances**, cumulative from the starting cash:
   - `ending_balance_known_only` = starting cash + Σ (known inflows − known outflows) to that week;
   - `ending_balance_with_ml` = `ending_balance_known_only` + Σ ML estimates to that week.

   Keeping both lets the app show what is known separately from what is estimated.
5. **80% range of the ending balance with ML** (contract 1.1): `ending_balance_with_ml` + the
   10th and 90th percentiles of the frozen model's out-of-sample development errors of the
   *cumulative* residual through that week (actual minus predicted, summed over weeks 1 to n), the
   same method as the weekly interval applied to running sums. The offsets are written by
   `model.py train` to `data/models/cedar_hollow/cumulative_interval.json` (`model.json` is
   unchanged) and come to the combination through `model.predict` (`cumulative_lower`,
   `cumulative_upper`). **Known items carry no uncertainty in this range**: it covers the ML
   residual only, not late, early or changed settlements of scheduled items, nor overdue items.

All arithmetic is in integer cents; the file holds dollars as decimal strings.

### Eligibility (an allow-list)

A planning record counts only if, at the end of day t, it was **known** (`known_date` ≤ t) and
still **open**: not settled and not cancelled by then (`prepare.as_of` derives this from dates,
never from the record's final status). An open commitment's state as of t is Planned and an open
expected inflow's is Expected; those are the only two states that count (`combine.ELIGIBLE`).

- **Completed, Received, Cancelled**: a record that settled or was cancelled on or before t is
  closed at t and contributes nothing. One that closed *after* t was still Planned or Expected at
  t and is counted at its scheduled amount: that is what the Treasurer knew.
- **Draft** and any other state: not a valid status in the dataset, so `prepare()` reports the row
  as invalid and leaves it out (validation is the mechanism). `combine` also drops any record whose
  kind is not `commitment` or `expected_inflow`, and the writer refuses a dataset with invalid rows.

### Overdue records (effective date on or before t, still open)

Listed in `overdue_items` and **not included** in any week or total. This is fixed by contract
v1.0 and matches the app's 30-day totals, which count only records dated inside the window
(`getCommitmentsDueTotal` in `public/includes/commitment_data.php`, and the expected inflow total).
Nothing is hidden: the reader can show them as overdue or unresolved.

Records whose effective date is after t+30 are outside the 30 days and are not in the file.

**Evidence (for Deep and Efren to decide; the behaviour was not changed).** `combine.py backtest`
compares ending cash with the actual cash at each week end on origins whose outcomes end by
2025-07-01, on the origins that had at least one overdue record, with overdue records left out
(the rule) and with their scheduled amounts added to week 1 (the alternative). Mean absolute
error, dollars:

| Origins | With overdue | Overdue record-origin pairs | Settled within the 30 days |
|---|---|---|---|
| Development, 2024-01-01 to 2025-06-01 (518) | 448 | 905 | 834 (92%) |
| Training, 2022-01-01 to 2023-12-01 (700) | 457 | 963 | 918 (95%) |

| Ending balance with ML | Week 1 | Week 2 | Week 3 | Week 4 | Week 5 |
|---|---|---|---|---|---|
| Development, overdue left out (rule) | 293,868 | 419,346 | 466,472 | 484,029 | 478,930 |
| Development, overdue in week 1 | 308,510 | 348,171 | 375,925 | 393,396 | 388,762 |
| Training, overdue left out (rule) | 320,569 | 408,007 | 439,904 | 403,823 | 381,807 |
| Training, overdue in week 1 | 308,288 | 336,919 | 352,160 | 382,039 | 369,846 |

- Including them would have lowered the error at every week end from week 2 on, by about 15 to
  20% on development; week 1 was slightly worse on development (many overdue items settle after
  the first week) and slightly better on training.
- The reason: the model's target (the residual) leaves out the settlement of **every** record
  known at t, overdue ones included. So under the current rule an overdue record's settlement is
  in neither part of the forecast, and about 92% of them settle within the 30 days. Including
  them would not double count.
- Caveats: the frozen model was fitted on these same origins, so the absolute errors are
  in-sample and optimistic (the difference between the two rules doesn't depend on the model:
  it is the same shift with or without ML). Consecutive origins overlap, so the 448 origins are
  worth far fewer independent observations. Nothing after 2025-07-01 was used.

## How double counting is prevented

- **Known vs ML.** The ML target is posted net movement minus the settlements of every planning
  record known at t (`prepare.outcomes`, ADR-004). The known part contains only records known at
  t. A known record's cash is therefore modelled only in the known part; a record that becomes
  known after t is only in the residual. The model never sees planning records as inputs (its
  features are calendar counts).
- **One record, one week.** Each eligible record goes to the single week containing its effective
  date; overdue records go only to `overdue_items`; `planning_id` is unique in the dataset and
  across both lists in the file.
- **Closed records** (settled or cancelled by t) are not open, so they are never items.
- **Tests** (`ml/test_combine.py`): at 207 origins from 2022 to 2025 the items are recomputed
  from the raw CSV independently of `prepare` and must match exactly, each once, in the right week,
  at the scheduled amount; every record that closed before its effective date (15 Completed,
  3 Received, 11 Cancelled) is counted the day before it closed and not on that day; a record
  cancelled by the origin in a modified copy drops out of its week; a Draft row and an unknown
  kind change nothing; and at every origin the accounting identity holds in cents: actual cash at
  each week end = starting cash + settlements of records known at t (recomputed from
  `planning_settlements.csv`) + residual, so the known and residual parts partition posted
  movement with nothing counted twice. The combination is also unchanged when everything dated
  or known after the origin is deleted from a copy of the dataset.

## File format (contract v1.1)

One JSON object, UTF-8, LF line endings, 2-space indent, keys in exactly this order. Every key is
required and always has the type shown; there are no other keys.

**Conventions**
- Money: a JSON string of US dollars with exactly two decimals, `^-?\d+\.\d{2}$`, no separators,
  no exponent, never a JSON number, never `-0.00`.
- Dates: `YYYY-MM-DD` strings. `generated_at`: UTC, `YYYY-MM-DDTHH:MM:SSZ`.
- Signs: `known_inflows`, `known_outflows` and every item `amount` are non-negative magnitudes;
  the `ml_estimated_net` values are signed (positive = cash increases). Balances are signed.
- "Week" in the file is what the Python code calls a horizon group.

| Key | Type | Meaning |
|---|---|---|
| `schema_version` | string | `"1.1"` (1.0 had no ending balance range) |
| `document` | string | `"civicfunds.combined_forecast"` |
| `scenario` | string | `"cedar-hollow-demo"` for the saved demo forecast |
| `simulated` | boolean | `true`: built on simulated history |
| `reference_date` | date | t; the starting cash is at the end of this local day |
| `timezone` | string | `"America/Chicago"` |
| `horizon_days` | integer | 30: days t+1 to t+30 |
| `generated_at` | string | When the file was written (UTC) |
| `currency` | string | `"USD"` |
| `dataset` | object | `source_namespace`, `version` (dataset), `preparation_version` (all strings) |
| `model` | object | `id`, `version`, `artifact_sha256` (64 lowercase hex), `interval_nominal_coverage` (`"0.80"`) |
| `starting_cash` | money | Posted organization cash at the end of `reference_date` |
| `weeks` | array of 5 | Below |
| `known_items` | array | Below; may be empty |
| `overdue_items` | array | Below; may be empty |
| `totals` | object | Below |

`weeks[]`: `week` (1 to 5), `first_day`, `last_day`, `days` (7, 7, 7, 7, 2), `known_inflows`,
`known_outflows`, `ml_estimated_net`, `ml_estimated_net_lower`, `ml_estimated_net_upper`,
`ending_balance_known_only`, `ending_balance_with_ml`, `ending_balance_with_ml_lower`,
`ending_balance_with_ml_upper`.

`known_items[]`: `planning_id`, `kind` (`commitment` or `expected_inflow`), `fund_id` (the fund
code, such as `CAP`; not the app's numeric fund id), `name`, `amount` (scheduled), `effective_date`,
`week`. Ordered by effective date, then planning id.

`overdue_items[]`: the same keys without `week`.

`totals`: `known_inflows`, `known_outflows`, `ml_estimated_net` (sums over the five weeks),
`ending_balance_known_only`, `ending_balance_with_ml`, `ending_balance_with_ml_lower`,
`ending_balance_with_ml_upper` (week 5's). There is no interval for the summed ML estimate on its
own; the 30-day range is the one on the ending balance (see the limitations).

**The eight rules a valid file satisfies** (`combine.check_document` enforces them in integer
cents, and the PHP reader enforces the same):

1. `schema_version` is `"1.1"` and `document` is `"civicfunds.combined_forecast"`.
2. `simulated` is a JSON boolean, `scenario` a non-empty string, `currency` `"USD"`.
3. `horizon_days` is the integer 30 and `reference_date` a real calendar date.
4. Exactly five weeks numbered 1 to 5; week 1 starts the day after `reference_date`, each week
   starts the day after the previous one ends, `days` is the inclusive count (7, 7, 7, 7, 2), and
   week 5 ends on `reference_date` + 30 days.
5. In every week, lower ≤ `ml_estimated_net` ≤ upper, and `ending_balance_with_ml_lower` ≤
   `ending_balance_with_ml` ≤ `ending_balance_with_ml_upper`.
6. Known items are commitments or expected inflows; planning ids are unique across both lists;
   each known item's effective date lies inside the week it names; each overdue item's effective
   date is on or before `reference_date`.
7. In cents: each week's `known_inflows` and `known_outflows` are the sums of its expected-inflow
   and commitment items; the ending balances are the cumulative sums defined above; the totals
   are the week sums and week 5's balances (the range included); overdue items are in no week
   or total.
8. `model.artifact_sha256` is 64 lowercase hex characters and `model.interval_nominal_coverage`
   a decimal string.

## Demonstration forecast (origin 2025-10-31)

Starting cash $21,260,160.02. One overdue commitment, CHS-PC-0190 (public works facility pay
application 4, $497,619.05, due 2025-10-21), is listed and not included.

| Week | Known inflows | Known outflows | ML estimate (80% interval) | Ending, known only | Ending, with ML (80% range) |
|---|---|---|---|---|---|
| Nov 1 to 7 | 0.00 | 0.00 | −184,048.96 (−326,119.47 to −36,943.55) | 21,260,160.02 | 21,076,111.06 (20,934,040.55 to 21,223,216.47) |
| Nov 8 to 14 | 2,500,000.00 | 0.00 | +1,514,676.50 (+1,370,042.00 to +1,661,781.91) | 23,760,160.02 | 25,090,787.56 (24,861,388.98 to 25,314,390.60) |
| Nov 15 to 21 | 0.00 | 707,023.81 | +43,239.77 (−100,274.92 to +190,345.18) | 23,053,136.21 | 24,427,003.52 (24,111,042.10 to 24,723,969.33) |
| Nov 22 to 28 | 303,658.13 | 0.00 | +166,983.05 (+23,468.36 to +314,088.46) | 23,356,794.34 | 24,897,644.70 (24,514,675.88 to 25,344,444.12) |
| Nov 29 to 30 | 0.00 | 0.00 | 0.00 (a weekend) | 23,356,794.34 | 24,897,644.70 (24,513,000.25 to 25,380,918.90) |

Known items: the 2025 bond draw 2 (+2,500,000.00, Nov 12); street resurfacing retainage
(−37,500.00, Nov 17), trail connector pay application 6 (−47,500.00, Nov 20) and facility pay
application 5 (−622,023.81, Nov 21); two grant reimbursement claims (+85,733.63 and +217,924.50,
Nov 28).

## Limitations

- **Simulated history.** Every number is from the generator's assumptions.
- **The 30-day total is weak.** MER-64 found the model beats simple references in every week but
  that the sum of its five weeks did worse than the simple references on development origins
  (30-day MAE $264,563 against $205,777 for same-days-last-year and $179,740 for the mean of prior
  years). The ending balance after 30 days (`ending_balance_with_ml` of week 5 and the totals)
  inherits that: don't read it as more accurate than a simple reference. No other predictor was
  swapped in; the question is with Deep.
- **The ending balance range covers the ML part only.** Weekly ML intervals can't be added up, so
  the range uses the cumulative errors instead (above). Known items carry no uncertainty in it.
  On the 154 final origins (2025-07-01 to 2025-12-01, measured after that period had been seen;
  nothing adjusted) it held the actual ending cash 70.8% of the time at day 30 (nominal 80%), but
  only 22% to 33% at weeks 1 to 3, where slipped and overdue items dominate
  (`docs/ml_model_evaluation.md`). The ranges for weeks 1 to 3 should not be presented as
  "likely". The ranges are not split by business days, so when days 29 and 30 are a weekend (as in
  the demo) the week 5 range is slightly wider than week 4's although the balance is the same.
- **Slipped or changed scheduled items are not modelled.** Known items count in full in the week
  of their effective date at their scheduled amount. In this dataset about 40% of scheduled
  payments settle 1 to 8 weeks late and amounts differ by several percent, so a single late bond
  draw can move a week's ending balance by millions. That error is carried, not modelled.
- **Overdue records are left out** (above), although the evidence suggests most settle within
  the 30 days.
- Organization-wide only; settlement processing beyond scheduled amounts is deferred by the
  ticket. Line endings: `.gitattributes` does not cover this folder (its bytes aren't hash-checked);
  the writer always writes LF.
