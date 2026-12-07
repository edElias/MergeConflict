#!/usr/bin/env python3
"""MER-63 (ML-01): Validate, reconcile, and prepare the Cedar Hollow history for forecasting.

    python3 ml/prepare.py              # writes data/prepared/cedar_hollow/
    python3 ml/prepare.py OUT_DIR      # writes somewhere else (used by the test)

Exits 0 when every record is valid and every balance reconciles to the cent, 1 otherwise.
The reports are written either way. See data/prepared/cedar_hollow/README.md.

Public surface (MER-64, MER-65, MER-66 and MER-69 import this module; the rest is private):

    prepare(folder=DATASET_DIR, verify_identity=True) -> Prepared
        Verify the dataset's identity, validate every record, reconcile, and build the
        organization-wide daily series. Raises DatasetError if the dataset's identity or
        its reference files (manifest, funds, category register, expected balances) are
        wrong; invalid records are reported in Prepared.issues and excluded instead.
    as_of(p, origin) -> dict
        What was knowable at the end of local day `origin`: posted cash, the daily history
        up to and including `origin`, and the planning records known and still open then.
    horizon_groups(origin) -> list of (first_day, last_day)
        The five target groups for an origin: t+1..t+7, t+8..t+14, t+15..t+21, t+22..t+28,
        t+29..t+30.
    outcomes(p, origin) -> list of dict
        What actually happened in each horizon group: net movement, the part that settled
        planning records known at `origin`, and the residual the model must learn.
    weekly(p) -> list of dict
        The daily series summed by ISO week (Monday to Sunday).
    write_outputs(p, out_dir) -> None
        Write the reports, the daily and weekly tables, and the preparation manifest.

    Prepared fields: identity, issues, file_counts, ledger, planning, settlements,
    transfer_groups, daily, reconciliation, opening_cash, coverage_start, coverage_end;
    property conforms.
    Chronology constants: HORIZON_DAYS, TRAIN_OUTCOMES_START/END, DEV_ORIGIN_START/END,
    FINAL_ORIGIN_START/END, DEMO_ORIGIN.

Money is integer cents in memory (never float) and dollars with two decimals in the
written files. Dates are datetime.date, organization-local. Nothing is smoothed, clipped,
winsorised, filled or removed as an outlier: days without activity are real zeros.
"""

import csv
import datetime as dt
import hashlib
import json
import re
import sys
from dataclasses import dataclass
from pathlib import Path

PREPARATION_VERSION = "1.0.0"
DATASET_VERSION = "1.0.0"
SOURCE_NAMESPACE = "cedar-hollow-sim-v1"
ROOT = Path(__file__).resolve().parent.parent
DATASET_DIR = ROOT / "data" / "simulation" / "cedar_hollow"
PREPARED_DIR = ROOT / "data" / "prepared" / "cedar_hollow"

# Phase 2B chronology (fixed). An origin t is the end of a local day; targets are t+1..t+30.
HORIZON_DAYS = 30
TRAIN_OUTCOMES_START = dt.date(2022, 1, 1)   # initial training outcomes: 2022 to 2023
TRAIN_OUTCOMES_END = dt.date(2023, 12, 31)
DEV_ORIGIN_START = dt.date(2024, 1, 1)       # development origins; outcomes end by 2025-07-01
DEV_ORIGIN_END = dt.date(2025, 6, 1)
FINAL_ORIGIN_START = dt.date(2025, 7, 1)     # final scoring origins; targets 2025-07-02..2025-12-31
FINAL_ORIGIN_END = dt.date(2025, 12, 1)
DEMO_ORIGIN = dt.date(2025, 10, 31)          # forecasts 2025-11-01..2025-11-30

# The 17 Phase 2B category names, kept here independently of scripts/seed_contract.php.
PHASE2B_CATEGORIES = (
    "Local tax receipts", "Licenses and permits", "Service fees and fines", "Water service collections",
    "Transportation distributions", "Recreation fees", "Parking receipts", "Grant reimbursement",
    "Other nonrecurring receipts", "Wages and benefits", "Operating contracts", "Supplies and maintenance",
    "Utility operations", "Capital milestones", "Emergency response costs", "Program operations",
    "Internal transfer",
)
TRANSFER_CATEGORY = "Internal transfer"
DESCRIPTION_MAX = 500  # TRANSACTION_DESCRIPTION_MAX in public/includes/transaction_data.php

