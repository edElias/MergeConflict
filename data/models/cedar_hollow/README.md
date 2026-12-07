# Cedar Hollow organization-wide ML prediction (MER-64, ML-02)

> **Simulated data.** The model is trained and evaluated only on the simulated Cedar Hollow
> history (`data/simulation/cedar_hollow/`, dataset 1.0.0). Label every result built on it as
> simulated. Nothing here says how well it would do on a real city's ledger.

The frozen ML model that predicts, for a forecast origin t, the organization-wide **residual net
cash movement** in each of the five horizon groups t+1..t+7, t+8..t+14, t+15..t+21, t+22..t+28
and the partial t+29..t+30, with an 80% interval. "Residual" is ADR-004's: posted net movement
minus settlements of planning records already known at t. MER-65 adds posted cash and the known
open planning records; MER-69 scores the frozen model on the final origins; MER-66 reads the
saved forecast. This README also records the team's decision **OD-06** (algorithm, features,
parameters and libraries for ML-02).

| | |
|---|---|
| Model | `cedar-hollow-org-residual` 1.0.0 (`ml/model.py`) |
| Algorithm | Ridge regression on calendar counts, no intercept, alpha 10 (scikit-learn 1.9.1) |
| Features | 42 counts of business days by calendar position over the group's days (below) |
| Trained on | 1,248 daily origins 2022-01-01 to 2025-06-01; every outcome day on or before 2025-07-01 |
| Dataset | Cedar Hollow simulated history 1.0.0, preparation 1.0.0 (hashes in `model_record.json`) |
| Interval | 80% central interval from out-of-sample development errors |
| Artifact | `model.json`, SHA-256 `f89c85fde42d1bfd7425a8cf6bfbc90b9afe7d60ef76934dcc4b0f3409f82b12` |

## Commands

```
.venv/bin/python ml/model.py train      # compare candidates, select, refit once, write model.json + model_record.json + cumulative_interval.json
.venv/bin/python ml/model.py predict    # write ml_forecast_2025-10-31.json from the frozen model
.venv/bin/python ml/test_model.py       # or: .venv/bin/python -m unittest discover -s ml -p 'test_*.py'
```

- `train` is deterministic: rerunning it writes byte-identical `model.json`,
  `model_record.json` and `cumulative_interval.json` (the test retrains into a temporary folder and compares). It takes a few
  seconds. It refuses to train if `prepare()` reports any invalid record or mismatch.
- `predict` accepts another origin and output path: `predict 2025-08-15 out.json`. Only the
  `generated_at` field changes between runs.
- Windows: `.gitattributes` stops Git converting line endings in `data/simulation/**`,
  `data/prepared/**` and this folder, so the byte hashes hold on a `core.autocrlf=true` checkout.

## Files

| File | What it is |
|---|---|
| `model.json` | The frozen model: feature names, coefficients (dollars per unit of each feature), interval offsets (integer cents). 3 KB, plain JSON, no pickle |
| `model_record.json` | Machine-readable record: model version, artifact SHA-256, algorithm and hyperparameters, feature list, training cutoff and origins, dataset version with the input file hashes and manifest hash, preparation version, library versions, seed, every development result, the selection rule, interval method and coverage |
| `cumulative_interval.json` | Added for the combined forecast file 1.1 (MER-65): the 80% interval offsets (integer cents) for the cumulative residual through each group end (days 7, 14, 21, 28, 30), from the same out-of-sample development errors as the weekly interval, summed per origin; tied to `model.json` by its SHA-256. `model.json` and the record are unchanged by it |
| `ml_forecast_2025-10-31.json` | The genuine ML forecast for November 1 to 30, 2025 from the end of October 31, 2025 |

`load_model()` recomputes the SHA-256 of `model.json` and raises `ModelError` if it differs from
the record, so a hand-edited or partially copied model fails loudly instead of predicting. It also
raises `ModelError` if `cumulative_interval.json` is missing or names another artifact SHA-256.

## What it predicts

- **Target**: `prepare.outcomes(p, t)[g]["residual_net"]` per group, organization-wide (all six
  funds, internal transfers excluded). No per-fund predictions (per-fund ML is deferred).
- **Sign**: positive = organization cash increases, negative = it decreases.
- **Units**: integer cents from `predict()`; in the forecast file, US dollars as decimal strings
  with exactly two places (`"-184048.96"`), so there is never binary-float noise.
- **Not included**: planning records known at t (MER-65 adds them), and the difference between a
  known record's schedule and what later settled (forecast error that MER-65 carries).

## Decision OD-06: algorithm, features, parameters, libraries

**Algorithm: ridge regression with no intercept, pooled over the five groups.** Each feature is a
count over the group's target days, so a coefficient is "dollars of residual net movement per
business day of that kind", and a group's prediction is the sum of its days' effects. That makes
the 2-day final group consistent with the 7-day groups without a separate model, and every
number can be explained. Alpha 10 (chosen on development, grid 1, 10, 100). Solver `cholesky`.

