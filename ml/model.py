#!/usr/bin/env python3
"""MER-64 (ML-02): Organization-wide ML prediction of unscheduled (residual) cash movement.

    .venv/bin/python ml/model.py train               # select on development origins, refit once, freeze, save
    .venv/bin/python ml/model.py predict             # demo forecast from 2025-10-31 -> data/models/cedar_hollow/
    .venv/bin/python ml/model.py predict YYYY-MM-DD OUT.json

The model predicts, for a forecast origin t (end of local day t), the organization-wide residual
net movement in each of the five horizon groups t+1..t+7, t+8..t+14, t+15..t+21, t+22..t+28 and
t+29..t+30: posted net movement minus settlements of planning records already known at t
(prepare.outcomes()["residual_net"], ADR-004). Known planning records are added by MER-65, not here.
See data/models/cedar_hollow/README.md for the algorithm, protocol, results and limitations.

Public surface (MER-65, MER-66 and MER-69 import this module; the rest is private):

    load_model(folder=MODEL_DIR) -> Model
        The frozen model, its record and its cumulative interval. Raises ModelError if the
        artifact's SHA-256 does not match the record, or the cumulative interval file is missing
        or was made for another artifact.
    predict(model, p, origin) -> list of 5 dict
        Per group: group (1..5), first_day, last_day, days, point, lower, upper, cumulative_lower,
        cumulative_upper. Money is integer cents, positive = organization cash increases.
        [lower, upper] is the central interval with model.record["interval"]["nominal_coverage"]
        (0.80) for the group; [cumulative_lower, cumulative_upper] is the same kind of interval for
        the sum of the points of groups 1..group (cumulative_interval.json). Uses only
        as_of(p, origin).
    origins(period) -> list of datetime.date
        Every calendar day (daily spacing) of a period: "train" (outcomes within 2022-2023),
        "development", "fit" (the frozen model's training origins) or "final".
    features(p, origin) -> list of 5 dict
        Every candidate feature for each group (name -> number; history features are None when
        the history is too short). Computed from as_of(p, origin) and calendar facts only.
    targets(p, origin) -> list of 5 int
        residual_net in cents per group (a thin wrapper over prepare.outcomes).
    forecast_document(model, p, origin, generated_at) -> dict
        The self-describing JSON document written by `predict`.

    Constants: MODEL_VERSION, MODEL_DIR, PERIODS, FEATURE_SETS.

Money is integer cents in predictions and decimal dollar strings with two places in forecast
files. Model coefficients are floating-point parameters (dollars per unit of the feature).
"""

import datetime as dt
import hashlib
import json
import platform
import sys
from dataclasses import dataclass
from pathlib import Path

import numpy as np
import sklearn
from sklearn.ensemble import HistGradientBoostingRegressor
from sklearn.linear_model import Ridge

sys.path.insert(0, str(Path(__file__).resolve().parent))
import prepare  # noqa: E402

MODEL_VERSION = "1.0.0"
MODEL_ID = "cedar-hollow-org-residual"
MODEL_DIR = prepare.ROOT / "data" / "models" / "cedar_hollow"
ARTIFACT = "model.json"
RECORD = "model_record.json"
CUMULATIVE = "cumulative_interval.json"  # MER-65 (forecast file 1.1); written by train, model.json unchanged
SEED = 64
NOMINAL_COVERAGE = 0.80
QUANTILES = (0.10, 0.90)
DAY = dt.timedelta(1)

TRAIN_CUTOFF = prepare.TRAIN_OUTCOMES_END                              # candidates: outcomes <= 2023-12-31
FIT_CUTOFF = prepare.DEV_ORIGIN_END + dt.timedelta(prepare.HORIZON_DAYS)  # frozen model: outcomes <= 2025-07-01
_H = dt.timedelta(prepare.HORIZON_DAYS)
PERIODS = {
    "train": (prepare.TRAIN_OUTCOMES_START, TRAIN_CUTOFF - _H),
    "development": (prepare.DEV_ORIGIN_START, prepare.DEV_ORIGIN_END),
    "fit": (prepare.TRAIN_OUTCOMES_START, FIT_CUTOFF - _H),
    "final": (prepare.FINAL_ORIGIN_START, prepare.FINAL_ORIGIN_END),
}


class ModelError(Exception):
    """The saved model is missing, does not match its record, or cannot be saved."""