HEADERS = {
    "transactions.csv": ["source_record_id", "transaction_date", "fund_id", "transaction_type", "amount",
                         "category", "description"],
    "funds.csv": ["fund_id", "fund_name", "opening_balance", "opening_balance_date"],
    "category_register.csv": ["code", "phase2b_name", "typical_direction", "proposed_v02_category",
                              "mapping_status"],
    "transfer_groups.csv": ["transfer_group_id", "outflow_source_record_id", "inflow_source_record_id",
                            "source_fund_id", "destination_fund_id", "settlement_date", "amount", "purpose"],
    "planning_records.csv": ["planning_id", "kind", "fund_id", "category", "scheduled_amount", "effective_date",
                             "known_date", "status", "status_date", "name"],
    "planning_settlements.csv": ["planning_id", "source_record_id", "settlement_date", "settled_amount"],
}
INPUT_FILES = ("category_register.csv", "expected_balances.csv", "funds.csv", "planning_records.csv",
               "planning_settlements.csv", "transactions.csv", "transfer_groups.csv")
STATUSES = {"commitment": ("Planned", "Completed"), "expected_inflow": ("Expected", "Received")}
DIRECTION = {"commitment": "outflow", "expected_inflow": "inflow"}

DAILY_COLUMNS = ["transactions", "inflows", "outflows", "net", "scheduled_inflows", "scheduled_outflows",
                 "scheduled_net", "unscheduled_inflows", "unscheduled_outflows", "unscheduled_net",
                 "internal_transfers", "closing_cash"]
MONEY_COLUMNS = DAILY_COLUMNS[1:] + ["opening_cash"]

TRANSFORMATIONS = [
    "Verify dataset identity: manifest dataset_version 1.0.0, source namespace cedar-hollow-sim-v1, and the "
    "SHA-256 and row count of each of the seven data files.",
    "Read the reference files (manifest coverage, funds and openings, category register, expected balances); "
    "a structural error there stops preparation.",
    "Validate every ledger row: identity, date, fund, transaction type, amount, category and direction, "
    "description. Invalid rows are reported and excluded.",
    "Validate planning records, then settlements against valid ledger rows and planning records, then each "
    "record's final status against its settlement. Ledger rows named by an invalid settlement are reported "
    "and excluded.",
    "Validate transfer groups against valid ledger rows; Internal transfer rows that are not a leg of a valid "
    "group are reported and excluded.",
    "Convert amounts to integer cents and sign them by transaction type (inflow +, outflow -).",
    "Classify each valid ledger row: internal transfer leg, scheduled (settled a planning record), or "
    "unscheduled (everything else).",
    "Sum organization-wide by calendar day over every day of coverage, keeping days with no activity as zero. "
    "Internal transfers are left out of inflows and outflows (both legs net to zero) and reported separately "
    "as the amount moved. Closing cash = opening total + cumulative net.",
    "Reconcile each fund and the six-fund total with expected_balances.csv at every balance date and for "
    "total inflows and outflows, and the daily closing cash with the expected organization totals.",
    "Sum the daily series by ISO week (Monday to Sunday); the first and last weeks are partial.",
    "Write the reports, tables and this manifest; output hashes are recorded below.",
]
NOT_DONE = ("No smoothing, clipping, winsorising, outlier removal, interpolation or gap filling, and no "
            "correction of planning records with hindsight. Scheduled amounts and dates are kept as recorded.")


class DatasetError(Exception):
    """The dataset's identity or a reference file is wrong, so nothing can be prepared."""


@dataclass
class Prepared:
    identity: dict         # dataset metadata, input hashes, whether they were verified
    issues: list           # invalid records: file, line, record_id, field, reason
    file_counts: dict      # file -> rows, valid, invalid
    ledger: dict           # source_record_id -> valid ledger row (amount in cents, role)
    planning: dict         # planning_id -> valid planning record
    settlements: dict      # planning_id -> valid settlement
    transfer_groups: dict  # transfer_group_id -> valid group
    daily: list            # one dict per calendar day of coverage, money in cents
    reconciliation: list   # checks: scope, check, expected, computed, difference, result
    opening_cash: int      # six-fund opening total, cents, start of day coverage_start
    coverage_start: dt.date
    coverage_end: dt.date

    @property
    def conforms(self):
        """True when no record is invalid and every reconciliation check matches."""
        return not self.issues and all(c["result"] == "match" for c in self.reconciliation)


# ---------------------------------------------------------------- parsing helpers

def _date(value):
    if not re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}", value):
        return None
    try:
        return dt.date.fromisoformat(value)
    except ValueError:
        return None


def _cents(value, allow_zero=False):
    """Integer cents for a plain decimal with up to 2 places and no sign, symbol or separator."""
    if not re.fullmatch(r"[0-9]+(\.[0-9]{1,2})?", value):
        return None
    whole, _, frac = value.partition(".")
    cents = int(whole) * 100 + int((frac + "00")[:2])
    return cents if cents > 0 or allow_zero else None