**Features** (all computed from calendar facts about the target days; the selected model uses no
history at all). Every count is over **business days** (Monday to Friday except the four
holidays the city observes: New Year's Day, Independence Day, Thanksgiving, Christmas, with
Saturday holidays observed Friday and Sunday holidays Monday); nothing posts on other days.

| Features | Count | Captures |
|---|---|---|
| `bd_<weekday>_c<0/1>` | 10 | Weekday x a fixed two-week cycle (week parity counted from 0001-01-01): biweekly payroll Fridays |
| `bd_dom_<a>_<b>` | 8 | Day-of-month bins 1-3, 4-7, 8-9, 10-12, 13-15, 16-20, 21-25, 26-31 |
| `bd_month_<mm>` | 12 | Month of year: seasonal levels (water, pool, road salt, permits) |
| `bd_first_of_month`, `bd_last_of_month` | 2 | Month-start benefits and utilities, month-end |
| `bd_month_<mm>_dom_10_12` | 12 | Month x the 10th to 12th: property and sales tax distributions differ by month |

The day-of-month bins were chosen from 2022-2023 history only (tax distributions arrive on the
10th to 12th). Largest coefficients of the frozen model, per business day: November 10th-12th
+$384,964, May 10th-12th +$273,672, payroll Friday (cycle 1) −$271,347, December 10th-12th
+$255,334, first business day of a month −$102,316.

**Libraries**: numpy 2.5.5 and scikit-learn 1.9.1 for training (already pinned in
`ml/requirements.txt`; nothing added). Prediction is a dot product in plain Python from
`model.json`, so it needs no unpickling and doesn't depend on the scikit-learn version. Seed 64
(used by the gradient-boosting candidate and the bootstrap).

**Why not something heavier**: the target is strongly calendar-driven and the training sample is
small (two years for candidates, about 17 independent 30-day windows of development). A
gradient-boosting candidate was compared and did worse than the selected ridge model on
development (below). The selection rule would only have accepted a non-linear model if it were
more than 10% better and the bootstrap interval of the difference excluded zero.

## Protocol

| Period | Origins (daily) | Count | Outcome days | Used for |
|---|---|---|---|---|
| `train` | 2022-01-01 to 2023-12-01 | 700 | 2022-01-02 to 2023-12-31 | Fitting every candidate |
| `development` | 2024-01-01 to 2025-06-01 | 518 | 2024-01-02 to 2025-07-01 | Choosing candidate, features, alpha; interval |
| `fit` | 2022-01-01 to 2025-06-01 | 1,248 | to 2025-07-01 | The single refit of the chosen configuration (frozen) |
| `final` | 2025-07-01 to 2025-12-01 | 154 | 2025-07-02 to 2025-12-31 | MER-69 only; never looked at here |

- **Spacing: every calendar day.** Origins on every weekday are needed because the forecast can be
  asked on any day (the demo origin is a Friday), and the five groups shift against the payroll
  cycle and the month with it. Consecutive origins share 29 of 30 target days, so the 518
  development origins are worth only about 17 independent 30-day windows. Development MAEs are
  therefore read with a moving-block bootstrap (blocks of 30 consecutive origins, 2,000
  resamples, seed 64) and differences are reported as 90% intervals, not as if the 518 origins
  were independent.
- Candidates using history features need 364 days of history, so they train on 337 origins
  (2022-12-31 to 2023-12-01). All candidates are scored on the same 518 development origins.
- Retraining is deferred by the ticket: the model was refit once after selection and frozen. No
  walk-forward refit, and nothing after 2025-07-01 was looked at, scored or tuned against.
- The interval offsets come from the development errors of the configuration fitted on the
  training origins only; the frozen refit doesn't change them.

## Development results

MAE = mean absolute error of `residual_net`, in dollars, over the 518 development origins, per
group; **overall** = over all 2,590 origin-group pairs; **30-day total** = MAE of the sum of the
five groups. Lower is better. References are non-ML.

