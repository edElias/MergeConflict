# ML model evaluation: initial comparison (December 6, 2026)

MER-69 (ML-06). Owner: Deep (simulation and ML). Status: **initial comparison**; the final report
is due before submission (see [What the final report still needs](#what-the-final-report-still-needs)).

> **Simulated data.** Every number here comes from the simulated Cedar Hollow history (dataset
> 1.0.0). It says nothing about how the model would do on a real city's ledger.
>
> **Generated file.** `ml/evaluate.py` writes this report from `data/evaluation/cedar_hollow/metrics.json`;
> no number in it is typed by hand. Edit the prose in `ml/evaluation_report_template.md`, then rerun.
>
> **Accuracy stays here and in the presentation.** None of these figures go on the financial
> dashboard or any PHP page.

## Summary (for a presentation slide)

On the untouched final period (forecasts made July 1 to December 1, 2025), **the simple "same days
last year" forecast beat the ML model.**

- **Weekly groups (primary metric): the baseline wins.** Average miss per weekly group: ML model
  {{model_pooled}}, same days last year {{sdly_pooled}}. The difference, {{vs_sdly_pooled_diff}}
  (90% interval {{vs_sdly_pooled_ci}}), is clear of zero: under the rule we fixed before scoring,
  *{{vs_sdly_pooled_verdict}}*. The baseline's point estimate is lower in every group. This
  reverses the development result, where the model's pooled MAE was {{dev_vs_sdly_pooled_skill}} lower.
- **30-day total: the baselines win or tie.** Average miss of the 30-day total: ML model
  {{model_total}}, same days last year {{sdly_total}} (*{{vs_sdly_total_verdict}}*), mean of prior
  years {{mpy_total}} (*{{vs_mpy_total_verdict}}*). Same pattern as on development.
- **Where the model does win:** against the mean of prior years on weekly groups (*{{vs_mpy_pooled_verdict}}*,
  {{model_pooled}} vs {{mpy_pooled}}), and against forecasting zero on everything ({{zero_pooled}}
  pooled, {{zero_total}} for the 30-day total).
- **The 80% interval is too narrow:** it held the actual {{cov_overall}} of the time (90% interval
  {{cov_lo}} to {{cov_hi}}), and only {{cov_2025_11}} for groups starting in November.
- **November demo forecast:** the model missed November's 30-day total by {{demo_model_total_err}};
  same days last year missed by {{demo_sdly_total_err}}. The model over-predicted the week of the
  November property tax distribution ({{demo_g2_first}} to {{demo_g2_last}}) by {{demo_g2_model_err}}.
- **"Same days last year" as a model feature (tried post hoc, after these results):** it lost on
  development ({{ph_dev_overall}} vs {{ph_sel_dev_overall}}), so version 1.0.0 stays. Not a clean
  holdout: on the final period it scored {{ph_pooled}} per weekly group, against {{model_pooled}}
  for 1.0.0 and {{sdly_pooled}} for the baseline. See [the experiment](#post-hoc-experiment-same-days-last-year-as-a-ridge-feature).
- **How much evidence:** {{n_origins}} daily forecast origins, but they overlap, so this is about
  {{windows_30}} independent 30-day windows (about {{windows_7}} independent weeks). Treat every
  number as a rough indication.

**Conclusion:** against the primary baseline, the baseline wins (weekly groups) or ties with a lower
error (30-day total). Against the secondary baseline the result is mixed. The ML model, as frozen,
has not shown that it adds accuracy over a seasonal naive forecast on this data. This is a valid
result and is reported as such.

## Purpose and scope

The ticket asks for documented forecasting performance: chronological splits without leakage, a
comparison with a non-ML baseline on the same origins, inputs and targets, a suitable error metric,
the rationale, methods and limitations, an evaluation of the November demo forecast, and an honest
report where the baseline wins. Scope is the frozen organization-wide model
`cedar-hollow-org-residual` 1.0.0 from MER-64 (ML-02), scored once on the final origins. It is not
retrained, re-tuned or changed here. The combined cash projection (MER-65: posted cash + known
planning records + this residual) is outside this report.

## Data and chronology

| Period | Forecast origins | Target days | Used for |
|---|---|---|---|
| Initial training | 2022-01-01 to 2023-12-01 | 2022 to 2023 | Fitting candidate models (MER-64) |
| Development | 2024-01-01 to 2025-06-01 ({{dev_origins}} daily) | to 2025-07-01 | Choosing the model and its interval (MER-64) |
| Frozen refit | 2022-01-01 to 2025-06-01 | to {{cutoff}} | The single refit of the chosen model (MER-64) |
| **Final scoring** | **{{first_origin}} to {{last_origin}} ({{n_origins}} daily)** | **{{first_target}} to {{last_target}}** | **This report only; first look** |
| Demonstration | 2025-10-31 | 2025-11-01 to 2025-11-30 | The November forecast (inside the final period) |

A forecast made at the end of day t covers days t+1 to t+30 in five groups: t+1..7, t+8..14,
t+15..21, t+22..28 and the partial t+29..30. The quantity forecast is the organization-wide
**residual net cash movement**: posted net movement (all six funds, internal transfers excluded)
minus settlements of planning records already known at t. Positive means cash goes up.

## Model choice and rationale (from the MER-64 model README)

- **Ridge regression, no intercept, alpha 10**, on 42 counts of business days by calendar position
  over each group's days: weekday x two-week payroll cycle, day-of-month bins, month, first and
  last business day of the month, and month x the 10th-12th (when tax distributions arrive). Each
  coefficient reads as "dollars of residual movement per business day of this kind", so every
  prediction can be explained. It uses no history features.
- Chosen on development from five candidates, including a gradient-boosting model that did worse.
  A heavier model would only have been chosen if it were more than 10% better with a bootstrap
  interval excluding zero.
- **Disclosed by the developer:** the selected feature set (the 10th-12th tax-day features) and the
  selection rule were added after a first look at development results. The development numbers
  below are therefore somewhat optimistic, and this final-period evaluation is the unbiased check.
- The 80% interval is the point prediction plus the 10th and 90th percentiles of the model's
  out-of-sample development errors, fixed per group.

## Baselines and why they are fair

| Baseline | Forecast for a group | Role |
|---|---|---|
| Same days last year | The residual movement on the same days 364 days earlier (52 weeks, so the same weekdays) | Primary: the seasonal naive forecast a treasurer could compute by hand |
| Mean of prior years | The mean of the same days 364, 728 and 1,092 days earlier | Secondary: smoother seasonal naive |
| Zero | No residual movement | Floor: "only count what is already scheduled" |

All three are non-ML and use exactly the same origins, the same targets (`model.targets`) and
only information available at the origin: the daily residual history up to and including t
(`prepare.as_of`). They are the same references used on development (the test checks they match
`model.features`' history values, and that the evaluation code reproduces the model record's
development reference MAEs). One asymmetry favours the baselines and is intended: they see history
up to each origin, while the frozen model's training ends on {{cutoff}}. That is how the two would
work in use, since retraining is deferred.

## Metrics and why they suit a treasury cash forecast

- **Primary: mean absolute error (MAE) of the residual net movement, in dollars**, per weekly group
  and pooled over all {{n_pairs}} origin-group pairs. A treasurer reads "on average we miss by $X a
  week" directly. MAE is not dominated by a few large irregular items (emergencies, permits) the way
  squared error is, and it is the metric development used, so the two periods compare directly.
- **Cumulative error at each group end (days 7, 14, 21, 28, 30)**: the projected ending balance
  is posted cash plus the running sum of movements, so this is the error that reaches the balance.
  Day 30 is the 30-day total.
- **Bias** (mean of actual − predicted): a systematic over- or under-forecast matters for cash
  planning even when MAE is similar. **RMSE** is shown for comparison with development.
- **Skill** = 1 − MAE(model) / MAE(baseline): positive means the model is better.
- **Interval coverage**: how often the actual fell inside the model's 80% interval (nominal 80%).
  Percentage errors (MAPE) are not used: residual movement is often near zero and changes sign.

## Evaluation plan (pre-declared, then scored once)

Written in the MER-69 progress log before anything after 2025-07-01 was computed, and stored in
`metrics.json` as `pre_declared_plan`:

{{plan}}

The plan was not changed after scoring. One post-hoc diagnostic and one post-hoc experiment were
added afterwards and are labelled as such [below](#post-hoc-diagnostic-the-tax-day-feature) and
[below](#post-hoc-experiment-same-days-last-year-as-a-ridge-feature).

## Results on development (quoted from the model record)

{{dev_origins}} daily development origins (about {{dev_windows}} independent 30-day windows). The
frozen model's configuration was fitted on the initial training origins and scored here
out-of-sample, but it was selected on these origins, so it is optimistic. MAE in dollars:

{{table:development}}

On development the model beat same days last year per group (difference in pooled MAE
{{dev_vs_sdly_pooled_ci}}, 90% interval), but **lost on the 30-day total** to same days last year
(difference {{dev_vs_sdly_total_ci}}) and to the mean of prior years ({{dev_vs_mpy_total_ci}}).
Split-half interval coverage on development was {{dev_cov_split}}.

## Results on the final origins

{{n_origins}} daily origins, {{first_origin}} to {{last_origin}}; targets {{first_target}} to
{{last_target}}. Errors are actual − predicted, in dollars; 90% intervals from the moving-block
bootstrap.

### MAE per weekly group (primary)

{{table:final_mae}}

### MAE of the cumulative movement at each group end

{{table:final_cumulative}}

### Model against each baseline

Negative differences and positive skill favour the model.

{{table:final_versus}}

**Read plainly:**

- **Same days last year beats the model** on the pooled weekly MAE (*{{vs_sdly_pooled_verdict}}*)
  and in {{vs_sdly_groups_worse}} of the 5 groups individually; in the fifth its point estimate
  is also lower. Cumulatively: {{vs_sdly_cum_verdicts}}. The model is not better on any quantity.
- **Mean of prior years:** the model is better per weekly group (*{{vs_mpy_pooled_verdict}}*,
  {{vs_mpy_groups_better}} of 5 groups), but the baseline is better on the 30-day total
  (*{{vs_mpy_total_verdict}}*). Cumulatively: {{vs_mpy_cum_verdicts}}.
- **Zero:** the model is better on every quantity.
- **Bias:** the model over-forecasts cash on average ({{model_bias_pooled}} per group,
  {{model_bias_total}} over 30 days); both seasonal baselines under-forecast
  ({{sdly_bias_pooled}} and {{mpy_bias_pooled}} per group). Revenue growth since last year is a
  plausible reason for the baselines' sign; the model's is examined below.

### Interval coverage (model only; baselines have no interval)

{{table:coverage_by_group}}

By the month in which the group starts:

{{table:coverage_by_month}}

The interval held the actual {{cov_overall}} of the time against a nominal 80%, and the 90%
bootstrap interval ({{cov_lo}} to {{cov_hi}}) does not reach 80%: **the interval is too narrow on
the final period.** Misses are on both sides ({{cov_below}} below, {{cov_above}} above). Coverage
was weakest for groups starting in November ({{cov_2025_11}}) and December ({{cov_2025_12}}),
the property tax months. {{g5_bd0}} of the {{n_origins}} final group-5 windows (t+29..30) had no
business day; the model predicts exactly zero with interval [0, 0] there and they count as covered,
as on development.

### The 80% range of the projected ending balance (added for forecast file 1.1)

*Added after the final results were seen, when the saved forecast gained a range for its ending
balance (MER-65, forecast file 1.1). Measurement only: the range was fixed from development errors
and nothing was adjusted because of these numbers. The figures above are unchanged.*

The range is the projected ending balance with ML plus the 10th and 90th percentiles of the
model's out-of-sample development errors of the **cumulative** residual at each group end
(`data/models/cedar_hollow/cumulative_interval.json`), the same method as the weekly interval
applied to running sums. Known planning items carry no uncertainty in it. How often it held on
the {{n_origins}} final origins:

{{table:cumulative_range}}

- **Day 30 (the figure for the Forecast page):** the range held the actual ending cash
  **{{cr_cash_30}}** of the time (90% interval {{cr_cash_30_lo}} to {{cr_cash_30_hi}}), against a
  nominal 80%. For the cumulative residual alone it held {{cr_res_30}} ({{cr_res_30_lo}} to
  {{cr_res_30_hi}}).
- **Weeks 1 to 3: do not present the range as "likely".** It held the actual ending cash only
  {{cr_cash_min_weeks_1_3}} to {{cr_cash_max_weeks_1_3}} of the time. Mostly not because of the ML
  part (compare the residual row): known items that settle late, early or at another amount, and
  overdue items left out, move the actual balance, and the range allows for none of it. Most of
  them settle within the 30 days, so by days 28 and 30 coverage is higher, though still under 80%.

### The six non-overlapping origins (the raw picture)

One forecast per month, made on the 1st; their 30-day windows don't overlap. "Group MAE" is the
mean absolute error over that forecast's five groups; "total error" is actual − predicted for the
30-day total.

{{table:non_overlapping}}

The model was closest on the weekly groups for {{no_model_closest_groups}} of these
{{no_count}} forecasts and closest on the 30-day total for {{no_model_closest_total}} of {{no_count}}.

## The November demo forecast (origin 2025-10-31)

The committed forecast file `data/models/cedar_hollow/ml_forecast_2025-10-31.json` {{demo_file_ok}}
the frozen model's output. Actual vs forecast per group (dollars):

{{table:demo_groups}}

Cumulative (what reaches the projected balance):

{{table:demo_cumulative}}

- The actual fell inside the model's 80% interval in {{demo_inside}} of 5 groups.
- 30-day total: actual {{demo_actual_total}}; ML model {{demo_model_total}} (off by
  {{demo_model_total_err}}); same days last year {{demo_sdly_total}} (off by {{demo_sdly_total_err}});
  mean of prior years {{demo_mpy_total}} (off by {{demo_mpy_total_err}}). Closest: {{demo_total_closest}}.
- Most of the model's miss is the week {{demo_g2_first}} to {{demo_g2_last}}: it forecast
  {{demo_g2_model}} (interval from {{demo_g2_lower}}); the actual was {{demo_g2_actual}}, and same
  days last year forecast {{demo_g2_sdly}}.
- **One origin proves nothing statistically.** It illustrates the pattern in the tables above; it
  isn't evidence on its own.

## Post-hoc diagnostic: the tax-day feature

*Added after the final results were seen. Not part of the pre-declared plan; nothing was changed
because of it.*

The county property tax distribution arrives as **one deposit** on the 10th-12th of May, November
and December. The model's tax-day features count **business days** in the 10th-12th, so its
forecast for that deposit scales with how many of those three days are business days (1, 2 or 3):
per business day it adds {{tax_per_day_05}} in May, {{tax_per_day_11}} in November and
{{tax_per_day_12}} in December.

{{table:tax_window}}

The deposit was between {{tax_local_tax_posted_10_12_min}} and {{tax_local_tax_posted_10_12_max}}
in every one of these months, but the model's contribution ranged from
{{tax_model_contribution_min}} to {{tax_model_contribution_max}}, depending on the month and the day count.
In November 2025 (three business days) contribution minus deposit was {{tax_2025_11_excess}}, which
explains **part** of the {{demo_g2_model_err}} over-forecast of {{demo_g2_first}} to {{demo_g2_last}};
the rest comes from the model's other features and is not decomposed here. The same feature
**under**-forecasts in one-business-day months, and in December 2025 contribution minus deposit
was {{tax_2025_12_excess}}, so it does not explain the low December coverage.

This is a specification weakness of the frozen model, not a coding error: the code does what the
model README documents. It is reported, not fixed: changing the model in response to final-period
results would make this evaluation meaningless for the changed model (see
[Decisions for Deep](#decisions-for-deep)).

## Post-hoc experiment: same days last year as a ridge feature

*Added after the final evaluation of version 1.0.0 was seen; not a clean holdout. Version 1.0.0
is unchanged and still the model.*

The project manager asked to try "same days last year" as a feature. One candidate was specified
in advance and nothing else was tuned: `{{ph_candidate}}`, the selected model's features plus the
same-days-last-year value for each group, ridge with the same alpha grid (1, 10, 100). It was fitted
on the initial training origins and compared on development origins only, under the unchanged
selection rule; nothing after 2025-07-01 influenced the choice.

**Handicap:** the history feature needs a full prior year, so the candidate trains on
{{ph_train_origins}} origins instead of {{ph_sel_train_origins}} (and, refit, on {{ph_fit_origins}}
origins from {{ph_fit_first}} instead of {{ph_frozen_fit_origins}}). This is how the history
features work; it was not worked around. Development MAE in dollars:

{{table:post_hoc_sdly_development}}

Its best development MAE, {{ph_dev_overall}} (alpha {{ph_alpha}}), is higher than the selected
model's {{ph_sel_dev_overall}}, so it {{ph_selected}} selected and version 1.0.0 stays.

**Post hoc final-period scores** (the candidate at alpha {{ph_alpha}}, refit on the fit origins, scored
on the same {{n_origins}} final origins and targets as above, with an 80% interval made the same way
as the frozen model's, from its own development errors). These numbers were not used for any
choice:

{{table:post_hoc_sdly_final}}

Candidate minus frozen 1.0.0: pooled weekly MAE {{ph_vs_model_pooled}}; 30-day total
{{ph_vs_model_total}}. Candidate minus same days last year: pooled weekly MAE {{ph_vs_sdly_pooled}};
30-day total {{ph_vs_sdly_total}}. Adding the feature did not bring the model level with same days
last year used on its own.

## Uncertainty and how little independent evidence there is

- Neighbouring daily origins share 29 of their 30 target days. The {{n_origins}} final origins are
  worth about **{{windows_30}} independent 30-day windows** (about {{windows_7}} independent weeks
  for weekly-group errors). The 30-day-total comparison rests on roughly five numbers.
- Intervals come from a moving-block bootstrap over origins: blocks of {{block}} consecutive
  origins (so overlapping windows stay together), {{reps}} resamples, seed {{seed}}, 90% percentile
  intervals, model and baseline resampled together. With so few blocks the bootstrap itself is
  rough and probably understates the uncertainty; read "distinguishable" as "consistent across the
  six months", not as a significance test.
- All of the final period is July to December 2025: one half-year of one simulated city. The
  development period ranked the methods differently.

## Leakage and separation of training and evaluation data

- **Chronology:** the frozen model's training outcomes end on {{cutoff}}; the first final target
  day is {{first_target}}. Checked in `metrics.json` (`leakage`) and by the test.
- **Frozen artifact:** `model.json` SHA-256 `{{sha}}` equals the model record before and after
  scoring; `load_model()` refuses a changed file.
- **Inputs at the origin only:** on a copy of the dataset truncated at the origin (every ledger row,
  transfer and settlement after it deleted, every planning record known after it deleted, records
  closed after it reopened), the baselines and the model's predictions are identical at six final
  origins including the demo origin. A companion test deletes one row in last year's window and
  checks the baseline changes, so the check can fail.
- **Targets:** actuals come from `prepare.outcomes`, used only for scoring.
- **One look:** the final origins were scored once, after the plan above was written. No model,
  feature, interval or baseline was changed afterwards.

## Limitations

- **Simulated history, one simulated city.** The patterns are the generator's assumptions; payroll
  and tax timing are more regular than a real city's.
- **Small sample, overlapping origins:** about {{windows_30}} independent 30-day windows in one
  half-year.
- **No retraining:** the frozen model's calendar effects come from 2022 to mid-2025; the baselines
  see more recent history. That is the deployed situation, but a retrained model might do
  differently.
- **Residual target only:** slippage and amount changes of known planning records are excluded from
  the target, so this is not the accuracy of the projected balance (MER-65).
- **Organization-wide only;** no per-fund evaluation (per-fund ML is deferred).
- **Fixed-width interval:** not seasonal; under-covers in the tax months.
- **Development optimism:** the model's feature set was chosen after a look at development, which
  is part of why development and final disagree.

## What the final report still needs

1. **Deep's decision** on the open questions below, and the response written up.
2. **Combined-forecast accuracy** once MER-65 lands: the projected balance (posted cash + known
   records + residual) against the actual balance on the same origins, including known-item
   slippage, against the same baselines.
3. **Re-run on the merged code** (`ml/evaluate.py`) to confirm these numbers are unchanged after
   MER-65 and MER-66 merge, and teammate review of this report.
4. **Presentation material:** the summary above and a chart of the six non-overlapping months.
5. If any model change is made: a fresh, untouched evaluation period for it (the final period is
   now used) and a clear note that results on July to December 2025 are no longer unbiased for it.

## Decisions for Deep

- **What the November demo and MER-65 should use for the residual:** the frozen ML model (worse than
  same days last year here, but the planned deliverable), same days last year, or both shown with
  this evaluation disclosed.
- **Whether to make a model v1.1** (for example one tax-distribution indicator per month instead of
  a business-day count, or a recalibrated interval). If so, it needs new untouched evaluation data;
  July to December 2025 can no longer serve as its test.
- **How to present the interval,** which held about {{cov_overall}} instead of 80%.

## Reproduce

```
.venv/bin/python ml/evaluate.py                                  # writes metrics.json, per_origin.csv, this report
.venv/bin/python -m unittest discover -s ml -p 'test_*.py'       # every test, including ml/test_evaluate.py
```

| File | What it is |
|---|---|
| `data/evaluation/cedar_hollow/metrics.json` | Every number in this report, the pre-declared plan, leakage facts, the quoted development results |
| `data/evaluation/cedar_hollow/per_origin.csv` | One row per final origin and group: actual, model point and interval, each baseline (dollars) |
| `ml/evaluate.py`, `ml/test_evaluate.py` | The evaluation and its tests |
| `ml/evaluation_report_template.md` | This report's prose; numbers are filled in from `metrics.json` |