def _money(cents):
    sign = "-" if cents < 0 else ""
    return f"{sign}{abs(cents) // 100}.{abs(cents) % 100:02d}"


def _read(folder, name, header=None):
    """(header, [(line, row dict or None if the field count is wrong, fields)])."""
    with open(folder / name, newline="", encoding="utf-8") as f:
        reader = csv.reader(f)
        found = next(reader, [])
        if header is not None and found != header:
            raise DatasetError(f"{name}: header must be {','.join(header)}")
        rows = [(reader.line_num, dict(zip(found, fields)) if len(fields) == len(found) else None, fields)
                for fields in reader]
    return found, rows


def _as_date(value):
    return value if isinstance(value, dt.date) else dt.date.fromisoformat(value)


# ---------------------------------------------------------------- identity and reference files

def _identity(folder, verify):
    manifest = json.loads((folder / "manifest.json").read_text(encoding="utf-8"))
    inputs = {}
    for name in INPUT_FILES:
        data = (folder / name).read_bytes()
        inputs[name] = {"sha256": hashlib.sha256(data).hexdigest(), "rows": data.count(b"\n") - 1}
    info, context = manifest["dataset"], manifest["context"]
    if verify:
        if info["dataset_version"] != DATASET_VERSION:
            raise DatasetError(f"dataset version {info['dataset_version']}, expected {DATASET_VERSION}")
        if context["source_namespace"] != SOURCE_NAMESPACE:
            raise DatasetError(f"source namespace {context['source_namespace']}, expected {SOURCE_NAMESPACE}")
        for name in INPUT_FILES:
            if manifest["files"][name] != inputs[name]:
                raise DatasetError(f"{name} does not match manifest.json (hash or row count)")
    return {
        "name": info["name"], "scenario": info["scenario"], "dataset_version": info["dataset_version"],
        "generator": info["generator"], "generator_version": info["generator_version"], "seed": info["seed"],
        "simulated": info["simulated"], "source_namespace": context["source_namespace"],
        "coverage_start": context["coverage_start"], "coverage_end": context["coverage_end"],
        "currency": context["currency"], "timezone": context["timezone"],
        "manifest_sha256": hashlib.sha256((folder / "manifest.json").read_bytes()).hexdigest(),
        "identity_verified": verify, "inputs": inputs,
    }


def _funds(folder):
    funds = {}
    for line, row, _ in _read(folder, "funds.csv", HEADERS["funds.csv"])[1]:
        ok = (row is not None and re.fullmatch(r"[A-Z]{2,10}", row["fund_id"]) and row["fund_id"] not in funds
              and row["fund_name"] and _cents(row["opening_balance"], allow_zero=True) is not None
              and _date(row["opening_balance_date"]))
        if not ok:
            raise DatasetError(f"funds.csv line {line} is invalid")
        funds[row["fund_id"]] = (_cents(row["opening_balance"], True), _date(row["opening_balance_date"]))
    if len(funds) != 6:
        raise DatasetError(f"funds.csv has {len(funds)} funds, expected 6")
    return funds


def _directions(folder):
    rows = [r for _, r, _ in _read(folder, "category_register.csv", HEADERS["category_register.csv"])[1]]
    directions = {r["phase2b_name"]: r["typical_direction"] for r in rows if r}
    if len(rows) != 17 or set(directions) != set(PHASE2B_CATEGORIES):
        raise DatasetError("category_register.csv must list exactly the 17 Phase 2B categories")
    if any(d not in ("inflow", "outflow", "paired inflow/outflow") for d in directions.values()):
        raise DatasetError("category_register.csv has an unknown typical_direction")
    return directions


def _expected_balances(folder, funds):
    header, rows = _read(folder, "expected_balances.csv")
    balance_columns = [c for c in header if c.startswith("balance_")]
    if (header[:2] != ["fund_id", "opening_balance_" + min(d for _, d in funds.values()).strftime("%Y_%m_%d")]
            or header[2:] != balance_columns + ["total_inflows", "total_outflows"]
            or any(_date(c[len("balance_"):].replace("_", "-")) is None for c in balance_columns)):
        raise DatasetError("expected_balances.csv has an unexpected header")
    expected = {}
    for line, row, fields in rows:
        values = [_cents(v, allow_zero=True) for v in fields[1:]] if row else [None]
        if not row or row["fund_id"] not in funds or row["fund_id"] in expected or None in values:
            raise DatasetError(f"expected_balances.csv line {line} is invalid")
        expected[row["fund_id"]] = dict(zip(header[1:], values))
    if set(expected) != set(funds):
        raise DatasetError("expected_balances.csv must have one row per fund")
    return expected