| Model | Hyperparameters | Train origins | t+1..7 | t+8..14 | t+15..21 | t+22..28 | t+29..30 | Overall | RMSE | 30-day total |
|---|---|---|---|---|---|---|---|---|---|---|
| Reference: same days last year (364 days back) | | | 145,245 | 145,097 | 146,658 | 146,756 | 111,956 | 139,142 | 237,182 | 205,777 |
| Reference: mean of prior years (364, 728, 1,092 days back) | | | 164,945 | 165,361 | 165,192 | 166,452 | 118,480 | 156,086 | 247,007 | 179,740 |
| Reference: zero | | | 249,314 | 249,937 | 251,031 | 250,069 | 125,752 | 225,220 | 309,060 | 369,796 |
| ridge_calendar | alpha=10 | 700 | 160,053 | 159,453 | 157,974 | 158,425 | 93,176 | 145,816 | 207,042 | 236,445 |
| **ridge_calendar_tax_days (selected)** | **alpha=10** | 700 | **107,562** | **109,007** | **108,126** | **109,005** | **80,645** | **102,869** | **156,910** | 264,563 |
| ridge_calendar_month_dom (all 96 month x bin cells) | alpha=10 | 700 | 120,979 | 122,245 | 124,230 | 123,326 | 84,997 | 115,156 | 171,875 | 267,668 |
| ridge_calendar_history (+ same days last year, trailing level) | alpha=100 | 337 | 130,713 | 131,226 | 132,861 | 133,134 | 103,777 | 126,342 | 208,598 | 220,168 |
| hgb_calendar_history (HistGradientBoosting) | lr 0.05, 500 iter, depth 3 | 337 | 111,045 | 110,879 | 113,001 | 114,697 | 93,917 | 108,708 | 178,882 | 202,293 |
| ridge_calendar_tax_days_sdly (+ same days last year; post hoc, see below) | alpha=1 | 337 | 117,652 | 118,280 | 119,161 | 120,024 | 85,974 | 112,218 | 178,190 | 256,847 |

Each candidate's best alpha is shown; every hyperparameter setting is in `model_record.json`.

- **Per group, the ML model adds skill.** Against same-days-last-year its overall MAE is 26.1%
  lower (90% bootstrap interval of the difference −$58,682 to −$22,055), and it is lower in every
  group. Against the mean of prior years it is 34.1% lower (−$76,056 to −$38,423).
- **On the 30-day total, both simple references beat it.** Summing the five groups gives a
  30-day MAE of $264,563, against $205,777 for same-days-last-year (ML 28.6% worse; difference
  +$22,030 to +$108,239) and $179,740 for the mean of prior years (47.2% worse). The calendar
  model's group errors are close to independent, so they add up over five groups. The
  references are often wrong about which week something lands in, but those timing errors
  cancel in the total. **MER-65: if you need a 30-day total, don't assume that summing these
  groups is better than a simple reference.** On development it was not. The ticket's formal
  requirement is the weekly groups, and selection was on those.
- `ridge_calendar_tax_days` and the selection rule were added after a first look at development
  results. The first candidates' full month x day-of-month grid (96 cells) split payroll Fridays
  across cells, and those cells drifted as the dates moved from year to year. Keeping only the
  10th-12th interactions fixed it with fewer features. That is selection on development data,
  so its development MAE is somewhat optimistic. The final-origin evaluation (MER-69) is the
  unbiased check.
- `ridge_calendar_tax_days_sdly` (the selected features plus same days last year, same alpha grid)
  was added after the final evaluation of 1.0.0 was seen. It was compared on development only,
  under the unchanged selection rule, and was not selected; version 1.0.0 and `model.json` are
  unchanged. Its post hoc final-period scores are in `docs/ml_model_evaluation.md` and are not a
  clean holdout.

## Interval

**Method**: point + the empirical 10th and 90th percentiles of the selected configuration's
out-of-sample development errors (actual − predicted; fitted on training origins, scored on
development origins). There is one pair of offsets per group for groups 1 to 4. The 2-day group 5
has one pair per number of business days in it (0, 1 or 2), because that changes its scale.
Nominal coverage is **80%**. Targets were not smoothed, clipped or winsorised.

| Cell | Lower offset | Upper offset |
|---|---|---|
| t+1..7 | −142,070.51 | +147,105.41 |
| t+8..14 | −144,634.50 | +147,105.41 |
| t+15..21 | −143,514.69 | +147,105.41 |
| t+22..28 | −143,514.69 | +147,105.41 |
| t+29..30, 0 business days | 0.00 | 0.00 |
| t+29..30, 1 business day | −92,080.28 | +140,721.08 |
| t+29..30, 2 business days | −139,461.04 | +148,261.67 |

- Groups 1 to 4 have almost the same offsets because the selected model uses only the calendar.
  The t+8..14 window from origin t is the t+1..7 window from origin t+7, so across daily origins
  the four groups see nearly the same errors.
- A group with no business days gets prediction 0.00 and interval [0.00, 0.00]. Nothing posts
  on weekends or the four holidays in this dataset (the test checks this), and every such
  development error was exactly zero.
- **Empirical coverage on development**: 80.3% overall (79.5% to 82.6% by group). This is
  in-sample, so it's about 80% by construction. As an honest check, offsets calibrated on one
  half of development and applied to the other half covered **79.2%** (first half calibrating
  the second, split at origin 2024-09-16) and **81.7%** (the reverse), and 78.0% to 83.8% by group.
