#!/usr/bin/env python3
"""MER-65 (ML-03): Combined 30-day cash forecast: posted cash + known planning records + ML residual.

    .venv/bin/python ml/combine.py                        # demo origin -> data/forecast/cedar_hollow/combined_forecast.json
    .venv/bin/python ml/combine.py YYYY-MM-DD OUT.json    # another origin, written to OUT.json
    .venv/bin/python ml/combine.py check [FILE]           # validate a forecast file against contract v1.1
    .venv/bin/python ml/combine.py backtest               # overdue-rule evidence on origins with outcomes <= 2025-07-01

ADR-004: projected cash = posted cash at t + known inflows - known outflows + ML-estimated residual.
For each of the five horizon groups ("weeks" in the file) t+1..t+7, t+8..t+14, t+15..t+21,
t+22..t+28, t+29..t+30, the known part is the planning records open at t whose effective date
falls in that week, at their scheduled amount, each counted once; the ML part is the frozen
model's residual prediction, which by construction excludes every record known at t. The 80%
range of the ending balance with ML adds the model's cumulative interval offsets (model.predict
cumulative_lower/upper) to it; known items carry no uncertainty in that range. See
data/forecast/cedar_hollow/README.md for the rules, the file format and the limitations.

Public surface (MER-66 and MER-79 read the file; this module is the only writer):

    combine(p, model, origin) -> dict
        origin, starting_cash, weeks, known_items, overdue_items. Money in integer cents.
        Read-only: uses prepare.as_of(p, origin) and model.predict(model, p, origin) only.
    forecast_document(model, p, origin, generated_at, scenario=None) -> dict
        The contract v1.1 document (money as decimal strings with two places).
    check_document(doc) -> list of str
        Every way `doc` breaks contract v1.1 (all eight rules, in integer cents); empty if valid.

    Constants: SCHEMA_VERSION, DOCUMENT, FORECAST_DIR, FORECAST_FILE, ELIGIBLE.
"""

import datetime as dt
import json
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import model as ml  # noqa: E402
import prepare  # noqa: E402

SCHEMA_VERSION = "1.1"
DOCUMENT = "civicfunds.combined_forecast"
FORECAST_DIR = prepare.ROOT / "data" / "forecast" / "cedar_hollow"
FORECAST_FILE = FORECAST_DIR / "combined_forecast.json"
DEMO_SCENARIO = "cedar-hollow-demo"
BACKTEST_SCENARIO = "cedar-hollow-backtest"

# Allow-list: the only planning records that count are open at the origin, and an open record's
# state as of the origin is Planned (commitment) or Expected (expected inflow). Completed,
# Received and Cancelled records are closed by then; any other state (Draft) is invalid in prepare.
ELIGIBLE = {"commitment": "Planned", "expected_inflow": "Expected"}
DAY = dt.timedelta(1)


def _date(value):
    return value if isinstance(value, dt.date) else dt.date.fromisoformat(value)


def _money(cents):
    return f"{'-' if cents < 0 else ''}{abs(cents) // 100}.{abs(cents) % 100:02d}"


# ---------------------------------------------------------------- combination

def combine(p, model, origin):
    origin = _date(origin)
    return _combine(prepare.as_of(p, origin), ml.predict(model, p, origin))


def _combine(known, predictions):
    """The combination from what was knowable at the origin (as_of) and the ML predictions."""
    origin = known["origin"]
    groups = prepare.horizon_groups(origin)
    items, overdue = [], []
    for r in known["open_planning"]:
        if r["kind"] not in ELIGIBLE:
            continue
        week = [n for n, (first, last) in enumerate(groups, 1) if first <= r["effective_date"] <= last]
        if week:
            items.append(dict(r, week=week[0]))
        elif r["effective_date"] <= origin:
            overdue.append(dict(r))
        # Effective after t+30: outside these 30 days.
    weeks, known_cash, ml_cash = [], known["posted_cash"], known["posted_cash"]
    for n, ((first, last), pred) in enumerate(zip(groups, predictions), 1):
        assert (pred["first_day"], pred["last_day"]) == (first, last)
        inflows = sum(r["scheduled_amount"] for r in items if r["week"] == n and r["kind"] == "expected_inflow")
        outflows = sum(r["scheduled_amount"] for r in items if r["week"] == n and r["kind"] == "commitment")
        known_cash += inflows - outflows
        ml_cash += inflows - outflows + pred["point"]
        weeks.append({"week": n, "first_day": first, "last_day": last, "days": (last - first).days + 1,
                      "known_inflows": inflows, "known_outflows": outflows, "ml_estimated_net": pred["point"],
                      "ml_estimated_net_lower": pred["lower"], "ml_estimated_net_upper": pred["upper"],
                      "ending_balance_known_only": known_cash, "ending_balance_with_ml": ml_cash,
                      # ml_cash = known_cash + cumulative ML point, so the range is known_cash + cumulative range
                      "ending_balance_with_ml_lower": known_cash + pred["cumulative_lower"],
                      "ending_balance_with_ml_upper": known_cash + pred["cumulative_upper"]})
    return {"origin": origin, "starting_cash": known["posted_cash"], "weeks": weeks,
            "known_items": items, "overdue_items": overdue}