# ---------------------------------------------------------------- record validation

def _check_ledger(rows, funds, directions, start, end, issue):
    valid, seen = {}, {}
    for line, row, fields in rows:
        rid = fields[0] if fields else ""
        if row is None:
            issue("transactions.csv", line, rid, "row", f"has {len(fields)} fields; expected 7")
            continue
        errors = []
        fund, kind = row["fund_id"], row["transaction_type"]
        day = _date(row["transaction_date"])
        amount = _cents(row["amount"])
        if rid == "":
            errors.append(("source_record_id", "missing"))
        elif not re.fullmatch(r"[A-Za-z0-9-]{1,40}", rid):
            errors.append(("source_record_id", "use up to 40 letters, digits and hyphens"))
        elif rid in seen:
            errors.append(("source_record_id", f"duplicate in {SOURCE_NAMESPACE}: first seen on line {seen[rid]}"))
        elif fund in funds and day and not re.fullmatch(rf"CHS-{fund}-{day.year}-[0-9]{{4}}", rid):
            errors.append(("source_record_id", "does not follow CHS-<fund>-<year>-<nnnn> for this row's fund and date"))
        seen.setdefault(rid, line)
        if fund not in funds:
            errors.append(("fund_id", f"unknown fund {fund!r}; use one of {', '.join(funds)}"))
        if day is None:
            errors.append(("transaction_date", "use a real date in YYYY-MM-DD form"))
        elif not start <= day <= end:
            errors.append(("transaction_date", f"outside the dataset's coverage {start} to {end}"))
        elif fund in funds and day < funds[fund][1]:
            errors.append(("transaction_date", f"before {fund}'s opening balance date {funds[fund][1]}"))
        if kind not in ("inflow", "outflow"):
            errors.append(("transaction_type", "use inflow or outflow"))
        if amount is None:
            errors.append(("amount", "use an amount greater than 0 with up to 2 decimals and no sign, symbol "
                                     "or separator"))
        if row["category"] not in directions:
            errors.append(("category", f"not one of the 17 Phase 2B categories: {row['category']!r}"))
        elif directions[row["category"]] in ("inflow", "outflow") and kind != directions[row["category"]]:
            errors.append(("category", f"{row['category']} is an {directions[row['category']]} category"))
        if row["description"] == "":
            errors.append(("description", "missing"))
        elif len(row["description"]) > DESCRIPTION_MAX:
            errors.append(("description", f"longer than {DESCRIPTION_MAX} characters"))
        for field, reason in errors:
            issue("transactions.csv", line, rid, field, reason)
        if not errors:
            valid[rid] = {"source_record_id": rid, "date": day, "fund_id": fund, "transaction_type": kind,
                          "amount": amount, "signed": amount if kind == "inflow" else -amount,
                          "category": row["category"], "description": row["description"], "line": line}
    return valid


def _check_planning(rows, funds, directions, start, end, issue):
    valid, seen = {}, set()
    for line, row, fields in rows:
        pid = fields[0] if fields else ""
        if row is None:
            issue("planning_records.csv", line, pid, "row", f"has {len(fields)} fields; expected 10")
            continue
        errors = []
        kind = row["kind"]
        amount = _cents(row["scheduled_amount"])
        effective, known = _date(row["effective_date"]), _date(row["known_date"])
        if not re.fullmatch(r"CHS-P[CI]-[0-9]{4}", pid) or pid in seen:
            errors.append(("planning_id", "missing, malformed (CHS-PC-nnnn or CHS-PI-nnnn) or duplicate"))
        seen.add(pid)
        if kind not in STATUSES:
            errors.append(("kind", "use commitment or expected_inflow"))
        elif pid[4:6] != ("PC" if kind == "commitment" else "PI"):
            errors.append(("kind", "does not match the planning_id prefix"))
        if row["fund_id"] not in funds:
            errors.append(("fund_id", f"unknown fund {row['fund_id']!r}"))
        if kind in DIRECTION and directions.get(row["category"]) != DIRECTION[kind]:
            errors.append(("category", f"not a Phase 2B {DIRECTION[kind]} category"))
        if amount is None:
            errors.append(("scheduled_amount", "use an amount greater than 0 with up to 2 decimals"))
        if effective is None:
            errors.append(("effective_date", "use a real date in YYYY-MM-DD form"))
        if known is None or not start <= known <= end:
            errors.append(("known_date", f"use a real date from {start} to {end}"))
        status, status_day = row["status"], row["status_date"]
        if kind in STATUSES:
            if status not in STATUSES[kind] + ("Cancelled",):
                errors.append(("status", f"use {', '.join(STATUSES[kind])} or Cancelled"))
            elif status == STATUSES[kind][0] and status_day != "":
                errors.append(("status_date", "must be empty while the record is open"))
            elif status != STATUSES[kind][0] and (_date(status_day) is None or known is None
                                                  or not known <= _date(status_day) <= end):
                errors.append(("status_date", f"use a real date from known_date to {end}"))
        if row["name"] == "":
            errors.append(("name", "missing"))
        for field, reason in errors:
            issue("planning_records.csv", line, pid, field, reason)
        if not errors:
            valid[pid] = {"planning_id": pid, "kind": kind, "fund_id": row["fund_id"], "category": row["category"],
                          "scheduled_amount": amount, "signed_amount": amount if kind == "expected_inflow" else -amount,
                          "effective_date": effective, "known_date": known, "name": row["name"],
                          "_status": status, "_status_date": _date(status_day), "line": line}
    return valid


