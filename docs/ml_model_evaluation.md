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
  $122,318, same days last year $91,253. The difference, +$31,065
  (90% interval +$9,341 to +$47,862), is clear of zero: under the rule we fixed before scoring,
  *baseline better*. The baseline's point estimate is lower in every group. This
  reverses the development result, where the model's pooled MAE was 26.1% lower.
- **30-day total: the baselines win or tie.** Average miss of the 30-day total: ML model
  $229,493, same days last year $184,774 (*not distinguishable (baseline lower)*), mean of prior
  years $181,801 (*baseline better*). Same pattern as on development.
- **Where the model does win:** against the mean of prior years on weekly groups (*model better*,
  $122,318 vs $158,485), and against forecasting zero on everything ($254,540
  pooled, $471,749 for the 30-day total).
- **The 80% interval is too narrow:** it held the actual 69.6% of the time (90% interval
  63.6% to 76.4%), and only 54.7% for groups starting in November.
- **November demo forecast:** the model missed November's 30-day total by $561,876;
  same days last year missed by $40,595. The model over-predicted the week of the
  November property tax distribution (2025-11-08 to 2025-11-14) by $500,371.
- **"Same days last year" as a model feature (tried post hoc, after these results):** it lost on
  development ($112,218 vs $102,869), so version 1.0.0 stays. Not a clean
  holdout: on the final period it scored $126,858 per weekly group, against $122,318
  for 1.0.0 and $91,253 for the baseline. See [the experiment](#post-hoc-experiment-same-days-last-year-as-a-ridge-feature).
- **How much evidence:** 154 daily forecast origins, but they overlap, so this is about
  5.1 independent 30-day windows (about 26 independent weeks). Treat every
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
| Development | 2024-01-01 to 2025-06-01 (518 daily) | to 2025-07-01 | Choosing the model and its interval (MER-64) |
| Frozen refit | 2022-01-01 to 2025-06-01 | to 2025-07-01 | The single refit of the chosen model (MER-64) |
| **Final scoring** | **2025-07-01 to 2025-12-01 (154 daily)** | **2025-07-02 to 2025-12-31** | **This report only; first look** |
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
up to each origin, while the frozen model's training ends on 2025-07-01. That is how the two would
work in use, since retraining is deferred.

## Metrics and why they suit a treasury cash forecast

- **Primary: mean absolute error (MAE) of the residual net movement, in dollars**, per weekly group
  and pooled over all 770 origin-group pairs. A treasurer reads "on average we miss by $X a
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

- Model: the frozen cedar-hollow-org-residual 1.0.0 as load_model() returns it (hash-checked), scored once on the final origins; not retrained, re-tuned, re-selected, and its features and interval offsets unchanged.
- Origins: all 154 daily final origins 2025-07-01..2025-12-01; targets residual_net per group (t+1..7, t+8..14, t+15..21, t+22..28, t+29..30), every group included, as on development.
- Baselines (non-ML, same origins, same targets, only history up to the origin): primary same days last year (364 days back); secondary mean of the same days 364, 728 and 1,092 days back; floor zero.
- Primary metric: MAE of residual net movement in dollars, per group and pooled over all origin-group pairs.
- Secondary: bias (mean of actual - predicted), RMSE, MAE of the cumulative movement at each group end (days 7, 14, 21, 28, 30; day 30 = the 30-day total), skill = 1 - MAE(model)/MAE(baseline), and the model's 80% interval coverage (by group, overall, below/above, and by month of the group's first day).
- Uncertainty: moving-block bootstrap over origins, blocks of 30 consecutive origins, 2,000 resamples, seed 69, model and baseline resampled together; 90% percentile intervals.
- Decision rule per comparison: model better if its MAE is lower and the 90% interval of MAE(model) - MAE(baseline) is entirely below zero; baseline better if entirely above zero; otherwise not distinguishable. Headline: pooled group MAE and 30-day-total MAE against same days last year; if they disagree the conclusion is mixed.
- Raw picture: the six non-overlapping origins on the 1st of each month, July to December 2025.
- Demonstration: origin 2025-10-31, per group, cumulative and 30-day total; one origin, no statistical weight.