def forecast_document(model, p, origin, generated_at, scenario=None):
    origin = _date(origin)
    c = combine(p, model, origin)
    weeks = c["weeks"]

    def item(r, week):
        out = {"planning_id": r["planning_id"], "kind": r["kind"], "fund_id": r["fund_id"], "name": r["name"],
               "amount": _money(r["scheduled_amount"]), "effective_date": str(r["effective_date"])}
        return dict(out, week=r["week"]) if week else out

    return {
        "schema_version": SCHEMA_VERSION,
        "document": DOCUMENT,
        "scenario": scenario or (DEMO_SCENARIO if origin == prepare.DEMO_ORIGIN else BACKTEST_SCENARIO),
        "simulated": p.identity["simulated"] is True,
        "reference_date": str(origin),
        "timezone": p.identity["timezone"],
        "horizon_days": prepare.HORIZON_DAYS,
        "generated_at": generated_at,
        "currency": p.identity["currency"],
        "dataset": {"source_namespace": p.identity["source_namespace"], "version": p.identity["dataset_version"],
                    "preparation_version": prepare.PREPARATION_VERSION},
        "model": {"id": model.record["model_id"], "version": model.version,
                  "artifact_sha256": model.record["artifact"]["sha256"],
                  "interval_nominal_coverage": f"{model.artifact['interval']['nominal_coverage']:.2f}"},
        "starting_cash": _money(c["starting_cash"]),
        "weeks": [{k: _money(v) if k.startswith(("known_", "ml_", "ending_")) else
                   str(v) if isinstance(v, dt.date) else v for k, v in w.items()} for w in weeks],
        "known_items": [item(r, True) for r in c["known_items"]],
        "overdue_items": [item(r, False) for r in c["overdue_items"]],
        "totals": {"known_inflows": _money(sum(w["known_inflows"] for w in weeks)),
                   "known_outflows": _money(sum(w["known_outflows"] for w in weeks)),
                   "ml_estimated_net": _money(sum(w["ml_estimated_net"] for w in weeks)),
                   "ending_balance_known_only": _money(weeks[-1]["ending_balance_known_only"]),
                   "ending_balance_with_ml": _money(weeks[-1]["ending_balance_with_ml"]),
                   "ending_balance_with_ml_lower": _money(weeks[-1]["ending_balance_with_ml_lower"]),
                   "ending_balance_with_ml_upper": _money(weeks[-1]["ending_balance_with_ml_upper"])},
    }


# ---------------------------------------------------------------- contract v1.1 self-check

TOP_KEYS = ["schema_version", "document", "scenario", "simulated", "reference_date", "timezone", "horizon_days",
            "generated_at", "currency", "dataset", "model", "starting_cash", "weeks", "known_items",
            "overdue_items", "totals"]
DATASET_KEYS = ["source_namespace", "version", "preparation_version"]
MODEL_KEYS = ["id", "version", "artifact_sha256", "interval_nominal_coverage"]
WEEK_KEYS = ["week", "first_day", "last_day", "days", "known_inflows", "known_outflows", "ml_estimated_net",
             "ml_estimated_net_lower", "ml_estimated_net_upper", "ending_balance_known_only", "ending_balance_with_ml",
             "ending_balance_with_ml_lower", "ending_balance_with_ml_upper"]
