"""MER-63: Checks for the ML-01 data preparation (ml/prepare.py).

    python3 ml/test_prepare.py
"""

import csv
import datetime as dt
import hashlib
import json
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
from collections import defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "ml"))
sys.dont_write_bytecode = True
import prepare as prep  # noqa: E402

DATA = prep.DATASET_DIR
DAY = dt.timedelta(1)


def raw(name, folder=DATA):
    with open(folder / name, newline="", encoding="utf-8") as f:
        return list(csv.reader(f))


def write(folder, name, rows):
    with open(folder / name, "w", newline="", encoding="utf-8") as f:
        csv.writer(f, lineterminator="\n").writerows(rows)


def cents(amount):
    whole, _, frac = amount.replace(",", "").partition(".")
    return int(whole) * 100 + int((frac + "00")[:2])


def copy_dataset(target):
    for path in DATA.iterdir():
        shutil.copy(path, target / path.name)
    return target


def truncate(target, origin):
    """A copy of the dataset holding only what existed at the end of `origin`, built with
    plain filtering here (not with prepare.py's own as-of logic)."""
    copy_dataset(target)
    t = str(origin)
    for name, date_column in (("transactions.csv", 1), ("transfer_groups.csv", 5),
                              ("planning_settlements.csv", 2)):
        rows = raw(name)
        write(target, name, [rows[0]] + [r for r in rows[1:] if r[date_column] <= t])
    plans = raw("planning_records.csv")
    kept = [plans[0]]
    for r in plans[1:]:
        if r[6] <= t:  # known_date
            if r[8] > t:  # status_date after origin: the record was still open then
                r = r[:7] + ["Planned" if r[1] == "commitment" else "Expected", ""] + r[9:]
            kept.append(r)
    write(target, "planning_records.csv", kept)
    return target


class RealDatasetTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.p = prep.prepare()
        cls.ledger = raw("transactions.csv")[1:]
        cls.settled_ids = {r[1] for r in raw("planning_settlements.csv")[1:]}
        cls.transfer_ids = {i for r in raw("transfer_groups.csv")[1:] for i in (r[1], r[2])}

    def test_dataset_identity_is_verified_and_recorded(self):
        manifest = json.loads((DATA / "manifest.json").read_text())
        identity = self.p.identity
        self.assertTrue(identity["identity_verified"])
        self.assertEqual(identity["dataset_version"], "1.0.0")
        self.assertEqual(identity["source_namespace"], "cedar-hollow-sim-v1")
        self.assertEqual(identity["inputs"], manifest["files"])

    def test_a_changed_file_or_version_fails_identity(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = copy_dataset(Path(tmp))
            rows = raw("transactions.csv")
            rows[5][4] = str(cents(rows[5][4]) // 100 + 1) + ".00"
            write(folder, "transactions.csv", rows)
            with self.assertRaisesRegex(prep.DatasetError, "transactions.csv"):
                prep.prepare(folder)
        with tempfile.TemporaryDirectory() as tmp:
            folder = copy_dataset(Path(tmp))
            manifest = json.loads((folder / "manifest.json").read_text())
            manifest["dataset"]["dataset_version"] = "1.0.1"
            (folder / "manifest.json").write_text(json.dumps(manifest))
            with self.assertRaisesRegex(prep.DatasetError, "version"):
                prep.prepare(folder)

    def test_a_broken_reference_file_stops_preparation(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = copy_dataset(Path(tmp))
            rows = raw("funds.csv")
            rows[3][0] = "wtr"
            write(folder, "funds.csv", rows)
            with self.assertRaises(prep.DatasetError):
                prep.prepare(folder, verify_identity=False)

    def test_every_record_is_valid(self):
        self.assertEqual(self.p.issues, [])
        self.assertEqual(len(self.p.ledger), 4161)
        self.assertEqual((len(self.p.planning), len(self.p.settlements), len(self.p.transfer_groups)), (205, 184, 26))
        self.assertTrue(self.p.conforms)

    def test_every_fund_reconciles_to_the_cent(self):
        checks = {(c["scope"], c["check"]): c for c in self.p.reconciliation}
        self.assertTrue(all(c["result"] == "match" and c["difference"] == 0 for c in checks.values()))
        for fund in ("GEN", "CAP", "WTR", "TRN", "GRT", "PRK", "ALL"):
            for column in ("opening_balance_2022_01_01", "balance_2022_12_31", "balance_2023_12_31",
                           "balance_2024_12_31", "balance_2025_10_31", "balance_2025_12_31",
                           "total_inflows", "total_outflows"):
                self.assertIn((fund, column), checks)
        self.assertEqual(checks["ALL", "opening_balance_2022_01_01"]["computed"], 1_875_000_000)
        self.assertEqual(checks["ALL", "balance_2025_10_31"]["computed"], 2_126_016_002)
        self.assertEqual(checks["ALL", "balance_2025_12_31"]["computed"], 2_497_334_787)
        self.assertEqual(checks["daily_cash_flow", "closing_cash_2025_10_31"]["computed"], 2_126_016_002)

    @unittest.skipUnless(shutil.which("php"), "php is not on PATH")
    def test_totals_match_the_php_validator(self):
        result = subprocess.run(
            ["php", "scripts/validate_seed.php", "data/simulation/cedar_hollow/transactions.csv",
             "--source=cedar-hollow-sim-v1", "--profile=phase2b"],
            cwd=ROOT, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout)
        self.assertIn("4161 accepted, 0 rejected", result.stdout)
        checks = {(c["scope"], c["check"]): c["computed"] for c in self.p.reconciliation}
        printed = re.findall(r"^(GEN|CAP|WTR|TRN|GRT|PRK)\s+([\d,.]+)\s+([\d,.]+)\s+([\d,.]+)\s+([\d,.]+)$",
                             result.stdout, re.M)
        self.assertEqual(len(printed), 6)
        for fund, opening, inflows, outflows, ending in printed:
            self.assertEqual([cents(v) for v in (opening, inflows, outflows, ending)],
                             [checks[fund, "opening_balance_2022_01_01"], checks[fund, "total_inflows"],
                              checks[fund, "total_outflows"], checks[fund, "balance_2025_12_31"]], fund)

    def test_outputs_are_deterministic_and_committed(self):
        with tempfile.TemporaryDirectory() as a, tempfile.TemporaryDirectory() as b:
            prep.write_outputs(prep.prepare(), a)
            prep.write_outputs(prep.prepare(), b)
            names = sorted(p.name for p in Path(a).iterdir())
            self.assertEqual(names, ["daily_cash_flow.csv", "manifest.json", "reconciliation_report.csv",
                                     "validation_report.json", "weekly_cash_flow.csv"])
            manifest = json.loads((Path(a) / "manifest.json").read_text())
            for name in names:
                first = (Path(a) / name).read_bytes()
                self.assertEqual(first, (Path(b) / name).read_bytes(), name)
                self.assertEqual(first, (prep.PREPARED_DIR / name).read_bytes(), f"{name} is out of date: rerun prepare")
                if name != "manifest.json":
                    self.assertEqual(hashlib.sha256(first).hexdigest(), manifest["outputs"][name]["sha256"])
            self.assertEqual(manifest["inputs"], json.loads((DATA / "manifest.json").read_text())["files"])
            self.assertTrue(manifest["result"]["conforms"])

    def test_daily_series_keeps_every_day_and_every_cent(self):
        daily = self.p.daily
        self.assertEqual(len(daily), 1461)
        self.assertEqual([d["date"] for d in daily],
                         [dt.date(2022, 1, 1) + n * DAY for n in range(1461)])
        # Recompute each day's figures straight from the raw files: no smoothing, clipping or filling.
        want = defaultdict(lambda: defaultdict(int))
        for r in self.ledger:
            signed = cents(r[4]) * (1 if r[3] == "inflow" else -1)
            day = want[dt.date.fromisoformat(r[1])]
            day["transactions"] += 1
            if r[0] in self.transfer_ids:
                continue
            day["net"] += signed
            day["scheduled_net" if r[0] in self.settled_ids else "unscheduled_net"] += signed
        zero_days = 0
        for d in daily:
            for column in ("transactions", "net", "scheduled_net", "unscheduled_net"):
                self.assertEqual(d[column], want[d["date"]][column], (d["date"], column))
            self.assertEqual(d["inflows"], d["scheduled_inflows"] + d["unscheduled_inflows"])
            self.assertEqual(d["outflows"], d["scheduled_outflows"] + d["unscheduled_outflows"])
            zero_days += d["transactions"] == 0
        self.assertEqual(zero_days, 1461 - len({r[1] for r in self.ledger}))
        self.assertGreater(zero_days, 400)
        self.assertEqual(daily[-1]["closing_cash"], 1_875_000_000 + sum(d["net"] for d in daily))

    def test_weekly_series_sums_the_daily_series(self):
        weeks = prep.weekly(self.p)
        self.assertEqual(len(weeks), 210)
        self.assertEqual(sum(w["days"] for w in weeks), 1461)
        self.assertEqual((weeks[0]["days"], weeks[-1]["days"]), (2, 3))
        self.assertTrue(all(w["week_start"].isoweekday() == 1 and w["days"] == 7 for w in weeks[1:-1]))
        by_date = {d["date"]: d for d in self.p.daily}
        for column in prep.DAILY_COLUMNS[:-1]:
            self.assertEqual(sum(w[column] for w in weeks), sum(d[column] for d in self.p.daily), column)
        for previous, week in zip(weeks, weeks[1:]):
            self.assertEqual(week["opening_cash"], previous["closing_cash"])
        for w in weeks:
            self.assertEqual(w["closing_cash"], by_date[w["week_end"]]["closing_cash"])
            self.assertEqual(w["closing_cash"], w["opening_cash"] + w["net"])


class LeakageTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.p = prep.prepare()
        cls.plans = raw("planning_records.csv")[1:]

    def test_as_of_is_unchanged_when_everything_after_the_origin_is_deleted(self):
        for origin in (dt.date(2022, 3, 15), dt.date(2023, 12, 31), prep.DEV_ORIGIN_END,
                       prep.FINAL_ORIGIN_START, prep.DEMO_ORIGIN, prep.FINAL_ORIGIN_END):
            with tempfile.TemporaryDirectory() as tmp:
                cut = prep.prepare(truncate(Path(tmp), origin), verify_identity=False)
                self.assertEqual(cut.issues, [], origin)
                self.assertEqual(prep.as_of(cut, origin), prep.as_of(self.p, origin), origin)

    def test_open_status_comes_from_dates_not_the_final_status(self):
        final = {r[0]: r for r in self.plans}
        checked = defaultdict(int)
        for pid, plan in final.items():
            known, closed = dt.date.fromisoformat(plan[6]), plan[8] and dt.date.fromisoformat(plan[8])
            probes = [(known - DAY, False), (known, not closed or closed > known)]
            if closed:
                probes += [(closed - DAY, closed - DAY >= known), (closed, False)]
            for origin, expect_open in probes:
                if origin < dt.date(2022, 1, 1):
                    continue
                ids = {r["planning_id"] for r in prep.as_of(self.p, origin)["open_planning"]}
                self.assertEqual(pid in ids, expect_open, (pid, origin))
            if closed and closed > known:
                checked[plan[7]] += 1
        # Records whose final status is Cancelled, Completed or Received were open before that date.
        self.assertGreater(checked["Cancelled"], 0)
        self.assertGreater(checked["Completed"], 0)
        self.assertGreater(checked["Received"], 0)

    def test_open_records_keep_their_scheduled_amount_and_date(self):
        settled = {r[0]: r for r in raw("planning_settlements.csv")[1:]}
        open_ = prep.as_of(self.p, prep.DEMO_ORIGIN)["open_planning"]
        self.assertEqual(len(open_), 17)
        hindsight = 0
        for r in open_:
            self.assertNotIn("status", r)
            self.assertNotIn("status_date", r)
            plan = next(p for p in self.plans if p[0] == r["planning_id"])
            self.assertEqual((r["scheduled_amount"], str(r["effective_date"])), (cents(plan[4]), plan[5]))
            self.assertEqual(r["signed_amount"], r["scheduled_amount"] * (1 if r["kind"] == "expected_inflow" else -1))
            if r["planning_id"] in settled:
                s = settled[r["planning_id"]]
                hindsight += (s[2], cents(s[3])) != (plan[5], cents(plan[4]))
        self.assertGreater(hindsight, 0)  # later postings differ, and as_of did not use them
        self.assertEqual(prep.as_of(self.p, prep.DEMO_ORIGIN)["posted_cash"], 2_126_016_002)

    def test_horizon_groups_and_chronology(self):
        self.assertEqual(prep.horizon_groups(prep.DEMO_ORIGIN), [
            (dt.date(2025, 11, 1), dt.date(2025, 11, 7)), (dt.date(2025, 11, 8), dt.date(2025, 11, 14)),
            (dt.date(2025, 11, 15), dt.date(2025, 11, 21)), (dt.date(2025, 11, 22), dt.date(2025, 11, 28)),
            (dt.date(2025, 11, 29), dt.date(2025, 11, 30))])
        self.assertEqual(prep.TRAIN_OUTCOMES_END, dt.date(2023, 12, 31))
        self.assertEqual(prep.DEV_ORIGIN_END + 30 * DAY, dt.date(2025, 7, 1))
        self.assertEqual(prep.FINAL_ORIGIN_START + DAY, dt.date(2025, 7, 2))
        self.assertEqual(prep.FINAL_ORIGIN_END + 30 * DAY, self.p.coverage_end)
        prep.outcomes(self.p, prep.FINAL_ORIGIN_END)
        with self.assertRaises(ValueError):
            prep.outcomes(self.p, prep.FINAL_ORIGIN_END + DAY)
        with self.assertRaises(ValueError):
            prep.as_of(self.p, dt.date(2021, 12, 31))

    def test_outcomes_split_known_settlements_from_the_residual(self):
        result = prep.outcomes(self.p, prep.DEMO_ORIGIN)
        by_date = {d["date"]: d for d in self.p.daily}
        self.assertEqual(sum(g["net"] for g in result),
                         by_date[dt.date(2025, 11, 30)]["closing_cash"] - by_date[prep.DEMO_ORIGIN]["closing_cash"])
        plans = {r[0]: r for r in self.plans}
        for g in result:
            known = sum(cents(s[3]) * (1 if plans[s[0]][1] == "expected_inflow" else -1)
                        for s in raw("planning_settlements.csv")[1:]
                        if str(g["first_day"]) <= s[2] <= str(g["last_day"]) and plans[s[0]][6] <= str(prep.DEMO_ORIGIN))
            self.assertEqual(g["known_settled_net"], known)
            self.assertEqual(g["residual_net"], g["net"] - known)
        self.assertNotEqual(result[2]["known_settled_net"], 0)  # the bond draw and pay applications

    def test_a_record_known_after_the_origin_stays_in_the_residual(self):
        settlement = raw("planning_settlements.csv")[10]
        settled_on = dt.date.fromisoformat(settlement[2])
        origin = settled_on - 5 * DAY
        group = next(i for i, (a, b) in enumerate(prep.horizon_groups(origin)) if a <= settled_on <= b)
        with tempfile.TemporaryDirectory() as tmp:
            folder = copy_dataset(Path(tmp))
            plans = raw("planning_records.csv")
            row = next(r for r in plans if r[0] == settlement[0])
            row[6] = str(settled_on - 2 * DAY)  # known only after the origin
            write(folder, "planning_records.csv", plans)
            late = prep.prepare(folder, verify_identity=False)
        self.assertEqual(late.issues, [])
        before, after = prep.outcomes(self.p, origin)[group], prep.outcomes(late, origin)[group]
        signed = cents(settlement[3]) * (1 if row[1] == "expected_inflow" else -1)
        self.assertEqual(before["net"], after["net"])
        self.assertEqual(before["known_settled_net"] - after["known_settled_net"], signed)
        self.assertEqual(after["residual_net"] - before["residual_net"], signed)
        self.assertNotIn(settlement[0], {r["planning_id"] for r in prep.as_of(late, origin)["open_planning"]})

    def test_in_v1_every_settlement_in_a_horizon_was_known_at_the_origin(self):
        # So in dataset 1.0.0 the residual over a horizon group equals the sum of the daily
        # unscheduled_net over it: every settlement was known at least 30 days ahead.
        origin = dt.date(2022, 1, 1)
        while origin <= prep.FINAL_ORIGIN_END:
            for g in prep.outcomes(self.p, origin):
                days = [d for d in self.p.daily if g["first_day"] <= d["date"] <= g["last_day"]]
                self.assertEqual(g["residual_net"], sum(d["unscheduled_net"] for d in days), origin)
            origin += 7 * DAY


class InvalidRecordTest(unittest.TestCase):
    """Deliberately broken rows are reported with their line and reason and left out."""

    @classmethod
    def setUpClass(cls):
        rows = raw("transactions.csv")
        settlements = raw("planning_settlements.csv")
        groups = raw("transfer_groups.csv")
        plans = raw("planning_records.csv")
        linked = {r[1] for r in settlements[1:]} | {i for g in groups[1:] for i in (g[1], g[2])}
        plain = [i for i, r in enumerate(rows) if i and r[0] not in linked]  # unscheduled rows
        line = {i: i + 1 for i in range(len(rows))}
        cls.expected = set()

        def ledger(n, column, value, field):
            i = plain[n]
            if column is None:
                rows[i] = rows[i] + ["extra"]
            else:
                rows[i][column] = value
            cls.expected.add(("transactions.csv", line[i], field))
            return rows[i]

        ledger(0, 0, "", "source_record_id")
        ledger(1, 0, "CHS GEN 2022 0001!", "source_record_id")
        rows[plain[41]][0] = rows[plain[40]][0]
        cls.expected.add(("transactions.csv", line[plain[41]], "source_record_id"))  # duplicate
        r = rows[plain[2]]
        r[2] = next(f for f in ("GEN", "WTR") if f != r[2])  # misfiled: ID names another fund
        cls.expected.add(("transactions.csv", line[plain[2]], "source_record_id"))
        for n, value in enumerate(("2023-02-30", "2023/01/05", "20230105", "2021-12-31", "2026-01-02"), 3):
            ledger(n, 1, value, "transaction_date")
        ledger(8, 2, "XYZ", "fund_id")
        ledger(9, 2, "gen", "fund_id")
        ledger(10, 3, "credit", "transaction_type")
        for n, value in enumerate(("0.00", "-5.00", "1,000.00", "$5.00", "5.001", "abc", "+5.00", "", " 5.00",
                                   "1e3"), 11):
            ledger(n, 4, value, "amount")
        ledger(21, 5, "Payroll", "category")
        r = next(rows[i] for i in plain[50:] if rows[i][5] == "Wages and benefits")
        r[3] = "inflow"
        cls.expected.add(("transactions.csv", rows.index(r) + 1, "category"))  # wrong direction
        ledger(23, 6, "", "description")
        ledger(24, 6, "x" * 501, "description")
        ledger(25, None, None, "row")
        ledger(26, 5, "Internal transfer", "category")  # a transfer with no group

        # Transfer groups: a missing leg, unequal legs, same fund, different dates.
        def group(n, column, value):
            groups[n][column] = value
            cls.expected.add(("transfer_groups.csv", n + 1, prep.HEADERS["transfer_groups.csv"][column]))
            for rid in (groups[n][1], groups[n][2]):
                if rid in {r[0] for r in rows}:
                    cls.expected.add(("transactions.csv", next(i for i, r in enumerate(rows) if r[0] == rid) + 1,
                                      "category"))

        group(1, 2, "CHS-PRK-2022-9999")
        leg = next(r for r in rows if r[0] == groups[2][2])
        leg[4] = str(cents(leg[4]) // 100 + 1) + ".00"
        group(2, 2, groups[2][2])
        group(3, 4, groups[3][3])
        leg = next(r for r in rows if r[0] == groups[4][2])
        day = dt.date.fromisoformat(leg[1])
        leg[1] = str(day + DAY if day.month == (day + DAY).month else day - DAY)
        group(4, 2, groups[4][2])

        # Settlements: unknown ledger row, unknown planning record, wrong amount. Each also
        # invalidates its planning record and the ledger row it named.
        by_id = {r[0]: i for i, r in enumerate(rows)}
        plan_line = {p[0]: i + 1 for i, p in enumerate(plans)}

        def settlement(n, column, value):
            pid, rid = settlements[n][0], settlements[n][1]
            settlements[n][column] = value
            cls.expected.add(("planning_settlements.csv", n + 1, prep.HEADERS["planning_settlements.csv"][column]
                              if column != 3 else "settlement_date"))
            cls.expected.add(("planning_records.csv", plan_line[pid], "status"))
            if column != 1:
                cls.expected.add(("transactions.csv", by_id[rid] + 1, "source_record_id"))

        settlement(1, 1, "CHS-GEN-2022-9999")
        settlement(2, 0, "CHS-PC-9999")
        settlement(3, 3, str(cents(settlements[3][3]) // 100 + 7) + ".00")

        # Planning records: unknown kind, a status with no settlement, an impossible date.
        open_plans = [i for i, p in enumerate(plans) if i and p[7] in ("Planned", "Cancelled")]
        plans[open_plans[0]][1] = "loan"
        cls.expected.add(("planning_records.csv", open_plans[0] + 1, "kind"))
        plans[open_plans[1]][7:9] = ["Completed" if plans[open_plans[1]][1] == "commitment" else "Received",
                                     "2025-12-30"]
        cls.expected.add(("planning_records.csv", open_plans[1] + 1, "status"))
        plans[open_plans[2]][6] = "2025-02-29"
        cls.expected.add(("planning_records.csv", open_plans[2] + 1, "known_date"))

        cls.tmp = tempfile.TemporaryDirectory()
        folder = copy_dataset(Path(cls.tmp.name))
        for name, data in (("transactions.csv", rows), ("transfer_groups.csv", groups),
                           ("planning_settlements.csv", settlements), ("planning_records.csv", plans)):
            write(folder, name, data)
        cls.rows = rows
        cls.p = prep.prepare(folder, verify_identity=False)

    @classmethod
    def tearDownClass(cls):
        cls.tmp.cleanup()

    def test_every_broken_record_is_reported_with_line_and_reason(self):
        found = {(i["file"], i["line"], i["field"]) for i in self.p.issues}
        self.assertEqual(self.expected - found, set())
        self.assertTrue(all(i["reason"] for i in self.p.issues))
        self.assertFalse(self.p.conforms)

    def test_no_row_is_silently_used_or_dropped(self):
        flagged = {i["line"] for i in self.p.issues if i["file"] == "transactions.csv"}
        used = {r["line"] for r in self.p.ledger.values()}
        self.assertEqual(flagged & used, set())
        self.assertEqual(flagged | used, set(range(2, len(self.rows) + 1)))
        self.assertEqual({line for f, line, _ in self.expected if f == "transactions.csv"} - flagged, set())
        counts = self.p.file_counts["transactions.csv"]
        self.assertEqual((counts["rows"], counts["valid"], counts["invalid"]),
                         (len(self.rows) - 1, len(used), len(flagged)))

    def test_excluded_rows_do_not_reach_the_prepared_series(self):
        self.assertEqual(sum(d["net"] for d in self.p.daily),
                         sum(r["signed"] for r in self.p.ledger.values()))
        self.assertTrue(any(c["result"] == "MISMATCH" for c in self.p.reconciliation))
        settled = {s["source_record_id"] for s in self.p.settlements.values()}
        self.assertTrue(settled <= set(self.p.ledger))
        legs = {g[k] for g in self.p.transfer_groups.values() for k in ("outflow", "inflow")}
        self.assertTrue(legs <= set(self.p.ledger))
        self.assertTrue(all(r["category"] != "Internal transfer" or r["source_record_id"] in legs
                            for r in self.p.ledger.values()))


if __name__ == "__main__":
    unittest.main()
