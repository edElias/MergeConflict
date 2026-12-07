#!/usr/bin/env python3
"""MER-69 (ML-06): Evaluate the frozen organization-wide ML model on the final scoring origins.

    .venv/bin/python ml/evaluate.py     # writes data/evaluation/cedar_hollow/ and docs/ml_model_evaluation.md

Scores the frozen model (ml/model.py, model.json as recorded; never retrained or changed here) and
three non-ML baselines on the 154 daily final origins 2025-07-01..2025-12-01, on exactly the same
origins, information (as_of(p, t) only) and targets (residual_net per horizon group):

    same_days_last_year   the group's days 364 days earlier (same weekdays)
    mean_of_prior_years   mean of the group's days 364, 728 and 1,092 days earlier (those available)
    zero                  no residual movement

Metrics (pre-declared before scoring; see the report): MAE per group and pooled (primary), bias,
RMSE, MAE of the cumulative movement at each group end (day 30 = the 30-day total), skill, and the
model's 80% interval coverage (and, added for forecast file 1.1, the coverage of the 80% range of
the cumulative residual and of the projected ending balance at each group end). Uncertainty: moving-block bootstrap over origins (blocks of 30
consecutive origins, 2,000 resamples, seed 69), 90% percentile intervals. Deterministic: rerunning
writes the same files. Accuracy belongs in technical documentation, not on the dashboard.

Public surface (tests import this module):

    baselines(p, origin) -> dict name -> list of 5 int (cents), from as_of(p, origin) only
    evaluate(p, m, origin_list=None) -> dict   (the metrics document; final origins by default)
    per_origin_rows(p, m, origin_list) -> list of dict (the per-origin CSV rows)
    render_report(results) -> str              (the Markdown report, every number from `results`)
"""

import csv
import datetime as dt
import hashlib
import io
import json
import platform
import re
import sys
from pathlib import Path

import numpy as np
import sklearn

sys.path.insert(0, str(Path(__file__).resolve().parent))
import combine  # noqa: E402
import model  # noqa: E402
import prepare  # noqa: E402

EVALUATION_VERSION = "1.0.0"
EVAL_DIR = prepare.ROOT / "data" / "evaluation" / "cedar_hollow"
METRICS_FILE = "metrics.json"
PER_ORIGIN_FILE = "per_origin.csv"
REPORT = prepare.ROOT / "docs" / "ml_model_evaluation.md"
TEMPLATE = Path(__file__).resolve().parent / "evaluation_report_template.md"
SEED = 69
BLOCK = 30
REPS = 2000
CI = (0.05, 0.95)
METHODS = ("model", "same_days_last_year", "mean_of_prior_years", "zero")
BASELINES = METHODS[1:]
GROUP_ENDS = (7, 14, 21, 28, 30)  # cumulative horizon (days) at the end of each group
NON_OVERLAPPING = [dt.date(2025, m, 1) for m in range(7, 13)]
DAY = dt.timedelta(1)

PLAN = [
    "Model: the frozen cedar-hollow-org-residual 1.0.0 as load_model() returns it (hash-checked), scored once "
    "on the final origins; not retrained, re-tuned, re-selected, and its features and interval offsets unchanged.",
    "Origins: all 154 daily final origins 2025-07-01..2025-12-01; targets residual_net per group (t+1..7, "
    "t+8..14, t+15..21, t+22..28, t+29..30), every group included, as on development.",
    "Baselines (non-ML, same origins, same targets, only history up to the origin): primary same days last year "
    "(364 days back); secondary mean of the same days 364, 728 and 1,092 days back; floor zero.",
    "Primary metric: MAE of residual net movement in dollars, per group and pooled over all origin-group pairs.",
    "Secondary: bias (mean of actual - predicted), RMSE, MAE of the cumulative movement at each group end "
    "(days 7, 14, 21, 28, 30; day 30 = the 30-day total), skill = 1 - MAE(model)/MAE(baseline), and the "
    "model's 80% interval coverage (by group, overall, below/above, and by month of the group's first day).",
    "Uncertainty: moving-block bootstrap over origins, blocks of 30 consecutive origins, 2,000 resamples, "
    "seed 69, model and baseline resampled together; 90% percentile intervals.",
    "Decision rule per comparison: model better if its MAE is lower and the 90% interval of MAE(model) - "
    "MAE(baseline) is entirely below zero; baseline better if entirely above zero; otherwise not "
    "distinguishable. Headline: pooled group MAE and 30-day-total MAE against same days last year; if they "
    "disagree the conclusion is mixed.",
    "Raw picture: the six non-overlapping origins on the 1st of each month, July to December 2025.",
    "Demonstration: origin 2025-10-31, per group, cumulative and 30-day total; one origin, no statistical weight.",
]


# ---------------------------------------------------------------- baselines and scoring

def baselines(p, origin):
    """The non-ML baselines in cents, from the history known at the origin (as_of) and nothing else."""
    known = prepare.as_of(p, origin)
    start = known["history"][0]["date"]
    unscheduled = {row["date"]: row["unscheduled_net"] for row in known["history"]}
    result = {name: [] for name in BASELINES}
    for first, last in prepare.horizon_groups(known["origin"]):
        days = [first + n * DAY for n in range((last - first).days + 1)]
        years = [sum(unscheduled[d - 364 * k * DAY] for d in days) for k in (1, 2, 3)
                 if first - 364 * k * DAY >= start]
        result["same_days_last_year"].append(years[0])
        result["mean_of_prior_years"].append(int(round(sum(years) / len(years))))
        result["zero"].append(0)
    return result


def _score(p, m, origin_list):
    """Actuals, every method's predictions and the model's interval, all (origins, 5) arrays of cents."""
    n = len(origin_list)
    actual = np.zeros((n, 5), dtype=np.int64)
    pred = {name: np.zeros((n, 5), dtype=np.int64) for name in METHODS}
    lower, upper = np.zeros((n, 5), dtype=np.int64), np.zeros((n, 5), dtype=np.int64)
    first_days, business = [], np.zeros((n, 5), dtype=np.int64)
    for i, origin in enumerate(origin_list):
        actual[i] = model.targets(p, origin)
        out = model.predict(m, p, origin)
        pred["model"][i] = [g["point"] for g in out]
        lower[i], upper[i] = [g["lower"] for g in out], [g["upper"] for g in out]
        for name, values in baselines(p, origin).items():
            pred[name][i] = values
        first_days.append([g["first_day"] for g in out])
        business[i] = [f["business_days"] for f in model.features(p, origin)]
    return actual, pred, lower, upper, first_days, business