- The frozen model was refit with 18 more months than the model that produced these errors, so
  its errors may be somewhat smaller and the interval somewhat conservative. Whether it covers
  80% on July to December 2025 is for MER-69 to measure.
- The interval width doesn't depend on the season. Development errors are larger around the tax
  months, so coverage is likely below 80% there and above it in quiet months.

## Demonstration forecast (origin 2025-10-31)

`ml_forecast_2025-10-31.json`, from the frozen model. The model's training outcomes end on
2025-07-01, and its features for this origin are calendar facts about November 2025, so nothing
after October 31, 2025 entered the forecast:

| Group | Days | Predicted residual net | 80% interval |
|---|---|---|---|
| 2025-11-01 to 11-07 | 7 | −184,048.96 | −326,119.47 to −36,943.55 |
| 2025-11-08 to 11-14 | 7 | +1,514,676.50 | +1,370,042.00 to +1,661,781.91 |
| 2025-11-15 to 11-21 | 7 | +43,239.77 | −100,274.92 to +190,345.18 |
| 2025-11-22 to 11-28 | 7 | +166,983.05 | +23,468.36 to +314,088.46 |
| 2025-11-29 to 11-30 | 2 | 0.00 | 0.00 to 0.00 (a weekend) |

The file's fields: `reference_date`, the five `groups` (`first_day`, `last_day`, `days`,
`predicted_residual_net`, `lower`, `upper`), `units`, the sign convention, `interval` (nominal
coverage and method), `model_id`, `model_version`, `model_artifact_sha256`, `dataset_version`,
`preparation_version`, `generated_at` (UTC) and `simulated_history: true`.

## Using it from Python

```python
import sys; sys.path.insert(0, "ml")
import model, prepare

p = prepare.prepare(); assert p.conforms
m = model.load_model()                                   # ModelError if model.json doesn't match its record
model.predict(m, p, "2025-10-31")                        # 5 dicts: group, first_day, last_day, days, point, lower, upper (cents)
model.origins("final")                                   # 154 daily origins 2025-07-01..2025-12-01 ("train", "development", "fit" too)
model.features(p, "2025-10-31")                          # 5 dicts of every candidate feature, from as_of(p, t) only
model.targets(p, "2025-10-31")                           # residual_net per group, cents (scoring only)
model.forecast_document(m, p, "2025-10-31", generated_at)  # the forecast file as a dict
```

`features()` includes the history features the candidates and references used
(`hist_same_days_last_year`, `hist_mean_prior_years`, `hist_trailing_364_level`, in dollars,
`None` without 364 days of history), so a baseline can be evaluated on exactly the same origins,
inputs and targets. The module docstring lists the public surface; anything starting with `_`
is private.

## Leakage and reproducibility checks (`ml/test_model.py`)

- **No look-ahead**: at six origins (2022-03-15, 2023-06-30, 2025-06-01, 2025-07-01, 2025-10-31,
  2025-12-01) the test deletes every ledger row, transfer and settlement dated after the origin
  and every planning record known after it (and reopens records closed after it), re-prepares
  that copy, and checks that `features()` and `predict()` return exactly the same result. A
  companion test deletes one row from last year's matching window and checks that the
  history features notice, so the check has teeth.
- **No training example past its cutoff**: every `train` origin's outcomes end by 2023-12-31,
  every `fit` origin's by 2025-07-01, the record's last training origin ends exactly on
  2025-07-01, and building examples for a later origin raises an error.
- The artifact hash matches the record, and a changed or missing artifact raises `ModelError`.
- Retraining is byte-identical, and the record carries the dataset version, input hashes,
  preparation version and the installed library versions.
- The forecast file equals a fresh `forecast_document()` (apart from `generated_at`), its money
  values have exactly two decimals, and the files here use LF line endings.

## Limitations

- **Simulated data.** The patterns are the generator's assumptions. Payroll and tax timing in
  particular are more regular than a real city's, which flatters a calendar model.
- **Small sample, overlapping origins.** About 17 independent 30-day windows of development.
  Differences of a few percent between candidates are noise (see the bootstrap intervals).
- **The 30-day total is weak** (above): on development, simple references beat the sum of the
  groups.
- **No trend or level adaptation.** The selected model has no history features, so it doesn't
  follow growth in payroll or revenue except through the refit. Retraining is deferred, so the
  frozen model's calendar effects date from 2022 to mid-2025. Irregular items (emergencies,
  large permits, repairs) are not predictable from the calendar and show up as error.
- **Interval**: constant per group and cell, not seasonal; empirical quantiles from 518
  correlated origins.
- **Holidays**: only the four holidays the dataset observes. A real deployment would need the
  city's actual holiday and payroll calendars.
- Organization-wide only. Per-fund ML and retraining are deferred by the ticket.