ITEM_KEYS = ["planning_id", "kind", "fund_id", "name", "amount", "effective_date", "week"]
OVERDUE_KEYS = ITEM_KEYS[:-1]
TOTAL_KEYS = ["known_inflows", "known_outflows", "ml_estimated_net", "ending_balance_known_only",
              "ending_balance_with_ml", "ending_balance_with_ml_lower", "ending_balance_with_ml_upper"]
MONEY = re.compile(r"-?[0-9]+\.[0-9]{2}")


class _Invalid(Exception):
    pass


def _cents(value, where):
    if not isinstance(value, str) or not MONEY.fullmatch(value) or value == "-0.00":
        raise _Invalid(f"{where}: money must be a string like -1234.05 (two decimals, no -0.00), got {value!r}")
    sign = -1 if value.startswith("-") else 1
    whole, frac = value.lstrip("-").split(".")
    return sign * (int(whole) * 100 + int(frac))


def _day(value, where):
    if not isinstance(value, str) or not re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}", value):
        raise _Invalid(f"{where}: date must be a YYYY-MM-DD string, got {value!r}")
    try:
        return dt.date.fromisoformat(value)
    except ValueError:
        raise _Invalid(f"{where}: {value!r} is not a real calendar date") from None


def _keys(obj, keys, where):
    if not isinstance(obj, dict) or list(obj) != keys:
        raise _Invalid(f"{where}: keys must be exactly {keys} in that order")


def _int(value):
    return isinstance(value, int) and not isinstance(value, bool)


def check_document(doc):
    try:
        return _check(doc)
    except _Invalid as e:
        return [str(e)]