def origins(period):
    first, last = PERIODS[period]
    return [first + dt.timedelta(n) for n in range((last - first).days + 1)]


def targets(p, origin):
    return [g["residual_net"] for g in prepare.outcomes(p, origin)]


# ---------------------------------------------------------------- calendar facts

def _holidays(year):
    """The four holidays the city observes (Saturday -> Friday, Sunday -> Monday)."""
    days = set()
    for fixed in (dt.date(year, 1, 1), dt.date(year, 7, 4), dt.date(year, 12, 25)):
        days.add(fixed - DAY if fixed.weekday() == 5 else fixed + DAY if fixed.weekday() == 6 else fixed)
    nov1 = dt.date(year, 11, 1)
    days.add(nov1 + dt.timedelta((3 - nov1.weekday()) % 7 + 21))  # Thanksgiving
    return days


_HOLIDAYS = set().union(*(_holidays(y) for y in range(2000, 2101)))


def _business_day(d):
    return d.weekday() < 5 and d not in _HOLIDAYS


WEEKDAYS = ("mon", "tue", "wed", "thu", "fri")
# Day-of-month bins, chosen from 2022-2023 history only (tax distributions land on the 10th-12th).
DOM_BINS = ((1, 3), (4, 7), (8, 9), (10, 12), (13, 15), (16, 20), (21, 25), (26, 31))


def _dom_bin(d):
    first, last = next(b for b in DOM_BINS if b[0] <= d.day <= b[1])
    return f"{first:02d}_{last:02d}"