def _check_settlements(rows, ledger, planning, issue):
    valid, by_row, bad_rows = {}, {}, set()
    for line, row, fields in rows:
        pid = fields[0] if fields else ""
        if row is None:
            issue("planning_settlements.csv", line, pid, "row", f"has {len(fields)} fields; expected 4")
            continue
        rid, day, amount = row["source_record_id"], _date(row["settlement_date"]), _cents(row["settled_amount"])
        plan, posted = planning.get(pid), ledger.get(rid)
        errors = []
        if plan is None:
            errors.append(("planning_id", f"no valid planning record {pid!r}"))
        elif pid in valid:
            errors.append(("planning_id", "settled more than once"))
        if posted is None:
            errors.append(("source_record_id", f"no valid ledger row {rid!r}"))
        elif rid in by_row:
            errors.append(("source_record_id", f"already settles {by_row[rid]}"))
        if posted and (day != posted["date"] or amount != posted["amount"]):
            errors.append(("settlement_date", "settlement date and amount must equal the ledger row's"))
        if plan and posted:
            if (posted["fund_id"], posted["category"]) != (plan["fund_id"], plan["category"]):
                errors.append(("source_record_id", "ledger row's fund or category differs from the planning record"))
            if posted["transaction_type"] != DIRECTION[plan["kind"]]:
                errors.append(("source_record_id", f"a {plan['kind']} must settle with an {DIRECTION[plan['kind']]}"))
            if posted["date"] < plan["known_date"]:
                errors.append(("settlement_date", "before the planning record was known"))
        for field, reason in errors:
            issue("planning_settlements.csv", line, pid, field, reason)
        if errors:
            bad_rows.add(rid)
        else:
            valid[pid] = {"planning_id": pid, "source_record_id": rid, "date": day, "amount": amount, "line": line}
            by_row[rid] = pid
    # A record's final status must agree with its settlement.
    for pid, plan in list(planning.items()):
        settled = valid.get(pid)
        done = plan["_status"] == STATUSES[plan["kind"]][1]
        if done != (settled is not None) or (settled and settled["date"] != plan["_status_date"]):
            issue("planning_records.csv", plan["line"], pid, "status",
                  "Completed/Received needs exactly one valid settlement on status_date; other statuses need none")
            del planning[pid]
            if settled:
                issue("planning_settlements.csv", settled["line"], pid, "planning_id", "settles an invalid planning record")
                bad_rows.add(settled["source_record_id"])
                del valid[pid]
    for rid in sorted(bad_rows & set(ledger)):
        issue("transactions.csv", ledger[rid]["line"], rid, "source_record_id",
              "named by an invalid planning settlement, so it cannot be classified")
        del ledger[rid]
    return valid