def _check(doc):
    """Structural problems stop the check (raise); arithmetic problems are all collected."""
    problems = []
    _keys(doc, TOP_KEYS, "document")
    _keys(doc["dataset"], DATASET_KEYS, "dataset")
    _keys(doc["model"], MODEL_KEYS, "model")
    _keys(doc["totals"], TOTAL_KEYS, "totals")
    for name in ("weeks", "known_items", "overdue_items"):
        if not isinstance(doc[name], list):
            raise _Invalid(f"{name} must be an array")
    for n, w in enumerate(doc["weeks"]):
        _keys(w, WEEK_KEYS, f"weeks[{n}]")
    for name, keys in (("known_items", ITEM_KEYS), ("overdue_items", OVERDUE_KEYS)):
        for n, r in enumerate(doc[name]):
            _keys(r, keys, f"{name}[{n}]")
    for key in ("scenario", "timezone", "generated_at"):
        if not isinstance(doc[key], str):
            raise _Invalid(f"{key} must be a string")
    for key in ("source_namespace", "version", "preparation_version"):
        if not isinstance(doc["dataset"][key], str):
            raise _Invalid(f"dataset.{key} must be a string")
    for key in ("id", "version"):
        if not isinstance(doc["model"][key], str):
            raise _Invalid(f"model.{key} must be a string")
    if not re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z", doc["generated_at"]):
        problems.append("generated_at must be UTC YYYY-MM-DDTHH:MM:SSZ")
    # Rules 1-3.
    if doc["schema_version"] != SCHEMA_VERSION or doc["document"] != DOCUMENT:
        problems.append(f"rule 1: schema_version must be {SCHEMA_VERSION!r} and document {DOCUMENT!r}")
    if doc["simulated"] is not True and doc["simulated"] is not False:
        problems.append("rule 2: simulated must be a JSON boolean")
    if doc["scenario"] == "" or doc["currency"] != "USD":
        problems.append("rule 2: scenario must be non-empty and currency USD")
    if not _int(doc["horizon_days"]) or doc["horizon_days"] != 30:
        problems.append("rule 3: horizon_days must be the integer 30")
    origin = _day(doc["reference_date"], "reference_date")
    # Rule 8.
    if not isinstance(doc["model"]["artifact_sha256"], str) or not re.fullmatch(r"[0-9a-f]{64}",
                                                                                 doc["model"]["artifact_sha256"]):
        problems.append("rule 8: model.artifact_sha256 must be 64 lowercase hex characters")
    if not isinstance(doc["model"]["interval_nominal_coverage"], str) or not re.fullmatch(
            r"0\.[0-9]+", doc["model"]["interval_nominal_coverage"]):
        problems.append("rule 8: model.interval_nominal_coverage must be a decimal string such as 0.80")
    # Rule 4.
    weeks = doc["weeks"]
    if [w["week"] for w in weeks] != [1, 2, 3, 4, 5] or not all(_int(w["week"]) for w in weeks):
        raise _Invalid("rule 4: weeks must have exactly 5 entries with week 1..5 in order")
    expected_first = origin + DAY
    for w in weeks:
        first, last = _day(w["first_day"], f"week {w['week']}"), _day(w["last_day"], f"week {w['week']}")
        if first != expected_first or not _int(w["days"]) or w["days"] != (last - first).days + 1 \
                or w["days"] != (7 if w["week"] < 5 else 2):
            problems.append(f"rule 4: week {w['week']} days must follow on from the previous week (7, 7, 7, 7, 2)")
        expected_first = last + DAY
    if _day(weeks[4]["last_day"], "week 5") != origin + 30 * DAY:
        problems.append("rule 4: week 5 must end on reference_date + 30 days")
    # Rule 5.
    w_cents = [{k: _cents(w[k], f"week {w['week']} {k}") for k in WEEK_KEYS[4:]} for w in weeks]
    for w, c in zip(weeks, w_cents):
        if not c["ml_estimated_net_lower"] <= c["ml_estimated_net"] <= c["ml_estimated_net_upper"]:
            problems.append(f"rule 5: week {w['week']} ml_estimated_net must lie in its interval")
        if not c["ending_balance_with_ml_lower"] <= c["ending_balance_with_ml"] <= c["ending_balance_with_ml_upper"]:
            problems.append(f"rule 5: week {w['week']} ending_balance_with_ml must lie in its range")
    # Rule 6.
    ids = [r["planning_id"] for r in doc["known_items"] + doc["overdue_items"]]
    if not all(isinstance(i, str) and i for i in ids) or len(set(ids)) != len(ids):
        problems.append("rule 6: planning_id values must be unique across known_items and overdue_items")
    sums = {n: {"expected_inflow": 0, "commitment": 0} for n in range(1, 6)}
    for r in doc["known_items"]:
        where = f"known item {r['planning_id']}"
        amount, effective = _cents(r["amount"], where), _day(r["effective_date"], where)
        if r["kind"] not in ("commitment", "expected_inflow"):
            problems.append(f"rule 6: {where} kind must be commitment or expected_inflow")
            continue
        if amount < 0:
            problems.append(f"rule 6: {where} amount must be non-negative")
        if not _int(r["week"]) or r["week"] not in sums or not (
                _day(weeks[r["week"] - 1]["first_day"], where) <= effective <= _day(weeks[r["week"] - 1]["last_day"], where)):
            problems.append(f"rule 6: {where} effective_date must lie inside the week it names")
            continue
        sums[r["week"]][r["kind"]] += amount
    for r in doc["overdue_items"]:
        where = f"overdue item {r['planning_id']}"
        if _cents(r["amount"], where) < 0:
            problems.append(f"rule 6: {where} amount must be non-negative")
        if r["kind"] not in ("commitment", "expected_inflow"):
            problems.append(f"rule 6: {where} kind must be commitment or expected_inflow")
        if _day(r["effective_date"], where) > origin:
            problems.append(f"rule 6: {where} effective_date must be on or before reference_date")
    # Rule 7, in integer cents.
    known = with_ml = _cents(doc["starting_cash"], "starting_cash")
    for w, c in zip(weeks, w_cents):
        n = w["week"]
        if c["known_inflows"] != sums[n]["expected_inflow"] or c["known_outflows"] != sums[n]["commitment"]:
            problems.append(f"rule 7: week {n} known_inflows/known_outflows must equal the sums of its items")
        known += c["known_inflows"] - c["known_outflows"]
        with_ml += c["known_inflows"] - c["known_outflows"] + c["ml_estimated_net"]
        if c["ending_balance_known_only"] != known:
            problems.append(f"rule 7: week {n} ending_balance_known_only must be {_money(known)}")
        if c["ending_balance_with_ml"] != with_ml:
            problems.append(f"rule 7: week {n} ending_balance_with_ml must be {_money(with_ml)}")
    totals = {k: _cents(v, f"totals.{k}") for k, v in doc["totals"].items()}
    for k in ("known_inflows", "known_outflows", "ml_estimated_net"):
        if totals[k] != sum(c[k] for c in w_cents):
            problems.append(f"rule 7: totals.{k} must be the sum over the 5 weeks")
    for k in ("ending_balance_known_only", "ending_balance_with_ml", "ending_balance_with_ml_lower",
              "ending_balance_with_ml_upper"):
        if totals[k] != w_cents[4][k]:
            problems.append(f"rule 7: totals.{k} must equal week 5's")
    return problems