def _day_features(d):
    """Indicators for one target day; every one is zero on a non-business day."""
    if not _business_day(d):
        return {}
    cycle = ((d.toordinal() - 1) // 7) % 2  # fixed two-week cycle (0001-01-01 is a Monday)
    before, after = d - DAY, d + DAY
    while not _business_day(before):
        before -= DAY
    while not _business_day(after):
        after += DAY
    f = {"business_days": 1, f"bd_{WEEKDAYS[d.weekday()]}_c{cycle}": 1, f"bd_dom_{_dom_bin(d)}": 1,
         f"bd_month_{d.month:02d}": 1, f"bd_month_{d.month:02d}_dom_{_dom_bin(d)}": 1}
    if before.month != d.month:
        f["bd_first_of_month"] = 1
    if after.month != d.month:
        f["bd_last_of_month"] = 1
    return f


CALENDAR = ([f"bd_{w}_c{c}" for w in WEEKDAYS for c in (0, 1)]
            + [f"bd_dom_{a:02d}_{b:02d}" for a, b in DOM_BINS]
            + [f"bd_month_{m:02d}" for m in range(1, 13)] + ["bd_first_of_month", "bd_last_of_month"])
MONTH_DOM = [f"bd_month_{m:02d}_dom_{a:02d}_{b:02d}" for m in range(1, 13) for a, b in DOM_BINS]
TAX_DAYS = [f"bd_month_{m:02d}_dom_10_12" for m in range(1, 13)]  # month x the 10th-12th only
HISTORY = ["hist_same_days_last_year", "hist_trailing_364_level"]
FEATURE_SETS = {
    "calendar": CALENDAR,
    "calendar_tax_days": CALENDAR + TAX_DAYS,
    "calendar_month_dom": CALENDAR + MONTH_DOM,
    "calendar_history": CALENDAR + HISTORY,
    "calendar_history_days": CALENDAR + HISTORY + ["calendar_days"],
    "calendar_tax_days_history": CALENDAR + TAX_DAYS + ["hist_same_days_last_year"],
}


# ---------------------------------------------------------------- features

def features(p, origin):
    return _features_from(prepare.as_of(p, origin))


def _features_from(known):
    """Every feature for the five groups, from the as_of view alone (plus the calendar)."""
    origin, history = known["origin"], known["history"]
    start = history[0]["date"]
    unscheduled = {row["date"]: row["unscheduled_net"] for row in history}  # cents, days <= origin
    full_year = origin - dt.timedelta(363) >= start
    if full_year:
        last_364 = [origin - dt.timedelta(n) for n in range(364)]
        rate = sum(unscheduled[d] for d in last_364) / sum(map(_business_day, last_364))  # cents per business day
    result = []
    for first, last in prepare.horizon_groups(origin):
        days = [first + dt.timedelta(n) for n in range((last - first).days + 1)]
        f = dict.fromkeys(CALENDAR + MONTH_DOM + ["business_days"], 0)
        for d in days:
            for name, value in _day_features(d).items():
                f[name] += value
        f["calendar_days"] = len(days)
        years = [sum(unscheduled[d - dt.timedelta(364 * k)] for d in days) / 100
                 for k in (1, 2, 3) if first - dt.timedelta(364 * k) >= start]  # 364 = 52 weeks: same weekdays
        f["hist_same_days_last_year"] = years[0] if full_year else None
        f["hist_trailing_364_level"] = rate * f["business_days"] / 100 if full_year else None
        f["hist_mean_prior_years"] = sum(years) / len(years) if years else None
        result.append(f)
    return result


# ---------------------------------------------------------------- candidates and references

CANDIDATES = [
    {"name": "ridge_calendar", "algorithm": "ridge", "features": "calendar",
     "grid": [{"alpha": a} for a in (1.0, 10.0, 100.0)]},
    {"name": "ridge_calendar_tax_days", "algorithm": "ridge", "features": "calendar_tax_days",
     "grid": [{"alpha": a} for a in (1.0, 10.0, 100.0)]},
    {"name": "ridge_calendar_month_dom", "algorithm": "ridge", "features": "calendar_month_dom",
     "grid": [{"alpha": a} for a in (1.0, 10.0, 100.0)]},
    {"name": "ridge_calendar_history", "algorithm": "ridge", "features": "calendar_history",
     "grid": [{"alpha": a} for a in (1.0, 10.0, 100.0)]},
    {"name": "hgb_calendar_history", "algorithm": "hist_gradient_boosting", "features": "calendar_history_days",
     "grid": [{"learning_rate": 0.05, "max_iter": n, "max_depth": 3} for n in (200, 500)]},
    {"name": "ridge_calendar_tax_days_sdly", "algorithm": "ridge", "features": "calendar_tax_days_history",
     "grid": [{"alpha": a} for a in (1.0, 10.0, 100.0)]},
]
REFERENCES = {  # non-ML: a feature used as the prediction
    "same_days_last_year": "hist_same_days_last_year",
    "mean_of_prior_years": "hist_mean_prior_years",
    "zero": None,
}
SELECTION_RULE = ("Within each candidate, the hyperparameters with the lowest overall development MAE. Across "
                  "candidates, the linear (ridge) candidate with the lowest overall development MAE, unless a "
                  "non-linear candidate's MAE is more than 10% lower and the 90% block-bootstrap interval of the "
                  "MAE difference is entirely below zero. The rule and the candidate ridge_calendar_tax_days were "
                  "added after a first look at development results (the full month x day-of-month grid split payroll "
                  "Fridays across cells and drifted as their dates moved); no data after 2025-07-01 was used.")
POST_HOC_CANDIDATES = {
    "ridge_calendar_tax_days_sdly": ("Added after the final evaluation of version 1.0.0 was seen (one pre-specified "
                                     "candidate: the selected features plus same days last year, same alpha grid); "
                                     "compared on development origins only under the unchanged SELECTION_RULE. Its "
                                     "final-period scores in the evaluation are post hoc, not a clean holdout."),
}


def _examples(cache, origin_list, names, cutoff):
    """Feature matrix, targets (dollars), group index and origin for each usable (origin, group).
    Origins whose history is too short for `names` are skipped; an outcome past `cutoff` is an error."""
    X, y, group, used = [], [], [], []
    for origin in origin_list:
        if origin + _H > cutoff:
            raise ValueError(f"origin {origin}: outcomes run to {origin + _H}, past the cutoff {cutoff}")
        feats, outs = cache[origin]
        if any(feats[0][n] is None for n in names):
            continue
        used.append(origin)
        for g, (f, t) in enumerate(zip(feats, outs)):
            X.append([f[n] for n in names])
            y.append(t / 100)
            group.append(g)
    return np.array(X, dtype=float), np.array(y), np.array(group), used


def _fit(algorithm, params, X, y):
    if algorithm == "ridge":
        return Ridge(alpha=params["alpha"], fit_intercept=False, solver="cholesky").fit(X, y)
    return HistGradientBoostingRegressor(**params, random_state=SEED).fit(X, y)


def _metrics(pred, y, group):
    err = y - pred
    total = np.array([err[i:i + 5].sum() for i in range(0, len(err), 5)])
    return {"mae_by_group": [_dollars(np.mean(np.abs(err[group == g]))) for g in range(5)],
            "mae_overall": _dollars(np.mean(np.abs(err))), "rmse_overall": _dollars(np.sqrt(np.mean(err ** 2))),
            "mae_30_day_total": _dollars(np.mean(np.abs(total)))}


def _bootstrap_mae_difference(err_a, err_b, n_origins, rng, total=False, block=30, reps=2000):
    """90% moving-block bootstrap interval of MAE(a) - MAE(b) over origins (blocks of 30 consecutive
    origins, so overlapping 30-day windows stay together); per group, or of the 30-day total."""
    a, b = (np.abs(e.reshape(n_origins, 5).sum(axis=1)) if total else np.abs(e).reshape(n_origins, 5).mean(axis=1)
            for e in (err_a, err_b))
    diffs = []
    for _ in range(reps):
        starts = rng.integers(0, n_origins - block + 1, size=-(-n_origins // block))
        idx = np.concatenate([np.arange(s, s + block) for s in starts])[:n_origins]
        diffs.append(a[idx].mean() - b[idx].mean())
    return [_dollars(v) for v in np.quantile(diffs, [0.05, 0.95])]


def _cell(group, business_days):
    """Interval cell: groups 1-4 (always 4-5 business days) by group; the 2-day group 5 also by its
    number of business days (0, 1 or 2), which changes its scale."""
    return str(group + 1) if group < 4 else f"5_bd{int(business_days)}"


def _interval_offsets(err, cells):
    return {c: [int(round(q * 100)) for q in np.quantile(err[cells == c], QUANTILES)] for c in sorted(set(cells))}


def _coverage(err, group, cells, offsets):
    inside = np.array([offsets[c][0] <= e * 100 <= offsets[c][1] for e, c in zip(err, cells)])
    return {"by_group": [round(float(inside[group == g].mean()), 3) for g in range(5)],
            "overall": round(float(inside.mean()), 3)}


def _dollars(value):
    return f"{float(value):.2f}"


def _money(cents):
    """Integer cents as a decimal dollar string with two places, e.g. -1234.05."""
    return f"{'-' if cents < 0 else ''}{abs(cents) // 100}.{abs(cents) % 100:02d}"


def _date(value):
    return value if isinstance(value, dt.date) else dt.date.fromisoformat(value)


# ---------------------------------------------------------------- training

def _development(cache):
    """Fit every candidate on the training origins, score it and the references on the development
    origins, select, and derive the interval from the selected candidate's development errors."""
    train, dev = origins("train"), origins("development")
    bd_dev, _, g_dev, _ = _examples(cache, dev, ["business_days"], FIT_CUTOFF)
    cells = np.array([_cell(g, bd) for g, bd in zip(g_dev, bd_dev[:, 0])])
    n_dev = len(dev)
    results, errors = [], {}
    for name, column in REFERENCES.items():
        X, y, g, used = _examples(cache, dev, [column] if column else [], FIT_CUTOFF)
        assert len(used) == n_dev
        pred = X[:, 0] if column else np.zeros(len(y))
        errors[name] = y - pred
        results.append({"name": name, "kind": "reference (non-ML)", **_metrics(pred, y, g)})
    best = {}
    for cand in CANDIDATES:
        names = FEATURE_SETS[cand["features"]]
        X, y, _, used = _examples(cache, train, names, TRAIN_CUTOFF)
        Xd, yd, gd, used_dev = _examples(cache, dev, names, FIT_CUTOFF)
        assert len(used_dev) == n_dev
        for params in cand["grid"]:
            pred = _fit(cand["algorithm"], params, X, y).predict(Xd)
            row = {"name": cand["name"], "kind": "candidate", "algorithm": cand["algorithm"],
                   "features": cand["features"], "hyperparameters": params, "training_origins": len(used),
                   "training_origin_range": [str(used[0]), str(used[-1])], **_metrics(pred, yd, gd)}
            results.append(row)
            if cand["name"] not in best or float(row["mae_overall"]) < float(best[cand["name"]][0]["mae_overall"]):
                best[cand["name"]] = (row, yd - pred)
    rng = np.random.default_rng(SEED)
    linear = min((v for v in best.values() if v[0]["algorithm"] == "ridge"), key=lambda v: float(v[0]["mae_overall"]))
    overall = min(best.values(), key=lambda v: float(v[0]["mae_overall"]))
    chosen, heavier = linear, None
    if overall is not linear:
        heavier = {"name": overall[0]["name"], "mae_overall": overall[0]["mae_overall"],
                   "mae_minus_best_linear_90pct": _bootstrap_mae_difference(overall[1], linear[1], n_dev, rng)}
        if (float(overall[0]["mae_overall"]) < 0.9 * float(linear[0]["mae_overall"])
                and float(heavier["mae_minus_best_linear_90pct"][1]) < 0):
            chosen = overall
    row, err = chosen
    offsets = _interval_offsets(err, cells)
    ends = (g_dev + 1).astype(str)  # cumulative cell: the group end, groups 1..g summed per origin
    cum_err = np.cumsum(err.reshape(n_dev, 5), axis=1).ravel()
    cum_offsets = _interval_offsets(cum_err, ends)
    half = n_dev // 2  # honest coverage check: calibrate on one half of development, test on the other
    rows_a = np.arange(len(err)) < half * 5
    coverage_split = {
        "first_half_calibrates_second": _coverage(err[~rows_a], g_dev[~rows_a], cells[~rows_a],
                                                  _interval_offsets(err[rows_a], cells[rows_a])),
        "second_half_calibrates_first": _coverage(err[rows_a], g_dev[rows_a], cells[rows_a],
                                                  _interval_offsets(err[~rows_a], cells[~rows_a])),
        "split_at_origin": str(dev[half]),
    }
    versus = {}
    for ref in ("same_days_last_year", "mean_of_prior_years"):
        r = next(x for x in results if x["name"] == ref)
        versus[ref] = {
            "skill_mae_overall": round(1 - float(row["mae_overall"]) / float(r["mae_overall"]), 3),
            "mae_overall_minus_reference_90pct": _bootstrap_mae_difference(err, errors[ref], n_dev, rng),
            "skill_mae_30_day_total": round(1 - float(row["mae_30_day_total"]) / float(r["mae_30_day_total"]), 3),
            "mae_30_day_total_minus_reference_90pct": _bootstrap_mae_difference(err, errors[ref], n_dev, rng, True)}
    return {
        "metric": ("MAE = mean absolute error of residual_net in dollars over development origins (daily, "
                   f"{n_dev}); by group, overall (all origin-group pairs), RMSE overall, and MAE of the 30-day "
                   "total (sum of the five groups)."),
        "origins": {"first": str(dev[0]), "last": str(dev[-1]), "count": n_dev,
                    "independent_30_day_windows_approx": n_dev // prepare.HORIZON_DAYS},
        "selection_rule": SELECTION_RULE, "post_hoc_candidates": POST_HOC_CANDIDATES,
        "results": results, "heavier_candidate_check": heavier,
        "selected": {"name": row["name"], "algorithm": row["algorithm"], "features": row["features"],
                     "hyperparameters": row["hyperparameters"]},
        "selected_versus_references": versus,
        "interval": {"offsets_cents": offsets, "coverage_on_development_in_sample": _coverage(err, g_dev, cells, offsets),
                     "coverage_split_halves": coverage_split},
        "cumulative_interval": {"offsets_cents": cum_offsets,  # train() writes this to CUMULATIVE, not the record
                                "coverage_on_development_in_sample": _coverage(cum_err, g_dev, ends, cum_offsets)},
    }


def _cache(p, origin_list):
    return {o: (features(p, o), targets(p, o)) for o in origin_list}


def train(p, out_dir=MODEL_DIR):
    """Select on development origins, refit the selection once on every origin whose outcomes end by
    2025-07-01, and write the artifact and its record. Deterministic."""
    if not p.conforms:
        raise ModelError("the prepared dataset does not conform; refusing to train")
    cache = _cache(p, origins("fit"))
    dev = _development(cache)
    cumulative = dev.pop("cumulative_interval")
    sel = dev["selected"]
    if sel["algorithm"] != "ridge":
        raise ModelError("the artifact format stores linear models only")
    names = FEATURE_SETS[sel["features"]]
    X, y, _, used = _examples(cache, origins("fit"), names, FIT_CUTOFF)
    fitted = _fit("ridge", sel["hyperparameters"], X, y)
    artifact = {
        "model_id": MODEL_ID, "model_version": MODEL_VERSION, "simulated_training_data": True,
        "algorithm": "ridge regression without intercept (prediction = sum of coefficient x feature)",
        "target": "residual_net per horizon group, dollars", "feature_names": names,
        "coefficients": [float(c) for c in fitted.coef_],
        "interval": {"nominal_coverage": NOMINAL_COVERAGE, "quantiles": list(QUANTILES),
                     "offsets_cents": dev["interval"]["offsets_cents"],
                     "cells": "groups 1-4 by group; group 5 by its business days: 5_bd0, 5_bd1, 5_bd2"},
    }
    out_dir = Path(out_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    artifact_bytes = (json.dumps(artifact, indent=2) + "\n").encode()
    (out_dir / ARTIFACT).write_bytes(artifact_bytes)
    record = {
        "model_id": MODEL_ID, "model_version": MODEL_VERSION,
        "artifact": {"file": ARTIFACT, "sha256": hashlib.sha256(artifact_bytes).hexdigest()},
        "simulated_training_data": True,
        "scope": "organization-wide (all six funds, internal transfers excluded); no per-fund predictions",
        "target": ("prepare.outcomes(p, t)[g]['residual_net']: posted net movement in horizon group g minus "
                   "settlements of planning records known at origin t (ADR-004); positive = cash increases"),
        "horizon_groups": "t+1..t+7, t+8..t+14, t+15..t+21, t+22..t+28, t+29..t+30",
        "algorithm": {"name": sel["name"], "library": "scikit-learn Ridge (solver cholesky, fit_intercept False)",
                      "hyperparameters": sel["hyperparameters"], "features": sel["features"],
                      "feature_names": names, "pooled_over_groups": True},
        "training": {"cutoff_last_outcome_day": str(FIT_CUTOFF), "origin_spacing": "daily (every calendar day)",
                     "origins": len(used), "first_origin": str(used[0]), "last_origin": str(used[-1]),
                     "examples": len(y), "refit": "once, after selection; frozen; no walk-forward retraining"},
        "dataset": {k: p.identity[k] for k in ("name", "scenario", "dataset_version", "generator_version", "seed",
                                               "simulated", "source_namespace", "manifest_sha256", "inputs")},
        "preparation_version": prepare.PREPARATION_VERSION,
        "libraries": {"python": platform.python_version(), "numpy": np.__version__,
                      "scikit-learn": sklearn.__version__},
        "seed": SEED,
        "interval": {"nominal_coverage": NOMINAL_COVERAGE, "quantiles": list(QUANTILES),
                     "method": ("point + empirical 10th/90th percentiles of the selected configuration's "
                                "out-of-sample development errors (fitted on training origins, scored on "
                                "development origins), per horizon group, and for the 2-day group 5 per number of "
                                "business days in it; no information after 2025-07-01")},
        "development": dev,
    }
    (out_dir / RECORD).write_text(json.dumps(record, indent=2) + "\n", encoding="utf-8")
    cumulative = {
        "model_id": MODEL_ID, "model_version": MODEL_VERSION, "model_artifact_sha256": record["artifact"]["sha256"],
        "nominal_coverage": NOMINAL_COVERAGE, "quantiles": list(QUANTILES),
        "method": ("cumulative point (sum of the group points through group g) + empirical 10th/90th percentiles of "
                   "the selected configuration's out-of-sample development errors of the cumulative residual through "
                   "group g (fitted on training origins, scored on development origins; actual minus predicted, "
                   "groups 1..g summed per origin), per group end; no information after 2025-07-01"),
        "cells": "group end g = days t+1 through the last day of group g (7, 14, 21, 28, 30); not split by business days",
        "development_origins": len(origins("development")),
        **cumulative,
    }
    (out_dir / CUMULATIVE).write_text(json.dumps(cumulative, indent=2) + "\n", encoding="utf-8")
    return record


# ---------------------------------------------------------------- the frozen model

@dataclass
class Model:
    record: dict
    artifact: dict
    cumulative: dict

    @property
    def version(self):
        return self.record["model_version"]


def load_model(folder=MODEL_DIR):
    folder = Path(folder)
    try:
        record = json.loads((folder / RECORD).read_text(encoding="utf-8"))
        data = (folder / record["artifact"]["file"]).read_bytes()
        cumulative = json.loads((folder / CUMULATIVE).read_text(encoding="utf-8"))
    except (OSError, KeyError, ValueError) as e:
        raise ModelError(f"cannot read the model in {folder}: {e}") from e
    if hashlib.sha256(data).hexdigest() != record["artifact"]["sha256"]:
        raise ModelError(f"{record['artifact']['file']} does not match the SHA-256 in {RECORD}")
    artifact = json.loads(data)
    if artifact["model_version"] != record["model_version"]:
        raise ModelError("artifact and record model versions differ")
    if (cumulative.get("model_artifact_sha256"), cumulative.get("model_version")) != (
            record["artifact"]["sha256"], record["model_version"]):
        raise ModelError(f"{CUMULATIVE} was not made for this {record['artifact']['file']}")
    return Model(record=record, artifact=artifact, cumulative=cumulative)


def predict(model, p, origin):
    origin = _date(origin)
    a = model.artifact
    result, cumulative = [], 0
    for g, ((first, last), f) in enumerate(zip(prepare.horizon_groups(origin), features(p, origin))):
        point = int(round(sum(c * f[n] for c, n in zip(a["coefficients"], a["feature_names"])) * 100))
        low, high = a["interval"]["offsets_cents"][_cell(g, f["business_days"])]
        cumulative += point
        cum_low, cum_high = model.cumulative["offsets_cents"][str(g + 1)]
        result.append({"group": g + 1, "first_day": first, "last_day": last, "days": (last - first).days + 1,
                       "point": point, "lower": point + low, "upper": point + high,
                       "cumulative_lower": cumulative + cum_low, "cumulative_upper": cumulative + cum_high})
    return result


def forecast_document(model, p, origin, generated_at):
    origin = _date(origin)
    return {
        "forecast": "Cedar Hollow organization-wide ML residual cash movement",
        "simulated_history": True,
        "reference_date": str(origin),
        "origin": "end of local day reference_date (America/Chicago); targets are days t+1 to t+30",
        "scope": "organization-wide, all six funds, internal transfers excluded; no per-fund predictions",
        "quantity": ("residual net cash movement per group: activity NOT already in planning records known at "
                     "the reference date. Add posted cash and known open planning records (MER-65) to get a "
                     "cash projection."),
        "units": "USD as decimal strings with exactly two places; positive = cash increases, negative = decreases",
        "interval": {"nominal_coverage": f"{model.artifact['interval']['nominal_coverage']:.2f}",
                     "meaning": "central interval: about 10% of outcomes expected below lower and 10% above upper",
                     "method": model.record["interval"]["method"]},
        "model_id": model.record["model_id"],
        "model_version": model.version,
        "model_artifact_sha256": model.record["artifact"]["sha256"],
        "dataset_version": p.identity["dataset_version"],
        "preparation_version": prepare.PREPARATION_VERSION,
        "generated_at": generated_at,
        "groups": [{"group": r["group"], "first_day": str(r["first_day"]), "last_day": str(r["last_day"]),
                    "days": r["days"], "predicted_residual_net": _money(r["point"]),
                    "lower": _money(r["lower"]), "upper": _money(r["upper"])}
                   for r in predict(model, p, origin)],
    }


def main(argv):
    if len(argv) < 2 or argv[1] not in ("train", "predict"):
        print(__doc__.split("\n\n")[1])
        return 2
    p = prepare.prepare()
    if argv[1] == "train":
        record = train(p)
        dev = record["development"]
        for r in dev["results"]:
            print(f"{r['name']:26s} {json.dumps(r.get('hyperparameters', '')):45s} MAE by group "
                  f"{' '.join(f'{float(v):>10,.0f}' for v in r['mae_by_group'])}  overall {float(r['mae_overall']):>10,.0f}")
        print(f"Selected {dev['selected']}; trained on {record['training']['origins']} origins through "
              f"{record['training']['last_origin']}; wrote {MODEL_DIR}")
        return 0
    origin = argv[2] if len(argv) > 2 else str(prepare.DEMO_ORIGIN)
    out = Path(argv[3]) if len(argv) > 3 else MODEL_DIR / f"ml_forecast_{origin}.json"
    now = dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z")
    doc = forecast_document(load_model(), p, origin, now)
    out.write_text(json.dumps(doc, indent=2) + "\n", encoding="utf-8")
    for g in doc["groups"]:
        print(f"{g['first_day']}..{g['last_day']} ({g['days']} d): {g['predicted_residual_net']:>14} "
              f"[{g['lower']}, {g['upper']}]")
    print(f"Wrote {out}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
