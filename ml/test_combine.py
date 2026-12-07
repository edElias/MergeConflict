"""MER-65: Checks for the ML-03 combined forecast (ml/combine.py).

    .venv/bin/python ml/test_combine.py
"""

import contextlib
import copy
import io
import csv
import datetime as dt
import hashlib
import json
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "ml"))
sys.dont_write_bytecode = True
import combine  # noqa: E402
import model  # noqa: E402
import prepare as prep  # noqa: E402
from test_prepare import raw, truncate, write  # noqa: E402

DAY = dt.timedelta(1)
D = dt.date.fromisoformat
# Every 7th day from the start of coverage to the last origin with 30 days of outcomes.
ORIGINS = [prep.TRAIN_OUTCOMES_START + 7 * n * DAY for n in range(205)] + [prep.DEMO_ORIGIN, prep.FINAL_ORIGIN_END]


def raw_planning():
    with open(prep.DATASET_DIR / "planning_records.csv", newline="", encoding="utf-8") as f:
        return list(csv.DictReader(f))


def cents(text):
    whole, _, frac = text.partition(".")
    return int(whole) * 100 + int((frac + "00")[:2])


class CombinedForecastTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.p = prep.prepare()
        cls.m = model.load_model()
        cls.plans = raw_planning()

    # ------------------------------------------------------------ the saved forecast

    def test_saved_file_is_the_current_combination_and_valid(self):
        doc = json.loads(combine.FORECAST_FILE.read_text(encoding="utf-8"))
        self.assertEqual(combine.check_document(doc), [])
        self.assertRegex(doc["generated_at"], r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$")
        fresh = combine.forecast_document(self.m, self.p, prep.DEMO_ORIGIN, doc["generated_at"])
        self.assertEqual(json.dumps(doc), json.dumps(fresh))  # same content and key order
        self.assertEqual((doc["scenario"], doc["simulated"], doc["reference_date"]),
                         ("cedar-hollow-demo", True, "2025-10-31"))
        self.assertEqual(doc["model"]["artifact_sha256"], self.m.record["artifact"]["sha256"])

    def test_demo_forecast_values(self):
        c = combine.combine(self.p, self.m, prep.DEMO_ORIGIN)
        self.assertEqual(c["starting_cash"], 2126016002)
        self.assertEqual([(r["planning_id"], r["week"]) for r in c["known_items"]],
                         [("CHS-PI-0180", 2), ("CHS-PC-0186", 3), ("CHS-PC-0170", 3), ("CHS-PC-0191", 3),
                          ("CHS-PI-0204", 4), ("CHS-PI-0205", 4)])
        self.assertEqual([r["planning_id"] for r in c["overdue_items"]], ["CHS-PC-0190"])
        weeks = c["weeks"]
        self.assertEqual([w["days"] for w in weeks], [7, 7, 7, 7, 2])
        self.assertEqual([(w["known_inflows"], w["known_outflows"]) for w in weeks],
                         [(0, 0), (250000000, 0), (0, 70702381), (30365813, 0), (0, 0)])
        self.assertEqual([w["ml_estimated_net"] for w in weeks], [-18404896, 151467650, 4323977, 16698305, 0])
        self.assertEqual(weeks[-1]["ending_balance_known_only"], 2126016002 + 250000000 - 70702381 + 30365813)
        self.assertEqual(weeks[-1]["ending_balance_with_ml"],
                         weeks[-1]["ending_balance_known_only"] + sum(w["ml_estimated_net"] for w in weeks))
        self.assertEqual([(w["ending_balance_with_ml_lower"], w["ending_balance_with_ml_upper"]) for w in weeks],
                         [(2093404055, 2122321647), (2486138898, 2531439060), (2411104210, 2472396933),
                          (2451467588, 2534444412), (2451300025, 2538091890)])

    def test_ending_balance_range_is_the_cumulative_interval_around_it(self):
        offsets = self.m.cumulative["offsets_cents"]
        for origin in ORIGINS:
            weeks = combine.combine(self.p, self.m, origin)["weeks"]
            for w in weeks:
                low, high = offsets[str(w["week"])]
                self.assertEqual((w["ending_balance_with_ml_lower"], w["ending_balance_with_ml_upper"]),
                                 (w["ending_balance_with_ml"] + low, w["ending_balance_with_ml"] + high), origin)
                self.assertLessEqual(w["ending_balance_with_ml_lower"], w["ending_balance_with_ml"])
                self.assertLessEqual(w["ending_balance_with_ml"], w["ending_balance_with_ml_upper"])
        doc = combine.forecast_document(self.m, self.p, prep.DEMO_ORIGIN, "2026-01-01T00:00:00Z")
        self.assertEqual(doc["schema_version"], "1.1")
        self.assertEqual(list(doc["weeks"][0])[-3:], ["ending_balance_with_ml", "ending_balance_with_ml_lower",
                                                     "ending_balance_with_ml_upper"])
        self.assertEqual(list(doc["totals"])[-3:], list(doc["weeks"][0])[-3:])
        for k in ("ending_balance_with_ml_lower", "ending_balance_with_ml_upper"):
            self.assertEqual(doc["totals"][k], doc["weeks"][4][k])
        self.assertEqual((doc["totals"]["ending_balance_with_ml_lower"], doc["totals"]["ending_balance_with_ml_upper"]),
                         ("24513000.25", "25380918.90"))

    def test_rerunning_reproduces_identical_content(self):
        a = combine.forecast_document(self.m, self.p, prep.DEMO_ORIGIN, "2026-01-01T00:00:00Z")
        b = combine.forecast_document(self.m, prep.prepare(), prep.DEMO_ORIGIN, "2026-01-01T00:00:00Z")
        self.assertEqual(json.dumps(a), json.dumps(b))

    # ------------------------------------------------------------ eligibility and double counting

    def test_every_eligible_record_is_counted_once_in_its_own_week(self):
        """Recomputed from the raw CSV, independently of prepare.as_of."""
        for origin in ORIGINS:
            c = combine.combine(self.p, self.m, origin)
            t = str(origin)
            open_at_t = [r for r in self.plans if r["known_date"] <= t and (r["status_date"] == "" or r["status_date"] > t)]
            in_window = {r["planning_id"]: r for r in open_at_t if t < r["effective_date"] <= str(origin + 30 * DAY)}
            overdue = {r["planning_id"] for r in open_at_t if r["effective_date"] <= t}
            ids = [r["planning_id"] for r in c["known_items"]]
            self.assertEqual(len(ids), len(set(ids)), origin)
            self.assertEqual(set(ids), set(in_window), origin)
            self.assertEqual({r["planning_id"] for r in c["overdue_items"]}, overdue, origin)
            for r in c["known_items"]:
                first, last = prep.horizon_groups(origin)[r["week"] - 1]
                self.assertTrue(first <= r["effective_date"] <= last, (origin, r["planning_id"]))
                self.assertEqual(r["scheduled_amount"], cents(in_window[r["planning_id"]]["scheduled_amount"]))
            week_of = {r["planning_id"]: r["week"] for r in c["known_items"]}
            for w in c["weeks"]:
                mine = [in_window[i] for i in ids if week_of[i] == w["week"]]
                self.assertEqual(w["known_inflows"], sum(cents(r["scheduled_amount"]) for r in mine
                                                         if r["kind"] == "expected_inflow"), origin)
                self.assertEqual(w["known_outflows"], sum(cents(r["scheduled_amount"]) for r in mine
                                                          if r["kind"] == "commitment"), origin)

    def test_completed_received_and_cancelled_records_contribute_nothing(self):
        """Records closed before their effective date: counted the day before they closed, not on that day."""
        seen = set()
        for r in self.plans:
            if not r["status_date"] or r["status_date"] >= r["effective_date"]:
                continue
            closed, effective = D(r["status_date"]), D(r["effective_date"])
            after = combine.combine(self.p, self.m, closed)
            self.assertNotIn(r["planning_id"], [i["planning_id"] for i in after["known_items"] + after["overdue_items"]])
            if D(r["known_date"]) < closed and effective <= closed - DAY + 30 * DAY:
                before = combine.combine(self.p, self.m, closed - DAY)
                self.assertIn(r["planning_id"], [i["planning_id"] for i in before["known_items"]])
                seen.add(r["status"])
        self.assertEqual(seen, {"Completed", "Received", "Cancelled"})

    def test_a_record_cancelled_by_the_origin_drops_out_of_its_week(self):
        origin = prep.DEMO_ORIGIN
        with tempfile.TemporaryDirectory() as tmp:
            folder = truncate(Path(tmp), origin)
            rows = raw("planning_records.csv", folder)
            next(r for r in rows if r[0] == "CHS-PI-0180")[7:9] = ["Cancelled", "2025-10-30"]
            write(folder, "planning_records.csv", rows)
            cut = prep.prepare(folder, verify_identity=False)
        self.assertEqual(cut.issues, [])
        c = combine.combine(cut, self.m, origin)
        self.assertEqual(c["weeks"][1]["known_inflows"], 0)
        self.assertNotIn("CHS-PI-0180", [r["planning_id"] for r in c["known_items"] + c["overdue_items"]])

    def test_draft_or_unknown_records_contribute_nothing(self):
        """Draft is not a valid status, so prepare reports the row and leaves it out (mechanism: validation);
        combine's own allow-list also drops any record whose kind is not commitment or expected_inflow."""
        origin = prep.DEMO_ORIGIN
        base = combine.combine(self.p, self.m, origin)
        with tempfile.TemporaryDirectory() as tmp:
            folder = truncate(Path(tmp), origin)
            with open(folder / "planning_records.csv", "a", newline="", encoding="utf-8") as f:
                csv.writer(f, lineterminator="\n").writerows([
                    ["CHS-PC-0901", "commitment", "GEN", "Operating contracts", "900000.00", "2025-11-05",
                     "2025-10-01", "Draft", "", "Draft contract"],
                    ["CHS-PI-0902", "draft_inflow", "GEN", "Local tax receipts", "800000.00", "2025-11-06",
                     "2025-10-01", "Expected", "", "Draft inflow"]])
            cut = prep.prepare(folder, verify_identity=False)
        self.assertEqual({(i["record_id"], i["field"]) for i in cut.issues},
                         {("CHS-PC-0901", "status"), ("CHS-PI-0902", "kind")})
        self.assertEqual(combine.combine(cut, self.m, origin), base)
        known = prep.as_of(self.p, origin)
        draft = dict(known["open_planning"][1], planning_id="CHS-PC-0903", kind="draft", scheduled_amount=10 ** 9)
        known["open_planning"].append(draft)
        self.assertEqual(combine._combine(known, model.predict(self.m, self.p, origin)), base)

    def test_known_settled_and_residual_partition_posted_movement(self):
        """Accounting identity in cents: actual cash at each week end = starting cash + known-settled
        movement + residual movement, with known-settled recomputed from the raw settlement file."""
        with open(prep.DATASET_DIR / "planning_settlements.csv", newline="", encoding="utf-8") as f:
            settled = list(csv.DictReader(f))
        known_on = {r["planning_id"]: r["known_date"] for r in self.plans}
        signs = {r["planning_id"]: (1 if r["kind"] == "expected_inflow" else -1) for r in self.plans}
        for origin in ORIGINS:
            start = combine.combine(self.p, self.m, origin)["starting_cash"]
            self.assertEqual(start, self.p.daily[(origin - self.p.coverage_start).days]["closing_cash"])
            cash = start
            for (first, last), out in zip(prep.horizon_groups(origin), prep.outcomes(self.p, origin)):
                known = sum(signs[s["planning_id"]] * cents(s["settled_amount"]) for s in settled
                            if str(first) <= s["settlement_date"] <= str(last) and known_on[s["planning_id"]] <= str(origin))
                self.assertEqual(out["known_settled_net"], known, origin)
                cash += known + out["residual_net"]
                self.assertEqual(cash, self.p.daily[(last - self.p.coverage_start).days]["closing_cash"], origin)

    def test_nothing_after_the_origin_is_used(self):
        for origin in (dt.date(2023, 6, 30), prep.FINAL_ORIGIN_START, prep.DEMO_ORIGIN):
            with tempfile.TemporaryDirectory() as tmp:
                cut = prep.prepare(truncate(Path(tmp), origin), verify_identity=False)
            self.assertEqual(cut.issues, [], origin)
            self.assertEqual(combine.combine(cut, self.m, origin), combine.combine(self.p, self.m, origin), origin)

    # ------------------------------------------------------------ read-only

    def test_a_run_never_changes_posted_cash_or_its_inputs(self):
        folders = [prep.DATASET_DIR, prep.PREPARED_DIR, model.MODEL_DIR, combine.FORECAST_DIR]
        files = [f for d in folders for f in sorted(d.iterdir())] + [p for p in [ROOT / "data" / "app.sqlite"] if p.exists()]

        def hashes():
            return {str(f): hashlib.sha256(f.read_bytes()).hexdigest() for f in files}

        before, daily = hashes(), copy.deepcopy(self.p.daily)
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp) / "forecast.json"
            with contextlib.redirect_stdout(io.StringIO()):
                self.assertEqual(combine.main(["combine.py", "2025-08-15", str(out)]), 0)
            self.assertNotIn(b"\r", out.read_bytes())
            self.assertEqual(combine.check_document(json.loads(out.read_text(encoding="utf-8"))), [])
        combine.forecast_document(self.m, self.p, prep.DEMO_ORIGIN, "2026-01-01T00:00:00Z")
        self.assertEqual(hashes(), before)
        self.assertEqual(self.p.daily, daily)

    # ------------------------------------------------------------ the self-check

    def test_the_self_check_enforces_every_contract_rule(self):
        good = combine.forecast_document(self.m, self.p, prep.DEMO_ORIGIN, "2026-01-01T00:00:00Z")
        self.assertEqual(combine.check_document(good), [])

        def broken(change):
            doc = copy.deepcopy(good)
            change(doc)
            return combine.check_document(doc)

        def put(path, value):
            def change(doc):
                *keys, last = path
                target = doc
                for k in keys:
                    target = target[k]
                target[last] = value
            return change

        def add_cent(path):
            def change(doc):
                *keys, last = path
                target = doc
                for k in keys:
                    target = target[k]
                target[last] = combine._money(combine._cents(target[last], last) + 1)
            return change

        cases = {
            "extra top-level key": lambda d: d.update(per_fund={}),
            "missing key": lambda d: d.pop("totals"),
            "rule 1 schema_version": put(["schema_version"], "1.0"),
            "rule 1 document": put(["document"], "civicfunds.forecast"),
            "rule 2 simulated as string": put(["simulated"], "true"),
            "rule 2 empty scenario": put(["scenario"], ""),
            "rule 2 currency": put(["currency"], "EUR"),
            "rule 3 horizon_days": put(["horizon_days"], 31),
            "rule 3 horizon_days as string": put(["horizon_days"], "30"),
            "rule 3 reference_date": put(["reference_date"], "2025-02-30"),
            "rule 4 four weeks": lambda d: d["weeks"].pop(),
            "rule 4 gap between weeks": put(["weeks", 2, "first_day"], "2025-11-16"),
            "rule 4 days": put(["weeks", 4, "days"], 3),
            "rule 5 interval": put(["weeks", 0, "ml_estimated_net_lower"], "-36943.54"),
            "rule 5 range lower": put(["weeks", 1, "ending_balance_with_ml_lower"], "25090787.57"),
            "rule 5 range upper": put(["weeks", 4, "ending_balance_with_ml_upper"], "24897644.69"),
            "missing range key": lambda d: d["weeks"][2].pop("ending_balance_with_ml_upper"),
            "missing total range key": lambda d: d["totals"].pop("ending_balance_with_ml_lower"),
            "rule 6 kind": put(["known_items", 0, "kind"], "draft"),
            "rule 6 duplicate id": put(["overdue_items", 0, "planning_id"], "CHS-PI-0180"),
            "rule 6 wrong week": put(["known_items", 0, "week"], 3),
            "rule 6 overdue after reference": put(["overdue_items", 0, "effective_date"], "2025-11-01"),
            "rule 7 known_inflows": add_cent(["weeks", 1, "known_inflows"]),
            "rule 7 known_outflows": add_cent(["weeks", 2, "known_outflows"]),
            "rule 7 item amount": add_cent(["known_items", 5, "amount"]),
            "rule 7 known-only balance": add_cent(["weeks", 3, "ending_balance_known_only"]),
            "rule 7 with-ML balance": add_cent(["weeks", 2, "ending_balance_with_ml"]),
            "rule 7 ML net": add_cent(["weeks", 3, "ml_estimated_net"]),
            "rule 7 starting cash": add_cent(["starting_cash"]),
            "rule 7 totals": add_cent(["totals", "ml_estimated_net"]),
            "rule 7 total ending": add_cent(["totals", "ending_balance_with_ml"]),
            "rule 7 total range lower": add_cent(["totals", "ending_balance_with_ml_lower"]),
            "rule 7 total range upper": add_cent(["totals", "ending_balance_with_ml_upper"]),
            "rule 7 overdue counted": lambda d: d["totals"].update(
                known_outflows=combine._money(cents(d["totals"]["known_outflows"]) + 49761905)),
            "rule 8 sha": put(["model", "artifact_sha256"], "F" * 64),
            "rule 8 coverage": put(["model", "interval_nominal_coverage"], 0.8),
            "money as number": put(["starting_cash"], 21260160.02),
            "money with one decimal": put(["totals", "known_inflows"], "2803658.1"),
            "negative zero": put(["weeks", 4, "ml_estimated_net"], "-0.00"),
            "generated_at": put(["generated_at"], "2026-01-01 00:00:00"),
        }
        for name, change in cases.items():
            self.assertNotEqual(broken(change), [], name)

    def test_check_command_reports_the_saved_file_valid(self):
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(combine.main(["combine.py", "check"]), 0)


if __name__ == "__main__":
    unittest.main()