def _check_transfers(rows, ledger, issue):
    valid, legs, seen = {}, set(), set()
    for line, row, fields in rows:
        gid = fields[0] if fields else ""
        if row is None:
            issue("transfer_groups.csv", line, gid, "row", f"has {len(fields)} fields; expected 8")
            continue
        out, into = ledger.get(row["outflow_source_record_id"]), ledger.get(row["inflow_source_record_id"])
        errors = []
        if not re.fullmatch(r"TG-[0-9]{4}-[0-9]{3}", gid) or gid in seen:
            errors.append(("transfer_group_id", "missing, malformed (TG-yyyy-nnn) or duplicate"))
        seen.add(gid)
        for field, leg, kind, fund_field in (("outflow_source_record_id", out, "outflow", "source_fund_id"),
                                             ("inflow_source_record_id", into, "inflow", "destination_fund_id")):
            if leg is None:
                errors.append((field, f"no valid ledger row {row[field]!r}"))
            elif leg["source_record_id"] in legs:
                errors.append((field, "already a leg of another transfer group"))
            elif (leg["transaction_type"], leg["category"], leg["fund_id"]) != (kind, TRANSFER_CATEGORY, row[fund_field]):
                errors.append((field, f"must be an {kind} Internal transfer in {fund_field} {row[fund_field]}"))
            elif leg["date"] != _date(row["settlement_date"]) or leg["amount"] != _cents(row["amount"]):
                errors.append((field, "date and amount must equal the group's settlement_date and amount"))
        if row["source_fund_id"] == row["destination_fund_id"]:
            errors.append(("destination_fund_id", "a transfer must move money between two different funds"))
        for field, reason in errors:
            issue("transfer_groups.csv", line, gid, field, reason)
        if not errors:
            valid[gid] = {"transfer_group_id": gid, "outflow": out["source_record_id"],
                          "inflow": into["source_record_id"], "date": out["date"], "amount": out["amount"]}
            legs.update([out["source_record_id"], into["source_record_id"]])
    for rid, posted in list(ledger.items()):
        if posted["category"] == TRANSFER_CATEGORY and rid not in legs:
            issue("transactions.csv", posted["line"], rid, "category",
                  "Internal transfer row is not a leg of a valid transfer group")
            del ledger[rid]
    return valid, legs


# ---------------------------------------------------------------- preparation

def prepare(folder=DATASET_DIR, verify_identity=True):
    folder = Path(folder)
    identity = _identity(folder, verify_identity)
    start, end = _date(identity["coverage_start"]), _date(identity["coverage_end"])
    funds = _funds(folder)
    directions = _directions(folder)
    expected = _expected_balances(folder, funds)

    issues = []

    def issue(file, line, record_id, field, reason):
        issues.append({"file": file, "line": line, "record_id": record_id, "field": field, "reason": reason})

    raw = {name: _read(folder, name, HEADERS[name])[1] for name in
           ("transactions.csv", "planning_records.csv", "planning_settlements.csv", "transfer_groups.csv")}
    ledger = _check_ledger(raw["transactions.csv"], funds, directions, start, end, issue)
    planning = _check_planning(raw["planning_records.csv"], funds, directions, start, end, issue)
    settlements = _check_settlements(raw["planning_settlements.csv"], ledger, planning, issue)
    groups, legs = _check_transfers(raw["transfer_groups.csv"], ledger, issue)
    issues.sort(key=lambda i: (INPUT_FILES.index(i["file"]), i["line"], i["field"]))

    for plan in planning.values():
        settled = settlements.get(plan["planning_id"])
        # When the record stopped being open: its settlement date, or the cancellation date.
        plan["_closed_on"] = settled["date"] if settled else plan["_status_date"]
    settled_rows = {s["source_record_id"]: s["planning_id"] for s in settlements.values()}
    for rid, posted in ledger.items():
        posted["role"] = "transfer" if rid in legs else "scheduled" if rid in settled_rows else "unscheduled"
        posted["planning_id"] = settled_rows.get(rid)

    opening_cash = sum(opening for opening, _ in funds.values())
    daily = _daily(ledger, start, end, opening_cash)
    counts = {}
    for name, rows in raw.items():
        bad = {(i["line"]) for i in issues if i["file"] == name}
        counts[name] = {"rows": len(rows), "valid": len(rows) - len(bad), "invalid": len(bad)}
    return Prepared(identity=identity, issues=issues, file_counts=counts, ledger=ledger, planning=planning,
                    settlements=settlements, transfer_groups=groups, daily=daily,
                    reconciliation=_reconcile(ledger, funds, expected, daily, start),
                    opening_cash=opening_cash, coverage_start=start, coverage_end=end)


def _daily(ledger, start, end, opening_cash):
    days = [start + dt.timedelta(n) for n in range((end - start).days + 1)]
    daily = {d: dict({"date": d}, **{c: 0 for c in DAILY_COLUMNS}) for d in days}
    for posted in ledger.values():
        row = daily[posted["date"]]
        row["transactions"] += 1
        if posted["role"] == "transfer":
            if posted["transaction_type"] == "outflow":
                row["internal_transfers"] += posted["amount"]
            continue
        direction = "inflows" if posted["transaction_type"] == "inflow" else "outflows"
        row[direction] += posted["amount"]
        row[f"{posted['role']}_{direction}"] += posted["amount"]
    cash = opening_cash
    for row in daily.values():
        for prefix in ("", "scheduled_", "unscheduled_"):
            row[prefix + "net"] = row[prefix + "inflows"] - row[prefix + "outflows"]
        cash += row["net"]
        row["closing_cash"] = cash
    return list(daily.values())