# ---------------------------------------------------------------- backtest of the overdue rule

def backtest(p, model, origin_list):
    """Mean absolute error (cents) of ending cash at each week end over `origin_list`, with overdue
    records left out (the rule) and with them added to week 1 (the alternative), on the origins that
    had any overdue record; plus how many of those records settled within the 30 days. Evaluation
    only: it reads outcomes after each origin."""
    rows, overdue_records, settled_in_window = [], 0, 0
    for origin in origin_list:
        c = combine(p, model, origin)
        if not c["overdue_items"]:
            continue
        shift = sum(r["signed_amount"] for r in c["overdue_items"])
        actual = [p.daily[(w["last_day"] - p.coverage_start).days]["closing_cash"] for w in c["weeks"]]
        rows.append([(w["ending_balance_known_only"], w["ending_balance_with_ml"], a) for w, a in zip(c["weeks"], actual)]
                    + [shift])
        for r in c["overdue_items"]:
            overdue_records += 1
            s = p.settlements.get(r["planning_id"])
            settled_in_window += bool(s and s["date"] <= origin + prepare.HORIZON_DAYS * DAY)
    result = {"origins": len(origin_list), "origins_with_overdue": len(rows), "overdue_records": overdue_records,
              "settled_within_30_days": settled_in_window}
    for label, part in (("known_only", 0), ("with_ml", 1)):
        for rule, use in (("excluded", 0), ("in_week_1", 1)):
            result[f"{label}_{rule}"] = [round(sum(abs(r[g][part] + use * r[5] - r[g][2]) for r in rows) / max(len(rows), 1))
                                         for g in range(5)]
    return result


# ---------------------------------------------------------------- command line

def main(argv):
    if len(argv) > 1 and argv[1] == "check":
        path = Path(argv[2]) if len(argv) > 2 else FORECAST_FILE
        problems = check_document(json.loads(path.read_text(encoding="utf-8")))
        for problem in problems:
            print(problem)
        print(f"{path}: {'valid' if not problems else f'{len(problems)} problem(s)'} (contract {SCHEMA_VERSION})")
        return 0 if not problems else 1
    p = prepare.prepare()
    if not p.conforms:
        print("The prepared dataset does not conform (invalid records or reconciliation mismatch); refusing.")
        return 1
    m = ml.load_model()
    if len(argv) > 1 and argv[1] == "backtest":
        for period in ("train", "development"):
            r = backtest(p, m, ml.origins(period))
            print(json.dumps({"period": period, **r}))
        return 0
    origin = _date(argv[1]) if len(argv) > 1 else prepare.DEMO_ORIGIN
    if origin != prepare.DEMO_ORIGIN and len(argv) < 3:
        print("Give an output path for an origin other than the demo origin (the saved forecast is the demo).")
        return 2
    out = Path(argv[2]) if len(argv) > 2 else FORECAST_FILE
    now = dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z")
    doc = forecast_document(m, p, origin, now)
    problems = check_document(doc)
    if problems:
        print("\n".join(problems))
        return 1
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps(doc, indent=2) + "\n", encoding="utf-8", newline="")
    print(f"Starting cash {doc['starting_cash']} at end of {doc['reference_date']}")
    for w in doc["weeks"]:
        print(f"{w['first_day']}..{w['last_day']}  in {w['known_inflows']:>12}  out {w['known_outflows']:>11}  "
              f"ML {w['ml_estimated_net']:>12} [{w['ml_estimated_net_lower']}, {w['ml_estimated_net_upper']}]  "
              f"known-only {w['ending_balance_known_only']:>12}  with ML {w['ending_balance_with_ml']:>12} "
              f"[{w['ending_balance_with_ml_lower']}, {w['ending_balance_with_ml_upper']}]")
    print(f"{len(doc['known_items'])} known items, {len(doc['overdue_items'])} overdue (not included). Wrote {out}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
