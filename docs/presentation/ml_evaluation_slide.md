# ML evaluation slide

Image: `ml_evaluation_slide.png` (1920x1080, 16:9). Every number comes from
`data/evaluation/cedar_hollow/metrics.json` at commit 5f56a4a (MER-69 initial comparison).

## Title

Our ML model beats "predict zero," but a simple "same days last year" rule is more accurate

## On-slide text

Chart heading: Average miss per forecast week, in dollars (MAE)

Chart subheading: How far off each method was, on average, for one week of cash movement

Bars, best to worst (the ML model's bar in blue #0072B2, the other three in grey #949494):

- Same days last year (copy last year's same weekdays): $91,000
- Our ML model (trained on data up to July 1, 2025): $122,000
- 3-year average (average of the same days, 3 prior years): $158,000
- Predict zero (count only what is already scheduled): $255,000

Takeaways:

1. About half the miss of "predict zero"
   $122,000 vs $255,000 a week, 52% smaller
2. "Same days last year" wins
   It misses about $31,000 less a week than our model. The gap held up in our pre-planned check
3. Our 80% range was too narrow
   Meant to hold the actual value 80% of the time, it held it only 69.6%

Footnote: Simulated Cedar Hollow data. Scored on 154 forecast dates from July to December 2025
that the model never saw. Measures the unscheduled cash movement the ML model predicts, not the
full balance forecast. Lower is better.

## Speaker notes (about 80 to 90 seconds)

Our forecast has two parts: items we know are scheduled, and a machine-learning estimate of
everything else. This slide checks only the machine-learning part.

We froze the model and tested it on 154 forecasts made from July to December 2025, a period it
never saw. We compared it with three simple rules. Each bar is the average miss for one week of
cash movement, so shorter is better.

First, the model clearly beats "predict zero," which means counting only scheduled items. It cuts
the weekly miss roughly in half, from about $255,000 to about $122,000.

Second, and we want to be upfront about this: a very simple rule, "copy the same days from last
year," did better than our model. It missed by about $91,000 a week, roughly $31,000 less. We
wrote our test rules before scoring, and this gap held up. Over the full 30 days the model was
also behind: about $229,000, against about $185,000 for last year's same days.

Third, the model gives a range that should hold the real value 80% of the time. It held it only
69.6% of the time, so that range is too narrow.

This is simulated data, and the forecasts overlap, so it is about five independent months of
evidence. Treat it as a rough indication. On this data, the model has not yet beaten a simple
seasonal rule.

## Likely questions

**Q: So why use machine learning at all?**
A: On this simulated data it does not add accuracy over "same days last year." It does beat
predicting zero, and on weekly misses it beats the 3-year average. We are reporting that as it
is. The team kept the ridge model (decision OD-06), and the app shows its estimate separately
from the known scheduled items, labelled as an estimate. We also tried adding "same days last
year" to the model as a feature. On our development dates that made it worse (about $112,000
average weekly miss against about $103,000), so we kept the original model.

**Q: Why did the model lose?**
A: One likely reason, found after scoring: its tax-day feature scales with how many business days
fall on the 10th to 12th, but the property tax arrives as one deposit. In the November demo it
over-forecast the week of November 8 to 14 by about $500,000. That explains part of the miss,
not all of it, and we did not change the model after seeing the results.

**Q: How sure are you, with 154 forecasts?**
A: Not very. Neighbouring forecasts share most of their days, so 154 forecasts are worth about
5 independent 30-day periods, from one simulated city. The weekly result held up in our
pre-planned check; the 30-day-total gap against "same days last year" is too uncertain to call.

## Where every number comes from

All keys are in `metrics.json`. Dollar values on the slide are rounded to the nearest $1,000.

On the slide:

| Slide value | Exact value | `metrics.json` key |
|---|---|---|
| $91,000 | 91253.15 | `methods.same_days_last_year.mae_pooled` |
| $122,000 (bar and takeaway 1) | 122318.35 | `methods.model.mae_pooled` |
| $158,000 | 158484.89 | `methods.mean_of_prior_years.mae_pooled` |
| $255,000 (bar and takeaway 1) | 254539.89 | `methods.zero.mae_pooled` |
| 52% smaller | 0.519 | `model_versus.zero.skill_pooled` |
| about $31,000 less a week | 31065.20 | `model_versus.same_days_last_year.mae_diff_pooled` |
| "held up in our pre-planned check" | "baseline better"; 90% interval 9341.03 to 47861.63 | `model_versus.same_days_last_year.verdict_pooled`, `.mae_diff_pooled_90pct` |
| 80% (range) | 0.8 | `interval_coverage.nominal` |
| 69.6% | 0.696 | `interval_coverage.overall` |
| 154 forecast dates | 154 | `origins.count` |
| July to December 2025 | 2025-07-01 to 2025-12-01 | `origins.first`, `origins.last` |
| trained on data up to July 1, 2025 | 2025-07-01 | `model.training_cutoff_last_outcome_day` |
| "never saw" | true; first scored day 2025-07-02 | `leakage.training_cutoff_before_first_target`, `origins.first_target_day` |
| 3 prior years | same days 364, 728 and 1,092 days back | `pre_declared_plan` (baselines entry) |
| Simulated data | true | `simulated_history` |

In the notes and answers only:

| Notes value | Exact value | `metrics.json` key |
|---|---|---|
| about $229,000 (30-day total, model) | 229492.89 | `methods.model.mae_30_day_total` |
| about $185,000 (30-day total, same days last year) | 184773.91 | `methods.same_days_last_year.mae_30_day_total` |
| 30-day gap "too uncertain to call" | "not distinguishable (baseline lower)" | `model_versus.same_days_last_year.verdict_30_day_total` |
| about $500,000 (November 8 to 14) | 500370.75 | `demo.groups[1].abs_error.model` (2025-11-08 to 2025-11-14) |
| about 5 independent 30-day periods | 5.1 | `origins.independent_30_day_windows_approx` |
| about $112,000 (model with the added feature, development) | 112218.17 | `data/models/cedar_hollow/model_record.json`, `development.results`, `ridge_calendar_tax_days_sdly`, alpha 1 |
| about $103,000 (chosen model, development) | 102868.86 | `data/models/cedar_hollow/model_record.json`, `development.results`, `ridge_calendar_tax_days`, alpha 10 |

For reference, not used on the slide: the other 30-day-total MAEs are 181800.96
(`methods.mean_of_prior_years.mae_30_day_total`, verdict "baseline better") and 471749.41
(`methods.zero.mae_30_day_total`).

Wording note: "per forecast week" is the pooled MAE over all 770 origin-group pairs
(`origins.origin_group_pairs`). Each 30-day forecast has four 7-day groups plus a 2-day group
(days 29 to 30, `group_ends_days`), and that short group is included in the average.