The plan was not changed after scoring. One post-hoc diagnostic and one post-hoc experiment were
added afterwards and are labelled as such [below](#post-hoc-diagnostic-the-tax-day-feature) and
[below](#post-hoc-experiment-same-days-last-year-as-a-ridge-feature).

## Results on development (quoted from the model record)

518 daily development origins (about 17 independent 30-day windows). The
frozen model's configuration was fitted on the initial training origins and scored here
out-of-sample, but it was selected on these origins, so it is optimistic. MAE in dollars:

| Method | t+1..7 | t+8..14 | t+15..21 | t+22..28 | t+29..30 | Overall | RMSE | 30-day total |
|---|---|---|---|---|---|---|---|---|
| Same days last year | $145,245 | $145,097 | $146,658 | $146,756 | $111,956 | $139,142 | $237,182 | $205,777 |
| Mean of prior years | $164,945 | $165,361 | $165,192 | $166,452 | $118,480 | $156,086 | $247,007 | $179,740 |
| Zero | $249,314 | $249,937 | $251,031 | $250,069 | $125,752 | $225,220 | $309,060 | $369,796 |
| ML model (ridge_calendar_tax_days, alpha 10) | $107,562 | $109,007 | $108,126 | $109,005 | $80,645 | $102,869 | $156,910 | $264,563 |

On development the model beat same days last year per group (difference in pooled MAE
−$58,682 to −$22,055, 90% interval), but **lost on the 30-day total** to same days last year
(difference +$22,030 to +$108,239) and to the mean of prior years (+$49,824 to +$136,491).
Split-half interval coverage on development was 79.2% and 81.7%.

## Results on the final origins

154 daily origins, 2025-07-01 to 2025-12-01; targets 2025-07-02 to
2025-12-31. Errors are actual − predicted, in dollars; 90% intervals from the moving-block
bootstrap.

### MAE per weekly group (primary)

| Method | t+1..7 | t+8..14 | t+15..21 | t+22..28 | t+29..30 | Pooled (90% CI) | RMSE pooled | Bias pooled |
|---|---|---|---|---|---|---|---|---|
| ML model | $124,351 | $125,121 | $130,481 | $132,977 | $98,661 | $122,318 ($97,116 to $149,585) | $179,283 | −$12,605 |
| Same days last year | $97,093 | $97,695 | $96,219 | $92,972 | $72,287 | $91,253 ($77,249 to $114,074) | $160,750 | +$29,547 |
| Mean of prior years | $165,219 | $172,934 | $174,270 | $170,065 | $109,937 | $158,485 ($118,857 to $204,520) | $230,387 | +$24,820 |
| Zero | $248,950 | $292,090 | $305,811 | $294,454 | $131,395 | $254,540 ($227,553 to $277,224) | $370,160 | +$86,269 |

### MAE of the cumulative movement at each group end

| Method | Day 7 | Day 14 | Day 21 | Day 28 | Day 30 = 30-day total (90% CI) | Bias day 30 |
|---|---|---|---|---|---|---|
| ML model | $124,351 | $164,797 | $195,788 | $223,582 | $229,493 ($141,423 to $334,215) | −$63,026 |
| Same days last year | $97,093 | $120,693 | $160,658 | $178,871 | $184,774 ($149,880 to $257,688) | +$147,736 |
| Mean of prior years | $165,219 | $147,492 | $188,508 | $193,346 | $181,801 ($129,035 to $223,932) | +$124,103 |
| Zero | $248,950 | $250,196 | $421,123 | $436,201 | $471,749 ($177,671 to $709,829) | +$431,343 |

### Model against each baseline

Negative differences and positive skill favour the model.

| Comparison | Quantity | MAE(model) − MAE(baseline) | 90% bootstrap CI | Skill | Verdict (pre-declared rule) |
|---|---|---|---|---|---|
| vs same days last year | Pooled groups | +$31,065 | +$9,341 to +$47,862 | −34.0% | baseline better |
|  | Group t+1..7 | +$27,258 | +$224 to +$51,850 | −28.1% | baseline better |
|  | Group t+8..14 | +$27,426 | +$1,326 to +$56,597 | −28.1% | baseline better |
|  | Group t+15..21 | +$34,262 | +$779 to +$56,061 | −35.6% | baseline better |
|  | Group t+22..28 | +$40,005 | +$3,162 to +$62,117 | −43.0% | baseline better |
|  | Group t+29..30 | +$26,375 | −$1,574 to +$48,280 | −36.5% | not distinguishable (baseline lower) |
|  | Cumulative day 7 | +$27,258 | +$224 to +$51,850 | −28.1% | baseline better |
|  | Cumulative day 14 | +$44,104 | −$13,047 to +$88,855 | −36.5% | not distinguishable (baseline lower) |
|  | Cumulative day 21 | +$35,129 | −$34,993 to +$106,578 | −21.9% | not distinguishable (baseline lower) |
|  | Cumulative day 28 | +$44,710 | −$55,491 to +$129,365 | −25.0% | not distinguishable (baseline lower) |
|  | **30-day total** | +$44,719 | −$68,999 to +$146,903 | −24.2% | **not distinguishable (baseline lower)** |
| vs mean of prior years | Pooled groups | −$36,167 | −$60,733 to −$13,070 | 22.8% | model better |
|  | Group t+1..7 | −$40,867 | −$76,591 to −$7,603 | 24.7% | model better |
|  | Group t+8..14 | −$47,813 | −$78,115 to −$8,228 | 27.6% | model better |
|  | Group t+15..21 | −$43,788 | −$76,532 to −$8,546 | 25.1% | model better |
|  | Group t+22..28 | −$37,088 | −$72,597 to −$6,130 | 21.8% | model better |
|  | Group t+29..30 | −$11,276 | −$30,371 to −$898 | 10.3% | model better |
|  | Cumulative day 7 | −$40,867 | −$76,591 to −$7,603 | 24.7% | model better |
|  | Cumulative day 14 | +$17,306 | −$4,085 to +$36,557 | −11.7% | not distinguishable (baseline lower) |
|  | Cumulative day 21 | +$7,280 | −$25,601 to +$67,236 | −3.9% | not distinguishable (baseline lower) |
|  | Cumulative day 28 | +$30,236 | −$6,361 to +$89,543 | −15.6% | not distinguishable (baseline lower) |
|  | **30-day total** | +$47,692 | +$3,952 to +$122,721 | −26.2% | **baseline better** |
| vs zero | Pooled groups | −$132,222 | −$160,183 to −$98,846 | 51.9% | model better |
|  | Group t+1..7 | −$124,599 | −$188,567 to −$103,941 | 50.0% | model better |
|  | Group t+8..14 | −$166,969 | −$193,957 to −$110,370 | 57.2% | model better |
|  | Group t+15..21 | −$175,330 | −$203,587 to −$112,443 | 57.3% | model better |
|  | Group t+22..28 | −$161,477 | −$205,382 to −$113,775 | 54.8% | model better |
|  | Group t+29..30 | −$32,733 | −$50,129 to −$18,617 | 24.9% | model better |
|  | Cumulative day 7 | −$124,599 | −$188,567 to −$103,941 | 50.0% | model better |
|  | Cumulative day 14 | −$85,398 | −$132,362 to −$16,320 | 34.1% | model better |
|  | Cumulative day 21 | −$225,335 | −$276,332 to −$114,511 | 53.5% | model better |
|  | Cumulative day 28 | −$212,620 | −$344,343 to −$3,342 | 48.7% | model better |
|  | **30-day total** | −$242,257 | −$379,363 to −$27,946 | 51.4% | **model better** |

**Read plainly:**

- **Same days last year beats the model** on the pooled weekly MAE (*baseline better*)
  and in 4 of the 5 groups individually; in the fifth its point estimate
  is also lower. Cumulatively: day 7: baseline better; day 14: not distinguishable (baseline lower); day 21: not distinguishable (baseline lower); day 28: not distinguishable (baseline lower); day 30: not distinguishable (baseline lower). The model is not better on any quantity.
- **Mean of prior years:** the model is better per weekly group (*model better*,
  5 of 5 groups), but the baseline is better on the 30-day total
  (*baseline better*). Cumulatively: day 7: model better; day 14: not distinguishable (baseline lower); day 21: not distinguishable (baseline lower); day 28: not distinguishable (baseline lower); day 30: baseline better.
- **Zero:** the model is better on every quantity.
- **Bias:** the model over-forecasts cash on average (−$12,605 per group,
  −$63,026 over 30 days); both seasonal baselines under-forecast
  (+$29,547 and +$24,820 per group). Revenue growth since last year is a
  plausible reason for the baselines' sign; the model's is examined below.

### Interval coverage (model only; baselines have no interval)

|  | t+1..7 | t+8..14 | t+15..21 | t+22..28 | t+29..30 | Overall (90% CI) | Below lower | Above upper |
|---|---|---|---|---|---|---|---|---|
| Coverage | 68.2% | 68.2% | 66.9% | 65.6% | 79.2% | 69.6% (63.6% to 76.4%) | 16.1% | 14.3% |

By the month in which the group starts:

| Month of group start | Groups | Coverage |
|---|---|---|
| 2025-07 | 80 | 77.5% |
| 2025-08 | 155 | 78.1% |
| 2025-09 | 150 | 70.7% |
| 2025-10 | 155 | 74.8% |
| 2025-11 | 150 | 54.7% |
| 2025-12 | 80 | 61.3% |

The interval held the actual 69.6% of the time against a nominal 80%, and the 90%
bootstrap interval (63.6% to 76.4%) does not reach 80%: **the interval is too narrow on
the final period.** Misses are on both sides (16.1% below, 14.3% above). Coverage
was weakest for groups starting in November (54.7%) and December (61.3%),
the property tax months. 22 of the 154 final group-5 windows (t+29..30) had no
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
the 154 final origins:

| 80% range held | Day 7 | Day 14 | Day 21 | Day 28 | Day 30 (90% CI) | Below lower, day 30 | Above upper, day 30 |
|---|---|---|---|---|---|---|---|
| Development, cumulative residual (in sample, by construction) | 79.9% | 79.9% | 80.1% | 80.3% | 79.9% |  |  |
| Final, cumulative residual | 68.2% | 77.9% | 83.8% | 89.0% | 86.4% (66.9% to 100.0%) | 13.0% | 0.6% |
| Final, actual ending cash (the forecast file's range) | 32.5% | 22.1% | 24.7% | 64.9% | 70.8% (58.4% to 90.3%) | 16.2% | 13.0% |

- **Day 30 (the figure for the Forecast page):** the range held the actual ending cash
  **70.8%** of the time (90% interval 58.4% to 90.3%), against a
  nominal 80%. For the cumulative residual alone it held 86.4% (66.9% to
  100.0%).
- **Weeks 1 to 3: do not present the range as "likely".** It held the actual ending cash only
  22.1% to 32.5% of the time. Mostly not because of the ML
  part (compare the residual row): known items that settle late, early or at another amount, and
  overdue items left out, move the actual balance, and the range allows for none of it. Most of
  them settle within the 30 days, so by days 28 and 30 coverage is higher, though still under 80%.

### The six non-overlapping origins (the raw picture)

One forecast per month, made on the 1st; their 30-day windows don't overlap. "Group MAE" is the
mean absolute error over that forecast's five groups; "total error" is actual − predicted for the
30-day total.

| Origin | Targets | Actual 30-day | ML model: group MAE / total error | Same days last year: group MAE / total error | Mean of prior years: group MAE / total error | Zero: group MAE / total error | Model groups in interval | Closest (groups) | Closest (30-day total) |
|---|---|---|---|---|---|---|---|---|---|
| 2025-07-01 | 2025-07-02 to 2025-07-31 | $225,228 | $117,384 / −$371,096 | $39,517 / +$128,696 | $66,918 / +$3,003 | $56,956 / +$225,228 | 3 of 5 | Same days last year | Mean of prior years |
| 2025-08-01 | 2025-08-02 to 2025-08-31 | $289,771 | $83,277 / +$348,087 | $44,274 / +$117,470 | $142,983 / +$376,684 | $329,396 / +$289,771 | 4 of 5 | Same days last year | Same days last year |
| 2025-09-01 | 2025-09-02 to 2025-10-01 | $154,800 | $107,635 / −$81,368 | $20,438 / −$3,210 | $101,540 / −$24,702 | $323,471 / +$154,800 | 3 of 5 | Same days last year | Same days last year |
| 2025-10-01 | 2025-10-02 to 2025-10-31 | $296,480 | $93,353 / +$305,608 | $93,972 / +$469,858 | $102,354 / +$260,390 | $282,865 / +$296,480 | 4 of 5 | ML model | Mean of prior years |
| 2025-11-01 | 2025-11-02 to 2025-12-01 | $902,165 | $156,155 / −$604,896 | $32,863 / −$44,071 | $293,429 / +$69,868 | $272,992 / +$902,165 | 3 of 5 | Same days last year | Same days last year |
| 2025-12-01 | 2025-12-02 to 2025-12-31 | $1,322,549 | $119,527 / −$218,445 | $58,115 / +$70,051 | $176,421 / +$377,055 | $352,461 / +$1,322,549 | 3 of 5 | Same days last year | Same days last year |

The model was closest on the weekly groups for 1 of these
6 forecasts and closest on the 30-day total for 0 of 6.

## The November demo forecast (origin 2025-10-31)

The committed forecast file `data/models/cedar_hollow/ml_forecast_2025-10-31.json` matches
the frozen model's output. Actual vs forecast per group (dollars):

| Group | Actual | ML model [80% interval] | In interval | Same days last year | Mean of prior years | Zero | Closest |
|---|---|---|---|---|---|---|---|
| 2025-11-01 to 2025-11-07 | −$154,588 | −$184,049 [−$326,119 to −$36,944] | yes | −$182,137 | $430,608 | $0 | Same days last year |
| 2025-11-08 to 2025-11-14 | $1,014,306 | $1,514,676 [$1,370,042 to $1,661,782] | **no** | $1,051,540 | $396,160 | $0 | Same days last year |
| 2025-11-15 to 2025-11-21 | $101,719 | $43,240 [−$100,275 to $190,345] | yes | $165,201 | $66,495 | $0 | Mean of prior years |
| 2025-11-22 to 2025-11-28 | $17,538 | $166,983 [$23,468 to $314,088] | **no** | −$15,035 | −$97,597 | $0 | Zero |
| 2025-11-29 to 2025-11-30 | $0 | $0 [$0 to $0] | yes | $0 | $0 | $0 | ML model = Same days last year = Mean of prior years = Zero |

Cumulative (what reaches the projected balance):

| Through | Actual | ML model (abs error) | Same days last year (abs error) | Mean of prior years (abs error) | Zero (abs error) | Closest |
|---|---|---|---|---|---|---|
| 2025-11-07 (day 7) | −$154,588 | −$184,049 ($29,460) | −$182,137 ($27,549) | $430,608 ($585,196) | $0 ($154,588) | Same days last year |
| 2025-11-14 (day 14) | $859,717 | $1,330,628 ($470,910) | $869,403 ($9,686) | $826,767 ($32,950) | $0 ($859,717) | Same days last year |
| 2025-11-21 (day 21) | $961,437 | $1,373,867 ($412,431) | $1,034,604 ($73,168) | $893,262 ($68,175) | $0 ($961,437) | Mean of prior years |
| 2025-11-28 (day 28) | $978,974 | $1,540,850 ($561,876) | $1,019,569 ($40,595) | $795,665 ($183,309) | $0 ($978,974) | Same days last year |
| 2025-11-30 (day 30) | $978,974 | $1,540,850 ($561,876) | $1,019,569 ($40,595) | $795,665 ($183,309) | $0 ($978,974) | Same days last year |

- The actual fell inside the model's 80% interval in 3 of 5 groups.
- 30-day total: actual $978,974; ML model $1,540,850 (off by
  $561,876); same days last year $1,019,569 (off by $40,595);
  mean of prior years $795,665 (off by $183,309). Closest: Same days last year.
- Most of the model's miss is the week 2025-11-08 to 2025-11-14: it forecast
  $1,514,676 (interval from $1,370,042); the actual was $1,014,306, and same
  days last year forecast $1,051,540.
- **One origin proves nothing statistically.** It illustrates the pattern in the tables above; it
  isn't evidence on its own.

## Post-hoc diagnostic: the tax-day feature

*Added after the final results were seen. Not part of the pre-declared plan; nothing was changed
because of it.*

The county property tax distribution arrives as **one deposit** on the 10th-12th of May, November
and December. The model's tax-day features count **business days** in the 10th-12th, so its
forecast for that deposit scales with how many of those three days are business days (1, 2 or 3):
per business day it adds $338,909 in May, $450,201 in November and
$320,571 in December.

| Month | Business days on the 10th-12th | Model's 10th-12th contribution | Local tax receipts posted 10th-12th |
|---|---|---|---|
| 2022-05 | 3 | $1,016,728 | $1,132,770 |
| 2022-11 | 2 | $900,403 | $1,019,955 |
| 2022-12 | 1 | $320,571 | $951,168 |
| 2023-05 | 3 | $1,016,728 | $1,193,593 |
| 2023-11 | 1 | $450,201 | $1,126,825 |
| 2023-12 | 2 | $641,143 | $1,006,755 |
| 2024-05 | 1 | $338,909 | $1,096,736 |
| 2024-11 | 2 | $900,403 | $1,175,965 |
| 2024-12 | 3 | $961,714 | $1,049,581 |
| 2025-05 | 1 | $338,909 | $1,318,815 |
| 2025-11 | 3 | $1,350,604 | $1,138,645 |
| 2025-12 | 3 | $961,714 | $1,167,113 |

The deposit was between $951,168 and $1,318,815
in every one of these months, but the model's contribution ranged from
$320,571 to $1,350,604, depending on the month and the day count.
In November 2025 (three business days) contribution minus deposit was +$211,960, which
explains **part** of the $500,371 over-forecast of 2025-11-08 to 2025-11-14;
the rest comes from the model's other features and is not decomposed here. The same feature
**under**-forecasts in one-business-day months, and in December 2025 contribution minus deposit
was −$205,399, so it does not explain the low December coverage.

This is a specification weakness of the frozen model, not a coding error: the code does what the
model README documents. It is reported, not fixed: changing the model in response to final-period
results would make this evaluation meaningless for the changed model (see
[Decisions for Deep](#decisions-for-deep)).

## Post-hoc experiment: same days last year as a ridge feature

*Added after the final evaluation of version 1.0.0 was seen; not a clean holdout. Version 1.0.0
is unchanged and still the model.*

The project manager asked to try "same days last year" as a feature. One candidate was specified
in advance and nothing else was tuned: `ridge_calendar_tax_days_sdly`, the selected model's features plus the
same-days-last-year value for each group, ridge with the same alpha grid (1, 10, 100). It was fitted
on the initial training origins and compared on development origins only, under the unchanged
selection rule; nothing after 2025-07-01 influenced the choice.

**Handicap:** the history feature needs a full prior year, so the candidate trains on
337 origins instead of 700 (and, refit, on 885
origins from 2022-12-30 instead of 1248). This is how the history
features work; it was not worked around. Development MAE in dollars:

| Method | Alpha | Training origins | t+1..7 | t+8..14 | t+15..21 | t+22..28 | t+29..30 | Overall | 30-day total |
|---|---|---|---|---|---|---|---|---|---|
| ridge_calendar_tax_days_sdly (post hoc) | 1 | 337 | $117,652 | $118,280 | $119,161 | $120,024 | $85,974 | $112,218 | $256,847 |
| ridge_calendar_tax_days_sdly (post hoc) | 10 | 337 | $119,481 | $119,876 | $120,844 | $121,614 | $91,004 | $114,564 | $239,993 |
| ridge_calendar_tax_days_sdly (post hoc) | 100 | 337 | $128,040 | $128,076 | $129,380 | $129,966 | $101,362 | $123,365 | $225,985 |
| ridge_calendar_tax_days (selected, 1.0.0) | 10 | 700 | $107,562 | $109,007 | $108,126 | $109,005 | $80,645 | $102,869 | $264,563 |

Its best development MAE, $112,218 (alpha 1), is higher than the selected
model's $102,869, so it was not selected and version 1.0.0 stays.

**Post hoc final-period scores** (the candidate at alpha 1, refit on the fit origins, scored
on the same 154 final origins and targets as above, with an 80% interval made the same way
as the frozen model's, from its own development errors). These numbers were not used for any
choice:

| Method | Pooled weekly MAE (90% CI) | 30-day total MAE (90% CI) | Bias pooled | 80% interval coverage (90% CI) |
|---|---|---|---|---|
| ridge_calendar_tax_days_sdly, alpha 1 (post hoc) | $126,858 ($87,536 to $174,196) | $259,327 ($146,633 to $437,829) | −$15,001 | 82.7% (76.0% to 88.6%) |
| ML model 1.0.0 (frozen) | $122,318 ($97,116 to $149,585) | $229,493 ($141,423 to $334,215) | −$12,605 | 69.6% (63.6% to 76.4%) |
| Same days last year | $91,253 ($77,249 to $114,074) | $184,774 ($149,880 to $257,688) | +$29,547 | no interval |

Candidate minus frozen 1.0.0: pooled weekly MAE +$4,540 (90% interval −$10,638 to +$25,326); 30-day total
+$29,834 (90% interval −$7,437 to +$115,183). Candidate minus same days last year: pooled weekly MAE +$35,605 (90% interval +$2,983 to +$68,144);
30-day total +$74,553 (90% interval −$43,948 to +$235,306). Adding the feature did not bring the model level with same days
last year used on its own.

## Uncertainty and how little independent evidence there is

- Neighbouring daily origins share 29 of their 30 target days. The 154 final origins are
  worth about **5.1 independent 30-day windows** (about 26 independent weeks
  for weekly-group errors). The 30-day-total comparison rests on roughly five numbers.
- Intervals come from a moving-block bootstrap over origins: blocks of 30 consecutive
  origins (so overlapping windows stay together), 2,000 resamples, seed 69, 90% percentile
  intervals, model and baseline resampled together. With so few blocks the bootstrap itself is
  rough and probably understates the uncertainty; read "distinguishable" as "consistent across the
  six months", not as a significance test.
- All of the final period is July to December 2025: one half-year of one simulated city. The
  development period ranked the methods differently.

## Leakage and separation of training and evaluation data

- **Chronology:** the frozen model's training outcomes end on 2025-07-01; the first final target
  day is 2025-07-02. Checked in `metrics.json` (`leakage`) and by the test.
- **Frozen artifact:** `model.json` SHA-256 `f89c85fde42d1bfd7425a8cf6bfbc90b9afe7d60ef76934dcc4b0f3409f82b12` equals the model record before and after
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
- **Small sample, overlapping origins:** about 5.1 independent 30-day windows in one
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
- **How to present the interval,** which held about 69.6% instead of 80%.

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