def _reconcile(ledger, funds, expected, daily, start):
    checks = []

    def check(scope, name, want, got):
        checks.append({"scope": scope, "check": name, "expected": want, "computed": got,
                       "difference": got - want, "result": "match" if got == want else "MISMATCH"})

    columns = list(next(iter(expected.values())))
    totals = {c: 0 for c in columns}
    for fund, (opening, _) in funds.items():
        rows = [r for r in ledger.values() if r["fund_id"] == fund]
        computed = {}
        for column in columns:
            if column.startswith("opening_balance_"):
                computed[column] = opening
            elif column.startswith("balance_"):
                day = dt.date.fromisoformat(column[len("balance_"):].replace("_", "-"))
                computed[column] = opening + sum(r["signed"] for r in rows if r["date"] <= day)
            else:
                kind = column[len("total_"):-1]
                computed[column] = sum(r["amount"] for r in rows if r["transaction_type"] == kind)
            check(fund, column, expected[fund][column], computed[column])
            totals[column] += computed[column]
    for column in columns:
        check("ALL", column, sum(e[column] for e in expected.values()), totals[column])
    for column in columns:
        if column.startswith("balance_"):
            day = dt.date.fromisoformat(column[len("balance_"):].replace("_", "-"))
            check("daily_cash_flow", f"closing_cash_{day:%Y_%m_%d}", sum(e[column] for e in expected.values()),
                  daily[(day - start).days]["closing_cash"])
    return checks


# ---------------------------------------------------------------- origin-relative views

def _check_origin(p, origin, horizon):
    if not p.coverage_start <= origin <= p.coverage_end - dt.timedelta(horizon):
        raise ValueError(f"origin {origin} needs data from {p.coverage_start} through origin + {horizon} days "
                         f"(coverage ends {p.coverage_end})")


def as_of(p, origin):
    """Everything returned depends only on ledger rows dated <= origin and planning records
    known <= origin; a record counts as open unless it was settled or cancelled by origin."""
    origin = _as_date(origin)
    _check_origin(p, origin, 0)
    history = [dict(row) for row in p.daily if row["date"] <= origin]
    open_planning = [
        {k: v for k, v in plan.items() if not k.startswith("_") and k != "line"}
        for plan in p.planning.values()
        if plan["known_date"] <= origin and not (plan["_closed_on"] and plan["_closed_on"] <= origin)
    ]
    open_planning.sort(key=lambda r: (r["effective_date"], r["planning_id"]))
    return {"origin": origin, "posted_cash": history[-1]["closing_cash"], "history": history,
            "open_planning": open_planning}


def horizon_groups(origin):
    origin = _as_date(origin)
    return [(origin + dt.timedelta(first), origin + dt.timedelta(min(first + 6, HORIZON_DAYS)))
            for first in range(1, HORIZON_DAYS + 1, 7)]


def outcomes(p, origin):
    """Outcomes (after origin) for evaluation and training targets. residual_net is net
    movement minus the settlements of planning records known at origin: what the model
    must learn under ADR-004. Records that became known after origin stay in the residual."""
    origin = _as_date(origin)
    _check_origin(p, origin, HORIZON_DAYS)
    result = []
    for first, last in horizon_groups(origin):
        days = p.daily[(first - p.coverage_start).days:(last - p.coverage_start).days + 1]
        known = sum(p.ledger[s["source_record_id"]]["signed"] for pid, s in p.settlements.items()
                    if first <= s["date"] <= last and p.planning[pid]["known_date"] <= origin)
        net = sum(d["net"] for d in days)
        result.append({"first_day": first, "last_day": last, "days": len(days), "net": net,
                       "known_settled_net": known, "residual_net": net - known})
    return result


def weekly(p):
    weeks = {}
    for row in p.daily:
        year, week, _ = row["date"].isocalendar()
        if (year, week) not in weeks:
            weeks[year, week] = dict({"iso_year": year, "iso_week": week, "week_start": row["date"], "days": 0,
                                      "opening_cash": row["closing_cash"] - row["net"]},
                                     **{c: 0 for c in DAILY_COLUMNS})
        w = weeks[year, week]
        w["week_end"] = row["date"]
        w["days"] += 1
        for c in DAILY_COLUMNS[:-1]:
            w[c] += row[c]
        w["closing_cash"] = row["closing_cash"]
    return list(weeks.values())


# ---------------------------------------------------------------- outputs

def _csv_text(columns, rows):
    lines = [",".join(columns)]
    for row in rows:
        lines.append(",".join(_money(row[c]) if c in MONEY_COLUMNS else str(row[c]) for c in columns))
    return "\n".join(lines) + "\n"