def _bootstrap_samples(n, rng):
    """REPS moving-block resamples of n consecutive origins (blocks of BLOCK), as an (REPS, n) index array."""
    samples = []
    for _ in range(REPS):
        starts = rng.integers(0, n - BLOCK + 1, size=-(-n // BLOCK))
        samples.append(np.concatenate([np.arange(s, s + BLOCK) for s in starts])[:n])
    return np.array(samples)


def _ci(per_origin, samples):
    """90% interval of the mean of a per-origin statistic over the bootstrap resamples."""
    return [float(v) for v in np.quantile(per_origin[samples].mean(axis=1), CI)]


def _d(value):
    """Dollars from cents, as a string with two places (the model record's convention)."""
    return f"{float(value) / 100:.2f}"


def _verdict(diff, interval):
    if diff < 0 and interval[1] < 0:
        return "model better"
    if diff > 0 and interval[0] > 0:
        return "baseline better"
    return "not distinguishable (model lower)" if diff < 0 else "not distinguishable (baseline lower)"


def _method_metrics(err, samples):
    """err: (origins, 5) actual - predicted, cents."""
    cum = np.cumsum(err, axis=1)
    return {
        "mae_by_group": [_d(v) for v in np.abs(err).mean(axis=0)],
        "mae_by_group_90pct": [[_d(v) for v in _ci(np.abs(err[:, g]), samples)] for g in range(5)],
        "mae_pooled": _d(np.abs(err).mean()),
        "mae_pooled_90pct": [_d(v) for v in _ci(np.abs(err).mean(axis=1), samples)],
        "bias_by_group": [_d(v) for v in err.mean(axis=0)],
        "bias_pooled": _d(err.mean()),
        "rmse_by_group": [_d(v) for v in np.sqrt((err.astype(float) ** 2).mean(axis=0))],
        "rmse_pooled": _d(np.sqrt((err.astype(float) ** 2).mean())),
        "mae_cumulative": [_d(v) for v in np.abs(cum).mean(axis=0)],
        "mae_cumulative_90pct": [[_d(v) for v in _ci(np.abs(cum[:, k]), samples)] for k in range(5)],
        "bias_cumulative": [_d(v) for v in cum.mean(axis=0)],
        "mae_30_day_total": _d(np.abs(cum[:, 4]).mean()),
    }


def _versus(err_m, err_b, samples):
    """MAE(model) - MAE(baseline) with 90% intervals and the pre-declared verdict."""
    out = {}
    for key, a, b in (("group", np.abs(err_m), np.abs(err_b)),
                      ("cumulative", np.abs(np.cumsum(err_m, axis=1)), np.abs(np.cumsum(err_b, axis=1)))):
        diffs = [(a[:, g] - b[:, g]) for g in range(5)]
        out[f"mae_diff_by_{key}"] = [_d(v.mean()) for v in diffs]
        out[f"mae_diff_by_{key}_90pct"] = [[_d(x) for x in _ci(v, samples)] for v in diffs]
        out[f"verdict_by_{key}"] = [_verdict(v.mean(), _ci(v, samples)) for v in diffs]
        out[f"skill_by_{key}"] = [round(1 - a[:, g].mean() / b[:, g].mean(), 3) for g in range(5)]
    pooled = np.abs(err_m).mean(axis=1) - np.abs(err_b).mean(axis=1)
    out["mae_diff_pooled"] = _d(pooled.mean())
    out["mae_diff_pooled_90pct"] = [_d(x) for x in _ci(pooled, samples)]
    out["verdict_pooled"] = _verdict(pooled.mean(), _ci(pooled, samples))
    out["skill_pooled"] = round(1 - np.abs(err_m).mean() / np.abs(err_b).mean(), 3)
    for k in ("mae_diff", "verdict", "skill"):  # the 30-day total is the cumulative movement at day 30
        out[f"{k}_30_day_total"] = out[f"{k}_by_cumulative"][4]
    out["mae_diff_30_day_total_90pct"] = out["mae_diff_by_cumulative_90pct"][4]
    return out


def _coverage(actual, lower, upper, first_days, samples):
    inside = (lower <= actual) & (actual <= upper)
    months = {}
    for i, row in enumerate(first_days):
        for g, day in enumerate(row):
            months.setdefault(f"{day:%Y-%m}", []).append(bool(inside[i, g]))
    return {
        "nominal": model.NOMINAL_COVERAGE,
        "by_group": [round(float(v), 3) for v in inside.mean(axis=0)],
        "overall": round(float(inside.mean()), 3),
        "overall_90pct": [round(v, 3) for v in _ci(inside.mean(axis=1).astype(float), samples)],
        "below_lower": round(float((actual < lower).mean()), 3),
        "above_upper": round(float((actual > upper).mean()), 3),
        "by_month_of_group_start": {k: {"groups": len(v), "coverage": round(sum(v) / len(v), 3)}
                                    for k, v in sorted(months.items())},
    }


def _cumulative_range_coverage(p, m, origin_list, actual, samples):
    """Added for MER-65 (forecast file 1.1) after the final period was seen; measurement only, nothing was
    adjusted. How often the 80% cumulative range held at each group end: for the cumulative residual (what
    the offsets in cumulative_interval.json were calibrated on), and for the actual closing cash against the
    combined forecast's ending_balance_with_ml range (which gives known items no uncertainty)."""
    n = len(origin_list)
    res_lo, res_hi, cash, cash_lo, cash_hi = (np.zeros((n, 5), dtype=np.int64) for _ in range(5))
    for i, origin in enumerate(origin_list):
        for g, w in enumerate(combine.combine(p, m, origin)["weeks"]):
            res_lo[i, g] = w["ending_balance_with_ml_lower"] - w["ending_balance_known_only"]
            res_hi[i, g] = w["ending_balance_with_ml_upper"] - w["ending_balance_known_only"]
            cash_lo[i, g], cash_hi[i, g] = w["ending_balance_with_ml_lower"], w["ending_balance_with_ml_upper"]
            cash[i, g] = p.daily[(w["last_day"] - p.coverage_start).days]["closing_cash"]

    def held(value, lower, upper):
        inside = (lower <= value) & (value <= upper)
        return {"by_group_end": [round(float(v), 3) for v in inside.mean(axis=0)],
                "by_group_end_90pct": [[round(v, 3) for v in _ci(inside[:, k].astype(float), samples)] for k in range(5)],
                "below_lower": [round(float(v), 3) for v in (value < lower).mean(axis=0)],
                "above_upper": [round(float(v), 3) for v in (value > upper).mean(axis=0)]}

    return {"note": ("Added for forecast file 1.1 after the final period was seen; measurement only, the range was "
                     "not adjusted."),
            "nominal": m.cumulative["nominal_coverage"], "offsets_cents": m.cumulative["offsets_cents"],
            "development_in_sample": m.cumulative["coverage_on_development_in_sample"]["by_group"],
            "cumulative_residual": held(np.cumsum(actual, axis=1), res_lo, res_hi),
            "ending_balance": held(cash, cash_lo, cash_hi)}


def _closest(errors):
    """Name(s) of the method(s) with the smallest absolute error; ties joined with ' = '."""
    best = min(abs(e) for e in errors.values())
    return " = ".join(name for name, e in errors.items() if abs(e) == best)


def _non_overlapping(p, m, origin_list, actual, pred, lower, upper):
    rows = []
    for origin in NON_OVERLAPPING:
        i = origin_list.index(origin)
        first, last = prepare.horizon_groups(origin)[0][0], prepare.horizon_groups(origin)[-1][1]
        group_mae = {k: float(np.abs(actual[i] - pred[k][i]).mean()) for k in METHODS}
        total_err = {k: int((actual[i] - pred[k][i]).sum()) for k in METHODS}
        rows.append({
            "origin": str(origin), "targets": [str(first), str(last)],
            "actual_30_day_total": _d(actual[i].sum()),
            "group_mae": {k: _d(v) for k, v in group_mae.items()},
            "total_prediction": {k: _d(pred[k][i].sum()) for k in METHODS},
            "total_error": {k: _d(v) for k, v in total_err.items()},
            "model_groups_inside_interval": int(((lower[i] <= actual[i]) & (actual[i] <= upper[i])).sum()),
            "closest_on_groups": _closest(group_mae),
            "closest_on_30_day_total": _closest(total_err),
        })
    return rows


def _demo(p, m):
    origin = prepare.DEMO_ORIGIN
    out = model.predict(m, p, origin)
    actual = model.targets(p, origin)
    base = baselines(p, origin)
    saved = json.loads((model.MODEL_DIR / f"ml_forecast_{origin}.json").read_text(encoding="utf-8"))
    matches = [g["predicted_residual_net"] for g in saved["groups"]] == [model._money(g["point"]) for g in out] \
        and [(g["lower"], g["upper"]) for g in saved["groups"]] == [(model._money(g["lower"]), model._money(g["upper"]))
                                                                  for g in out]
    preds = {"model": [g["point"] for g in out], **base}
    groups, cumulative = [], []
    for g, r in enumerate(out):
        err = {k: actual[g] - preds[k][g] for k in METHODS}
        groups.append({
            "group": g + 1, "first_day": str(r["first_day"]), "last_day": str(r["last_day"]), "days": r["days"],
            "actual": _d(actual[g]), "prediction": {k: _d(preds[k][g]) for k in METHODS},
            "model_lower": _d(r["lower"]), "model_upper": _d(r["upper"]),
            "inside_interval": r["lower"] <= actual[g] <= r["upper"],
            "abs_error": {k: _d(abs(v)) for k, v in err.items()}, "closest": _closest(err)})
        cum_err = {k: sum(actual[:g + 1]) - sum(preds[k][:g + 1]) for k in METHODS}
        cumulative.append({
            "through": str(r["last_day"]), "days": GROUP_ENDS[g], "actual": _d(sum(actual[:g + 1])),
            "prediction": {k: _d(sum(preds[k][:g + 1])) for k in METHODS},
            "abs_error": {k: _d(abs(v)) for k, v in cum_err.items()}, "closest": _closest(cum_err)})
    return {"origin": str(origin), "forecast_file_matches_frozen_model": matches, "groups": groups,
            "cumulative": cumulative, "groups_inside_interval": sum(g["inside_interval"] for g in groups),
            "note": "One origin: an illustration, not statistical evidence."}


def _tax_window_diagnostic(p, m):
    """Post-hoc (added after seeing the final results; not part of the pre-declared plan, changes nothing):
    for the three months with large tax-day coefficients, the business days on the 10th-12th, the frozen
    model's contribution from its 10th-12th features (coefficient x count), and the Local tax receipts
    actually posted on those days."""
    coef = dict(zip(m.artifact["feature_names"], m.artifact["coefficients"]))
    rows = []
    for year in range(p.coverage_start.year, p.coverage_end.year + 1):
        for month in (5, 11, 12):
            days = [dt.date(year, month, d) for d in (10, 11, 12)]
            count = sum(map(model._business_day, days))
            per_day = coef["bd_dom_10_12"] + coef[f"bd_month_{month:02d}_dom_10_12"]
            posted = sum(r["signed"] for r in p.ledger.values()
                         if r["date"] in days and r["category"] == "Local tax receipts")
            rows.append({"month": f"{year}-{month:02d}", "business_days_10_12": count,
                         "model_contribution": f"{per_day * count:.2f}", "local_tax_posted_10_12": _d(posted),
                         "contribution_minus_posted": f"{per_day * count - posted / 100:.2f}"})
    return {"note": ("Post-hoc diagnostic, added after the final results were seen; not part of the pre-declared "
                     "plan and not used to change anything."),
            "model_per_business_day": {f"{mm:02d}": f"{coef['bd_dom_10_12'] + coef[f'bd_month_{mm:02d}_dom_10_12']:.2f}"
                                       for mm in (5, 11, 12)},
            "rows": rows}


POST_HOC_CANDIDATE = "ridge_calendar_tax_days_sdly"


def _post_hoc_candidate(p, m, origin_list, actual, err, first_days, samples):
    """Post hoc (added after the final results of 1.0.0 were seen; not a clean holdout; changes nothing):
    POST_HOC_CANDIDATE at its development-best alpha, refit on the frozen model's fit origins (those with
    a full prior year) and scored on the final origins like the frozen model, with an 80% interval made
    the same way (its out-of-sample development errors). The frozen model and its record are not changed."""
    dev = m.record["development"]
    rows = [r for r in dev["results"] if r["name"] == POST_HOC_CANDIDATE]
    best = min(rows, key=lambda r: float(r["mae_overall"]))
    names = model.FEATURE_SETS[best["features"]]
    cache = model._cache(p, model.origins("fit"))
    X, y, _, _ = model._examples(cache, model.origins("train"), names, model.TRAIN_CUTOFF)
    Xd, yd, gd, _ = model._examples(cache, model.origins("development"), names, model.FIT_CUTOFF)
    bd, _, _, _ = model._examples(cache, model.origins("development"), ["business_days"], model.FIT_CUTOFF)
    pred_dev = model._fit("ridge", best["hyperparameters"], X, y).predict(Xd)
    recomputed = model._metrics(pred_dev, yd, gd)
    if any(recomputed[k] != best[k] for k in recomputed):
        raise ValueError(f"{POST_HOC_CANDIDATE}: development metrics do not reproduce the model record")
    offsets = model._interval_offsets(yd - pred_dev, np.array([model._cell(g, b) for g, b in zip(gd, bd[:, 0])]))
    Xf, yf, _, used = model._examples(cache, model.origins("fit"), names, model.FIT_CUTOFF)
    coef = model._fit("ridge", best["hyperparameters"], Xf, yf).coef_
    n = len(origin_list)
    pred, lower, upper = (np.zeros((n, 5), dtype=np.int64) for _ in range(3))
    for i, origin in enumerate(origin_list):
        for g, f in enumerate(model.features(p, origin)):
            pred[i, g] = int(round(sum(c * f[k] for c, k in zip(coef, names)) * 100))
            low, high = offsets[model._cell(g, f["business_days"])]
            lower[i, g], upper[i, g] = pred[i, g] + low, pred[i, g] + high
    err_c = actual - pred
    selected = next(r for r in dev["results"] if r["name"] == dev["selected"]["name"]
                    and r["hyperparameters"] == dev["selected"]["hyperparameters"])
    return {
        "note": ("Post hoc: added after the final evaluation of version 1.0.0 was seen; not a clean holdout. "
                 "Selection used development origins only (SELECTION_RULE unchanged); these final-period "
                 "scores were not used for any choice. In the versus blocks, 'model' means this candidate."),
        "candidate": POST_HOC_CANDIDATE, "features": best["features"], "feature_names": names,
        "hyperparameters": best["hyperparameters"],
        "selected_on_development": dev["selected"]["name"] == POST_HOC_CANDIDATE,
        "development": {"candidate_by_alpha": rows, "selected": selected},
        "fit": {"origins": len(used), "first_origin": str(used[0]), "last_origin": str(used[-1]),
                "cutoff_last_outcome_day": str(model.FIT_CUTOFF), "frozen_model_origins": m.record["training"]["origins"]},
        "interval_offsets_cents": offsets,
        "methods": _method_metrics(err_c, samples),
        "versus": {"frozen_model": _versus(err_c, err["model"], samples),
                   "same_days_last_year": _versus(err_c, err["same_days_last_year"], samples)},
        "interval_coverage": _coverage(actual, lower, upper, first_days, samples),
    }


def _development_quoted(record):
    dev = record["development"]
    sel = dev["selected"]
    keep = [r for r in dev["results"] if r["kind"] != "candidate"
            or (r["name"] == sel["name"] and r["hyperparameters"] == sel["hyperparameters"])]
    return {"source": "data/models/cedar_hollow/model_record.json (quoted, not recomputed)",
            "origins": dev["origins"], "selected": sel, "results": keep,
            "selected_versus_references": dev["selected_versus_references"],
            "interval_coverage": {k: dev["interval"][k] for k in ("coverage_on_development_in_sample",
                                                                 "coverage_split_halves")},
            "post_hoc_note": dev["selection_rule"]}


def _artifact_sha256():
    return hashlib.sha256((model.MODEL_DIR / model.ARTIFACT).read_bytes()).hexdigest()


def evaluate(p, m, origin_list=None):
    """The metrics document. origin_list defaults to the 154 final origins (the tests also pass others)."""
    if not p.conforms:
        raise ValueError("the prepared dataset does not conform; refusing to evaluate")
    origin_list = list(origin_list or model.origins("final"))
    sha_before = _artifact_sha256()
    actual, pred, lower, upper, first_days, business = _score(p, m, origin_list)
    n = len(origin_list)
    samples = _bootstrap_samples(n, np.random.default_rng(SEED))
    err = {k: actual - pred[k] for k in METHODS}
    first_target = prepare.horizon_groups(origin_list[0])[0][0]
    results = {
        "evaluation": "MER-69 (ML-06) initial comparison: frozen ML model vs non-ML baselines",
        "evaluation_version": EVALUATION_VERSION,
        "simulated_history": True,
        "pre_declared_plan": PLAN,
        "model": {"model_id": m.record["model_id"], "model_version": m.version,
                  "algorithm": m.record["algorithm"]["name"],
                  "hyperparameters": m.record["algorithm"]["hyperparameters"],
                  "artifact_sha256_record": m.record["artifact"]["sha256"],
                  "artifact_sha256_before": sha_before, "artifact_sha256_after": _artifact_sha256(),
                  "training_cutoff_last_outcome_day": m.record["training"]["cutoff_last_outcome_day"]},
        "dataset": {"dataset_version": p.identity["dataset_version"], "manifest_sha256": p.identity["manifest_sha256"],
                    "preparation_version": prepare.PREPARATION_VERSION},
        "libraries": {"python": platform.python_version(), "numpy": np.__version__, "scikit-learn": sklearn.__version__},
        "origins": {"first": str(origin_list[0]), "last": str(origin_list[-1]), "count": n,
                    "first_target_day": str(first_target),
                    "last_target_day": str(prepare.horizon_groups(origin_list[-1])[-1][1]),
                    "origin_group_pairs": n * 5,
                    "independent_30_day_windows_approx": round(n / prepare.HORIZON_DAYS, 1),
                    "independent_7_day_windows_approx": (prepare.horizon_groups(origin_list[-1])[-1][1]
                                                         - first_target).days // 7},
        "leakage": {
            "training_cutoff_before_first_target": dt.date.fromisoformat(
                m.record["training"]["cutoff_last_outcome_day"]) < first_target,
            "artifact_unchanged": sha_before == _artifact_sha256() == m.record["artifact"]["sha256"],
            "baselines_use": "prepare.as_of(p, origin)['history'] only (daily unscheduled_net on or before the origin)",
            "model_uses": "calendar facts about the target days only (model.features from as_of(p, origin))"},
        "bootstrap": {"method": "moving-block bootstrap over origins", "block_origins": BLOCK, "resamples": REPS,
                      "seed": SEED, "interval": "90% percentile"},
        "units": "US dollars, two decimals; error = actual - predicted (positive = more cash than predicted)",
        "group_ends_days": list(GROUP_ENDS),
        "methods": {k: _method_metrics(err[k], samples) for k in METHODS},
        "model_versus": {b: _versus(err["model"], err[b], samples) for b in BASELINES},
        "interval_coverage": _coverage(actual, lower, upper, first_days, samples),
        "business_days_in_group_5": {str(k): int((business[:, 4] == k).sum()) for k in (0, 1, 2)},
        "cumulative_range_coverage": _cumulative_range_coverage(p, m, origin_list, actual, samples),
    }
    if origin_list == model.origins("final"):
        results["non_overlapping_origins"] = _non_overlapping(p, m, origin_list, actual, pred, lower, upper)
        results["demo"] = _demo(p, m)
        results["development"] = _development_quoted(m.record)
        results["post_hoc_tax_window"] = _tax_window_diagnostic(p, m)
        results["post_hoc_sdly_candidate"] = _post_hoc_candidate(p, m, origin_list, actual, err, first_days, samples)
    return results


def per_origin_rows(p, m, origin_list):
    rows = []
    for origin in origin_list:
        out, base, actual = model.predict(m, p, origin), baselines(p, origin), model.targets(p, origin)
        for g, r in enumerate(out):
            rows.append({"origin": str(origin), "group": r["group"], "first_day": str(r["first_day"]),
                         "last_day": str(r["last_day"]), "days": r["days"], "actual": model._money(actual[g]),
                         "model": model._money(r["point"]), "model_lower": model._money(r["lower"]),
                         "model_upper": model._money(r["upper"]),
                         "inside_interval": int(r["lower"] <= actual[g] <= r["upper"]),
                         **{k: model._money(base[k][g]) for k in BASELINES}})
    return rows


# ---------------------------------------------------------------- report

LABEL = {"model": "ML model", "same_days_last_year": "Same days last year",
         "mean_of_prior_years": "Mean of prior years", "zero": "Zero"}
GROUP_LABEL = ["t+1..7", "t+8..14", "t+15..21", "t+22..28", "t+29..30"]


def _usd(value, sign=False):
    """'$102,869' from a dollar string; sign=True gives '+$1,234' / '−$1,234'."""
    v = round(float(value))
    text = f"${abs(v):,}"
    if sign:
        return ("+" if v > 0 else "−" if v < 0 else "±") + text
    return ("−" if v < 0 else "") + text


def _pct(value):
    return f"{float(value) * 100:.1f}%".replace("-", "−")


def _table(header, rows):
    lines = ["| " + " | ".join(header) + " |", "|" + "---|" * len(header)]
    return "\n".join(lines + ["| " + " | ".join(str(c) for c in row) + " |" for row in rows])


def _tables(r):
    t, meth, vs = {}, r["methods"], r["model_versus"]
    ci = lambda pair: f"{_usd(pair[0])} to {_usd(pair[1])}"  # noqa: E731
    sci = lambda pair: f"{_usd(pair[0], True)} to {_usd(pair[1], True)}"  # noqa: E731
    t["final_mae"] = _table(
        ["Method"] + GROUP_LABEL + ["Pooled (90% CI)", "RMSE pooled", "Bias pooled"],
        [[LABEL[k]] + [_usd(v) for v in meth[k]["mae_by_group"]]
         + [f"{_usd(meth[k]['mae_pooled'])} ({ci(meth[k]['mae_pooled_90pct'])})", _usd(meth[k]["rmse_pooled"]),
            _usd(meth[k]["bias_pooled"], True)] for k in METHODS])
    t["final_cumulative"] = _table(
        ["Method"] + [f"Day {d}" for d in GROUP_ENDS[:4]] + ["Day 30 = 30-day total (90% CI)", "Bias day 30"],
        [[LABEL[k]] + [_usd(v) for v in meth[k]["mae_cumulative"][:4]]
         + [f"{_usd(meth[k]['mae_cumulative'][4])} ({ci(meth[k]['mae_cumulative_90pct'][4])})",
            _usd(meth[k]["bias_cumulative"][4], True)] for k in METHODS])
    rows = []
    for b in BASELINES:
        v = vs[b]
        rows.append([f"vs {LABEL[b].lower()}", "Pooled groups", _usd(v["mae_diff_pooled"], True),
                     sci(v["mae_diff_pooled_90pct"]), _pct(v["skill_pooled"]), v["verdict_pooled"]])
        for g in range(5):
            rows.append(["", f"Group {GROUP_LABEL[g]}", _usd(v["mae_diff_by_group"][g], True),
                         sci(v["mae_diff_by_group_90pct"][g]), _pct(v["skill_by_group"][g]), v["verdict_by_group"][g]])
        for k in range(4):
            rows.append(["", f"Cumulative day {GROUP_ENDS[k]}", _usd(v["mae_diff_by_cumulative"][k], True),
                         sci(v["mae_diff_by_cumulative_90pct"][k]), _pct(v["skill_by_cumulative"][k]),
                         v["verdict_by_cumulative"][k]])
        rows.append(["", "**30-day total**", _usd(v["mae_diff_30_day_total"], True),
                     sci(v["mae_diff_30_day_total_90pct"]), _pct(v["skill_30_day_total"]),
                     f"**{v['verdict_30_day_total']}**"])
    t["final_versus"] = _table(["Comparison", "Quantity", "MAE(model) − MAE(baseline)", "90% bootstrap CI",
                                "Skill", "Verdict (pre-declared rule)"], rows)
    cov = r["interval_coverage"]
    t["coverage_by_group"] = _table(["", *GROUP_LABEL, "Overall (90% CI)", "Below lower", "Above upper"],
                                    [["Coverage"] + [_pct(v) for v in cov["by_group"]]
                                     + [f"{_pct(cov['overall'])} ({_pct(cov['overall_90pct'][0])} to "
                                        f"{_pct(cov['overall_90pct'][1])})", _pct(cov["below_lower"]),
                                        _pct(cov["above_upper"])]])
    t["coverage_by_month"] = _table(["Month of group start", "Groups", "Coverage"],
                                    [[k, v["groups"], _pct(v["coverage"])]
                                     for k, v in cov["by_month_of_group_start"].items()])
    cr = r["cumulative_range_coverage"]
    t["cumulative_range"] = _table(
        ["80% range held", *[f"Day {d}" for d in GROUP_ENDS[:4]], "Day 30 (90% CI)", "Below lower, day 30",
         "Above upper, day 30"],
        [["Development, cumulative residual (in sample, by construction)"] + [_pct(v) for v in cr["development_in_sample"]]
         + ["", ""]]
        + [[label] + [_pct(v) for v in x["by_group_end"][:4]]
           + [f"{_pct(x['by_group_end'][4])} ({_pct(x['by_group_end_90pct'][4][0])} to "
              f"{_pct(x['by_group_end_90pct'][4][1])})", _pct(x["below_lower"][4]), _pct(x["above_upper"][4])]
           for label, x in (("Final, cumulative residual", cr["cumulative_residual"]),
                            ("Final, actual ending cash (the forecast file's range)", cr["ending_balance"]))])
    t["non_overlapping"] = _table(
        ["Origin", "Targets", "Actual 30-day"] + [f"{LABEL[k]}: group MAE / total error" for k in METHODS]
        + ["Model groups in interval", "Closest (groups)", "Closest (30-day total)"],
        [[o["origin"], f"{o['targets'][0]} to {o['targets'][1]}", _usd(o["actual_30_day_total"])]
         + [f"{_usd(o['group_mae'][k])} / {_usd(o['total_error'][k], True)}" for k in METHODS]
         + [f"{o['model_groups_inside_interval']} of 5", LABEL.get(o["closest_on_groups"], o["closest_on_groups"]),
            LABEL.get(o["closest_on_30_day_total"], o["closest_on_30_day_total"])]
         for o in r["non_overlapping_origins"]])
    demo = r["demo"]
    t["demo_groups"] = _table(
        ["Group", "Actual", "ML model [80% interval]", "In interval", "Same days last year", "Mean of prior years",
         "Zero", "Closest"],
        [[f"{g['first_day']} to {g['last_day']}", _usd(g["actual"]),
          f"{_usd(g['prediction']['model'])} [{_usd(g['model_lower'])} to {_usd(g['model_upper'])}]",
          "yes" if g["inside_interval"] else "**no**"]
         + [_usd(g["prediction"][k]) for k in BASELINES]
         + [" = ".join(LABEL[x] for x in g["closest"].split(" = "))] for g in demo["groups"]])
    t["demo_cumulative"] = _table(
        ["Through", "Actual", "ML model (abs error)", "Same days last year (abs error)",
         "Mean of prior years (abs error)", "Zero (abs error)", "Closest"],
        [[f"{c['through']} (day {c['days']})", _usd(c["actual"])]
         + [f"{_usd(c['prediction'][k])} ({_usd(c['abs_error'][k])})" for k in METHODS]
         + [" = ".join(LABEL[x] for x in c["closest"].split(" = "))] for c in demo["cumulative"]])
    t["tax_window"] = _table(
        ["Month", "Business days on the 10th-12th", "Model's 10th-12th contribution", "Local tax receipts posted 10th-12th"],
        [[x["month"], x["business_days_10_12"], _usd(x["model_contribution"]), _usd(x["local_tax_posted_10_12"])]
         for x in r["post_hoc_tax_window"]["rows"]])
    dev = {x["name"]: x for x in r["development"]["results"]}
    order =["same_days_last_year", "mean_of_prior_years", "zero", r["development"]["selected"]["name"]]
    t["development"] = _table(
        ["Method"] + GROUP_LABEL + ["Overall", "RMSE", "30-day total"],
        [[LABEL.get(k, f"ML model ({k}, alpha 10)")] + [_usd(v) for v in dev[k]["mae_by_group"]]
         + [_usd(dev[k]["mae_overall"]), _usd(dev[k]["rmse_overall"]), _usd(dev[k]["mae_30_day_total"])]
         for k in order])
    ph = r["post_hoc_sdly_candidate"]
    t["post_hoc_sdly_development"] = _table(
        ["Method", "Alpha", "Training origins"] + GROUP_LABEL + ["Overall", "30-day total"],
        [[name, f"{x['hyperparameters']['alpha']:g}", x["training_origins"]] + [_usd(v) for v in x["mae_by_group"]]
         + [_usd(x["mae_overall"]), _usd(x["mae_30_day_total"])]
         for name, x in [(f"{x['name']} (post hoc)", x) for x in ph["development"]["candidate_by_alpha"]]
         + [(f"{ph['development']['selected']['name']} (selected, 1.0.0)", ph["development"]["selected"])]])
    cand_cov = ph["interval_coverage"]
    t["post_hoc_sdly_final"] = _table(
        ["Method", "Pooled weekly MAE (90% CI)", "30-day total MAE (90% CI)", "Bias pooled", "80% interval coverage (90% CI)"],
        [[name, f"{_usd(x['mae_pooled'])} ({ci(x['mae_pooled_90pct'])})",
          f"{_usd(x['mae_30_day_total'])} ({ci(x['mae_cumulative_90pct'][4])})", _usd(x["bias_pooled"], True), c]
         for name, x, c in (
             (f"{ph['candidate']}, alpha {ph['hyperparameters']['alpha']:g} (post hoc)", ph["methods"],
              f"{_pct(cand_cov['overall'])} ({_pct(cand_cov['overall_90pct'][0])} to {_pct(cand_cov['overall_90pct'][1])})"),
             (f"ML model {r['model']['model_version']} (frozen)", meth["model"],
              f"{_pct(cov['overall'])} ({_pct(cov['overall_90pct'][0])} to {_pct(cov['overall_90pct'][1])})"),
             (LABEL["same_days_last_year"], meth["same_days_last_year"], "no interval"))])
    return t


def _values(r):
    """Every scalar the report's prose quotes, by name."""
    meth, vs, cov, demo = r["methods"], r["model_versus"], r["interval_coverage"], r["demo"]
    v = {"n_origins": r["origins"]["count"], "n_pairs": r["origins"]["origin_group_pairs"],
         "first_origin": r["origins"]["first"], "last_origin": r["origins"]["last"],
         "first_target": r["origins"]["first_target_day"], "last_target": r["origins"]["last_target_day"],
         "windows_30": r["origins"]["independent_30_day_windows_approx"],
         "windows_7": r["origins"]["independent_7_day_windows_approx"],
         "sha": r["model"]["artifact_sha256_record"], "cutoff": r["model"]["training_cutoff_last_outcome_day"],
         "seed": r["bootstrap"]["seed"], "reps": f"{r['bootstrap']['resamples']:,}", "block": r["bootstrap"]["block_origins"],
         "cov_overall": _pct(cov["overall"]), "cov_lo": _pct(cov["overall_90pct"][0]),
         "cov_hi": _pct(cov["overall_90pct"][1]), "cov_below": _pct(cov["below_lower"]),
         "cov_above": _pct(cov["above_upper"]), "g5_bd0": r["business_days_in_group_5"]["0"],
         "demo_inside": demo["groups_inside_interval"],
         "demo_file_ok": "matches" if demo["forecast_file_matches_frozen_model"] else "DOES NOT match"}
    for k in METHODS:
        s = k if k == "model" else {"same_days_last_year": "sdly", "mean_of_prior_years": "mpy", "zero": "zero"}[k]
        v[f"{s}_pooled"] = _usd(meth[k]["mae_pooled"])
        v[f"{s}_total"] = _usd(meth[k]["mae_30_day_total"])
        v[f"{s}_bias_total"] = _usd(meth[k]["bias_cumulative"][4], True)
        v[f"{s}_bias_pooled"] = _usd(meth[k]["bias_pooled"], True)
    for b, s in (("same_days_last_year", "sdly"), ("mean_of_prior_years", "mpy")):
        x = vs[b]
        v[f"vs_{s}_pooled_diff"] = _usd(x["mae_diff_pooled"], True)
        v[f"vs_{s}_pooled_ci"] = f"{_usd(x['mae_diff_pooled_90pct'][0], True)} to {_usd(x['mae_diff_pooled_90pct'][1], True)}"
        v[f"vs_{s}_pooled_skill"] = _pct(x["skill_pooled"])
        v[f"vs_{s}_pooled_verdict"] = x["verdict_pooled"]
        v[f"vs_{s}_total_diff"] = _usd(x["mae_diff_30_day_total"], True)
        v[f"vs_{s}_total_ci"] = (f"{_usd(x['mae_diff_30_day_total_90pct'][0], True)} to "
                                 f"{_usd(x['mae_diff_30_day_total_90pct'][1], True)}")
        v[f"vs_{s}_total_skill"] = _pct(x["skill_30_day_total"])
        v[f"vs_{s}_total_verdict"] = x["verdict_30_day_total"]
        v[f"vs_{s}_groups_better"] = sum(y == "model better" for y in x["verdict_by_group"])
        v[f"vs_{s}_groups_worse"] = sum(y == "baseline better" for y in x["verdict_by_group"])
        v[f"vs_{s}_cum_verdicts"] = "; ".join(f"day {d}: {y}" for d, y in zip(GROUP_ENDS, x["verdict_by_cumulative"]))
    dev = {x["name"]: x for x in r["development"]["results"]}
    sel = r["development"]["selected"]["name"]
    v.update({"dev_model_overall": _usd(dev[sel]["mae_overall"]), "dev_model_total": _usd(dev[sel]["mae_30_day_total"]),
              "dev_sdly_overall": _usd(dev["same_days_last_year"]["mae_overall"]),
              "dev_sdly_total": _usd(dev["same_days_last_year"]["mae_30_day_total"]),
              "dev_mpy_overall": _usd(dev["mean_of_prior_years"]["mae_overall"]),
              "dev_mpy_total": _usd(dev["mean_of_prior_years"]["mae_30_day_total"]),
              "dev_zero_overall": _usd(dev["zero"]["mae_overall"]),
              "dev_origins": r["development"]["origins"]["count"],
              "dev_windows": r["development"]["origins"]["independent_30_day_windows_approx"],
              "plan": "\n".join(f"- {line}" for line in r["pre_declared_plan"])})
    for b, s in (("same_days_last_year", "sdly"), ("mean_of_prior_years", "mpy")):
        x = r["development"]["selected_versus_references"][b]
        v[f"dev_vs_{s}_pooled_skill"] = _pct(x["skill_mae_overall"])
        v[f"dev_vs_{s}_pooled_ci"] = (f"{_usd(x['mae_overall_minus_reference_90pct'][0], True)} to "
                                      f"{_usd(x['mae_overall_minus_reference_90pct'][1], True)}")
        v[f"dev_vs_{s}_total_ci"] = (f"{_usd(x['mae_30_day_total_minus_reference_90pct'][0], True)} to "
                                     f"{_usd(x['mae_30_day_total_minus_reference_90pct'][1], True)}")
    split = r["development"]["interval_coverage"]["coverage_split_halves"]
    v["dev_cov_split"] = (f"{_pct(split['first_half_calibrates_second']['overall'])} and "
                          f"{_pct(split['second_half_calibrates_first']['overall'])}")
    cr = r["cumulative_range_coverage"]
    cash, res = cr["ending_balance"], cr["cumulative_residual"]
    v.update({"cr_cash_30": _pct(cash["by_group_end"][4]), "cr_cash_30_lo": _pct(cash["by_group_end_90pct"][4][0]),
              "cr_cash_30_hi": _pct(cash["by_group_end_90pct"][4][1]), "cr_res_30": _pct(res["by_group_end"][4]),
              "cr_res_30_lo": _pct(res["by_group_end_90pct"][4][0]), "cr_res_30_hi": _pct(res["by_group_end_90pct"][4][1]),
              "cr_cash_min_weeks_1_3": _pct(min(cash["by_group_end"][:3])),
              "cr_cash_max_weeks_1_3": _pct(max(cash["by_group_end"][:3]))})
    no = r["non_overlapping_origins"]
    v["no_model_closest_groups"] = sum(o["closest_on_groups"] == "model" for o in no)
    v["no_model_closest_total"] = sum(o["closest_on_30_day_total"] == "model" for o in no)
    v["no_count"] = len(no)
    total = demo["cumulative"][4]
    v.update({"demo_actual_total": _usd(total["actual"]), "demo_model_total": _usd(total["prediction"]["model"]),
              "demo_sdly_total": _usd(total["prediction"]["same_days_last_year"]),
              "demo_mpy_total": _usd(total["prediction"]["mean_of_prior_years"]),
              "demo_model_total_err": _usd(total["abs_error"]["model"]),
              "demo_sdly_total_err": _usd(total["abs_error"]["same_days_last_year"]),
              "demo_mpy_total_err": _usd(total["abs_error"]["mean_of_prior_years"]),
              "demo_total_closest": " = ".join(LABEL[x] for x in total["closest"].split(" = ")),
              "demo_groups_model_closest": sum(g["closest"] == "model" for g in demo["groups"])})
    g2 = demo["groups"][1]
    v.update({"demo_g2_first": g2["first_day"], "demo_g2_last": g2["last_day"], "demo_g2_actual": _usd(g2["actual"]),
              "demo_g2_model": _usd(g2["prediction"]["model"]), "demo_g2_lower": _usd(g2["model_lower"]),
              "demo_g2_sdly": _usd(g2["prediction"]["same_days_last_year"]),
              "demo_g2_model_err": _usd(g2["abs_error"]["model"])})
    tax = r["post_hoc_tax_window"]
    v.update({f"tax_per_day_{k}": _usd(x) for k, x in tax["model_per_business_day"].items()})
    for key in ("model_contribution", "local_tax_posted_10_12"):
        values = [float(x[key]) for x in tax["rows"]]
        v[f"tax_{key}_min"], v[f"tax_{key}_max"] = _usd(min(values)), _usd(max(values))
    by_month = {x["month"]: x for x in tax["rows"]}
    v["tax_2025_11_excess"] = _usd(by_month["2025-11"]["contribution_minus_posted"], True)
    v["tax_2025_12_excess"] = _usd(by_month["2025-12"]["contribution_minus_posted"], True)
    for k, x in cov["by_month_of_group_start"].items():
        v[f"cov_{k.replace('-', '_')}"] = _pct(x["coverage"])
    ph = r["post_hoc_sdly_candidate"]
    v.update({"ph_candidate": ph["candidate"], "ph_alpha": f"{ph['hyperparameters']['alpha']:g}",
              "ph_selected": "was" if ph["selected_on_development"] else "was not",
              "ph_train_origins": ph["development"]["candidate_by_alpha"][0]["training_origins"],
              "ph_sel_train_origins": ph["development"]["selected"]["training_origins"],
              "ph_fit_origins": ph["fit"]["origins"], "ph_fit_first": ph["fit"]["first_origin"],
              "ph_frozen_fit_origins": ph["fit"]["frozen_model_origins"],
              "ph_dev_overall": _usd(min(float(x["mae_overall"]) for x in ph["development"]["candidate_by_alpha"])),
              "ph_sel_dev_overall": _usd(ph["development"]["selected"]["mae_overall"]),
              "ph_pooled": _usd(ph["methods"]["mae_pooled"]), "ph_total": _usd(ph["methods"]["mae_30_day_total"]),
              "ph_cov": _pct(ph["interval_coverage"]["overall"])})
    for b, s in (("frozen_model", "model"), ("same_days_last_year", "sdly")):
        x = ph["versus"][b]
        v[f"ph_vs_{s}_pooled"] = (f"{_usd(x['mae_diff_pooled'], True)} (90% interval {_usd(x['mae_diff_pooled_90pct'][0], True)} "
                                  f"to {_usd(x['mae_diff_pooled_90pct'][1], True)})")
        v[f"ph_vs_{s}_total"] = (f"{_usd(x['mae_diff_30_day_total'], True)} (90% interval "
                                 f"{_usd(x['mae_diff_30_day_total_90pct'][0], True)} to "
                                 f"{_usd(x['mae_diff_30_day_total_90pct'][1], True)})")
    return v


def render_report(results, template=TEMPLATE):
    """Fill {{name}} placeholders in the template from `results` only; an unknown name is an error."""
    fill = {**_values(results), **{f"table:{k}": v for k, v in _tables(results).items()}}
    text = Path(template).read_text(encoding="utf-8")
    return re.sub(r"\{\{([a-z0-9_:]+)\}\}", lambda mt: str(fill[mt.group(1)]), text)


# ---------------------------------------------------------------- outputs

def _csv(rows):
    buf = io.StringIO()
    w = csv.DictWriter(buf, fieldnames=list(rows[0]), lineterminator="\n")
    w.writeheader()
    w.writerows(rows)
    return buf.getvalue()


def write_outputs(p, m, out_dir=EVAL_DIR, report=REPORT):
    results = evaluate(p, m)
    out_dir, report = Path(out_dir), Path(report)
    out_dir.mkdir(parents=True, exist_ok=True)
    report.parent.mkdir(parents=True, exist_ok=True)
    (out_dir / METRICS_FILE).write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")
    (out_dir / PER_ORIGIN_FILE).write_text(_csv(per_origin_rows(p, m, model.origins("final"))), encoding="utf-8")
    report.write_text(render_report(results), encoding="utf-8")
    return results


def main(argv):
    p = prepare.prepare()
    m = model.load_model()
    if len(argv) > 1 and argv[1] == "--metrics-only":  # print the metrics document; write nothing
        print(json.dumps(evaluate(p, m), indent=2))
        return 0
    r = write_outputs(p, m)
    for k in METHODS:
        x = r["methods"][k]
        print(f"{LABEL[k]:22s} MAE pooled {float(x['mae_pooled']):>10,.0f}  30-day total "
              f"{float(x['mae_30_day_total']):>10,.0f}")
    print(f"Interval coverage {r['interval_coverage']['overall']:.3f}; wrote {EVAL_DIR} and {REPORT}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