def write_outputs(p, out_dir=PREPARED_DIR):
    out = Path(out_dir)
    out.mkdir(parents=True, exist_ok=True)
    weeks = weekly(p)
    validation = {"rules": "data/prepared/cedar_hollow/README.md#what-invalid-means",
                  "files": p.file_counts, "invalid_records": len(p.issues), "issues": p.issues}
    recon_rows = [dict(c, expected=_money(c["expected"]), computed=_money(c["computed"]),
                       difference=_money(c["difference"])) for c in p.reconciliation]
    files = {
        "validation_report.json": json.dumps(validation, indent=2) + "\n",
        "reconciliation_report.csv": _csv_text(["scope", "check", "expected", "computed", "difference", "result"],
                                               recon_rows),
        "daily_cash_flow.csv": _csv_text(["date"] + DAILY_COLUMNS, p.daily),
        "weekly_cash_flow.csv": _csv_text(["iso_year", "iso_week", "week_start", "week_end", "days",
                                           "opening_cash"] + DAILY_COLUMNS, weeks),
    }
    outputs = {}
    for name, text in files.items():
        (out / name).write_text(text, encoding="utf-8", newline="")
        outputs[name] = {"sha256": hashlib.sha256(text.encode("utf-8")).hexdigest(),
                         "rows": len(p.issues) if name.endswith(".json") else text.count("\n") - 1}
    manifest = {
        "preparation": {"ticket": "MER-63 (ML-01)", "script": "ml/prepare.py",
                        "preparation_version": PREPARATION_VERSION, "simulated": p.identity["simulated"]},
        "dataset": {k: v for k, v in p.identity.items() if k != "inputs"},
        "inputs": p.identity["inputs"],
        "result": {"conforms": p.conforms, "invalid_records": len(p.issues),
                   "reconciliation": "passed" if all(c["result"] == "match" for c in p.reconciliation)
                   else "failed"},
        "counts": {"ledger_rows_valid": len(p.ledger),
                   "ledger_rows_by_role": {role: sum(1 for r in p.ledger.values() if r["role"] == role)
                                           for role in ("unscheduled", "scheduled", "transfer")},
                   "planning_records_valid": len(p.planning), "settlements_valid": len(p.settlements),
                   "transfer_groups_valid": len(p.transfer_groups),
                   "daily_rows": len(p.daily), "weekly_rows": len(weeks)},
        "chronology": {"origin": "end of local day t; targets t+1..t+30",
                       "horizon_groups": "t+1..t+7, t+8..t+14, t+15..t+21, t+22..t+28, t+29..t+30",
                       "train_outcomes": [str(TRAIN_OUTCOMES_START), str(TRAIN_OUTCOMES_END)],
                       "development_origins": [str(DEV_ORIGIN_START), str(DEV_ORIGIN_END)],
                       "final_scoring_origins": [str(FINAL_ORIGIN_START), str(FINAL_ORIGIN_END)],
                       "demonstration_origin": str(DEMO_ORIGIN)},
        "conventions": {"money": "dollars with two decimals in files, integer cents in memory",
                        "opening_cash": f"{_money(p.opening_cash)} at start of day {p.coverage_start}",
                        "daily": "every calendar day of coverage; days without activity are zero",
                        "weekly": "ISO 8601 weeks, Monday to Sunday, labelled by iso_year and iso_week; "
                                  "the first and last weeks are partial (see days)",
                        "internal_transfers": "excluded from inflows/outflows/net; amount moved shown separately",
                        "scheduled": "a ledger row that settled a planning record (planning_settlements.csv)"},
        "transformations": TRANSFORMATIONS,
        "not_done": NOT_DONE,
        "outputs": outputs,
    }
    (out / "manifest.json").write_text(json.dumps(manifest, indent=2, default=str) + "\n",
                                       encoding="utf-8", newline="")


def main(argv):
    p = prepare()
    out = Path(argv[1]) if len(argv) > 1 else PREPARED_DIR
    write_outputs(p, out)
    for i in p.issues:
        print(f"{i['file']} line {i['line']} {i['record_id']} {i['field']}: {i['reason']}")
    mismatches = [c for c in p.reconciliation if c["result"] != "match"]
    for c in mismatches:
        print(f"Reconciliation {c['scope']} {c['check']}: expected {_money(c['expected'])}, "
              f"computed {_money(c['computed'])}")
    print(f"Dataset {p.identity['dataset_version']} verified; {len(p.ledger)} valid ledger rows, "
          f"{len(p.issues)} invalid records, {len(p.reconciliation) - len(mismatches)} of "
          f"{len(p.reconciliation)} reconciliation checks match. Wrote {out}.")
    return 0 if p.conforms else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv))
