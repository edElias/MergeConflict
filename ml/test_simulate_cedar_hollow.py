"""MER-62: Checks for the Cedar Hollow 2022-2025 simulated history.

    python3 ml/test_simulate_cedar_hollow.py
"""

import csv
import hashlib
import json
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
from collections import Counter, defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "ml"))
sys.dont_write_bytecode = True
import simulate_cedar_hollow as sim  # noqa: E402

DATA = ROOT / "data" / "simulation" / "cedar_hollow"


def read(name, folder=DATA):
    with open(folder / name, newline="", encoding="utf-8") as f:
        return list(csv.DictReader(f))


def cents(amount):
    whole, _, frac = amount.partition(".")
    return int(whole) * 100 + int((frac + "00")[:2])


def php_list(const):
    source = (ROOT / "scripts" / "seed_contract.php").read_text()
    body = re.search(r"const " + const + r" = \[(.*?)\];", source, re.S).group(1)
    return re.findall(r"'([^']+)'", body)


class SimulationTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.funds = read("funds.csv")
        cls.rows = read("transactions.csv")
        cls.by_id = {r["source_record_id"]: r for r in cls.rows}
        cls.manifest = json.loads((DATA / "manifest.json").read_text())

    def test_regenerating_reproduces_the_committed_files(self):
        with tempfile.TemporaryDirectory() as a, tempfile.TemporaryDirectory() as b:
            sim.main(["", a])
            sim.main(["", b])
            names = sorted(p.name for p in Path(a).iterdir())
            self.assertEqual(names, sorted(p.name for p in Path(b).iterdir()))
            committed = sorted(p.name for p in DATA.iterdir() if p.name != "README.md")
            self.assertEqual(names, committed)
            for name in names:
                first = (Path(a) / name).read_bytes()
                self.assertEqual(first, (Path(b) / name).read_bytes(), name)
                self.assertEqual(first, (DATA / name).read_bytes(), f"{name} is out of date: rerun the generator")

    def test_manifest_hashes_and_context(self):
        for name, info in self.manifest["files"].items():
            text = (DATA / name).read_bytes()
            self.assertEqual(hashlib.sha256(text).hexdigest(), info["sha256"], name)
            self.assertEqual(text.count(b"\n") - 1, info["rows"], name)
        context = self.manifest["context"]
        self.assertEqual(context["source_namespace"], "cedar-hollow-sim-v1")
        self.assertEqual((context["currency"], context["timezone"]), ("USD", "America/Chicago"))
        self.assertTrue(self.manifest["dataset"]["simulated"])
        self.assertEqual(self.manifest["counts"]["transactions"], len(self.rows))

    def test_funds_and_openings(self):
        fixture = read("funds.csv", ROOT / "data" / "seed" / "cedar_hollow")
        self.assertEqual([(f["fund_id"], f["fund_name"]) for f in self.funds],
                         [(f["fund_id"], f["fund_name"]) for f in fixture])
        self.assertEqual([f["fund_id"] for f in self.funds], ["GEN", "CAP", "WTR", "TRN", "GRT", "PRK"])
        self.assertTrue(all(f["opening_balance_date"] == "2022-01-01" for f in self.funds))
        self.assertEqual(sum(cents(f["opening_balance"]) for f in self.funds), 1_875_000_000)

    def test_ledger_shape_and_dates(self):
        with open(DATA / "transactions.csv", encoding="utf-8") as f:
            self.assertEqual(f.readline().strip(),
                             "source_record_id,transaction_date,fund_id,transaction_type,amount,category,description")
        dates = [r["transaction_date"] for r in self.rows]
        self.assertGreaterEqual(min(dates), "2022-01-01")
        self.assertLessEqual(max(dates), "2025-12-31")
        seen = {(r["fund_id"], r["transaction_date"][:4], r["transaction_type"]) for r in self.rows}
        for fund in ("GEN", "CAP", "WTR", "TRN", "GRT", "PRK"):
            for year in ("2022", "2023", "2024", "2025"):
                for kind in ("inflow", "outflow"):
                    self.assertIn((fund, year, kind), seen)

    def test_source_record_ids(self):
        ids = [r["source_record_id"] for r in self.rows]
        self.assertEqual(len(ids), len(set(ids)))
        for i in ids:
            self.assertRegex(i, r"^CHS-(GEN|CAP|WTR|TRN|GRT|PRK)-20(22|23|24|25)-\d{4}$")
            self.assertLessEqual(len(i), 40)
        fixture_ids = {r["source_record_id"] for name in ("transactions.csv", "importer_sample.csv", "test_cases.csv")
                       for r in read(name, ROOT / "data" / "seed" / "cedar_hollow")}
        self.assertFalse(fixture_ids & set(ids))

    def test_exactly_the_17_phase2b_categories(self):
        used = {r["category"] for r in self.rows}
        register = read("category_register.csv")
        self.assertEqual(len(register), 17)
        self.assertEqual(used, set(php_list("PHASE2B_CATEGORIES")))
        self.assertEqual(used, {r["phase2b_name"] for r in register})
        self.assertFalse(used & set(php_list("SEED_CATEGORIES")))
        self.assertTrue(all(r["mapping_status"] == "proposed — pending team review" for r in register))
        direction = {r["phase2b_name"]: r["typical_direction"] for r in register}
        for r in self.rows:
            if direction[r["category"]] != "paired inflow/outflow":
                self.assertEqual(r["transaction_type"], direction[r["category"]], r["source_record_id"])

    def test_expected_balances_reconcile(self):
        movement = defaultdict(int)
        totals = defaultdict(int)
        for r in self.rows:
            signed = cents(r["amount"]) * (1 if r["transaction_type"] == "inflow" else -1)
            totals[r["fund_id"], r["transaction_type"]] += cents(r["amount"])
            for column in ("2022_12_31", "2023_12_31", "2024_12_31", "2025_10_31", "2025_12_31"):
                if r["transaction_date"] <= column.replace("_", "-"):
                    movement[r["fund_id"], column] += signed
        openings = {f["fund_id"]: cents(f["opening_balance"]) for f in self.funds}
        expected = read("expected_balances.csv")
        self.assertEqual(len(expected), 6)
        for e in expected:
            fund = e["fund_id"]
            self.assertEqual(cents(e["opening_balance_2022_01_01"]), openings[fund])
            for column in ("2022_12_31", "2023_12_31", "2024_12_31", "2025_10_31", "2025_12_31"):
                self.assertEqual(cents(e["balance_" + column]), openings[fund] + movement[fund, column], (fund, column))
            self.assertEqual(cents(e["total_inflows"]), totals[fund, "inflow"])
            self.assertEqual(cents(e["total_outflows"]), totals[fund, "outflow"])

    def test_no_fund_ends_a_day_below_zero(self):
        balance = {f["fund_id"]: cents(f["opening_balance"]) for f in self.funds}
        by_date = defaultdict(list)
        for r in self.rows:
            by_date[r["transaction_date"]].append(r)
        for day in sorted(by_date):
            for r in by_date[day]:
                balance[r["fund_id"]] += cents(r["amount"]) * (1 if r["transaction_type"] == "inflow" else -1)
            self.assertTrue(all(v >= 0 for v in balance.values()), day)

    def test_transfers_are_complete_pairs_that_net_to_zero(self):
        groups = read("transfer_groups.csv")
        legs = Counter()
        for g in groups:
            out, into = self.by_id[g["outflow_source_record_id"]], self.by_id[g["inflow_source_record_id"]]
            self.assertEqual((out["transaction_type"], into["transaction_type"]), ("outflow", "inflow"))
            self.assertEqual((out["fund_id"], into["fund_id"]), (g["source_fund_id"], g["destination_fund_id"]))
            self.assertNotEqual(out["fund_id"], into["fund_id"])
            self.assertEqual(out["transaction_date"], g["settlement_date"])
            self.assertEqual(into["transaction_date"], g["settlement_date"])
            self.assertEqual(out["amount"], g["amount"])
            self.assertEqual(into["amount"], g["amount"])
            legs.update([out["source_record_id"], into["source_record_id"]])
        transfer_rows = {r["source_record_id"] for r in self.rows if r["category"] == "Internal transfer"}
        self.assertEqual(set(legs), transfer_rows)
        self.assertTrue(all(n == 1 for n in legs.values()))
        self.assertEqual(len({g["transfer_group_id"] for g in groups}), len(groups))
        net = sum(cents(self.by_id[i]["amount"]) * (1 if self.by_id[i]["transaction_type"] == "inflow" else -1)
                  for i in transfer_rows)
        self.assertEqual(net, 0)

    def test_planning_records_and_settlements(self):
        plans = {p["planning_id"]: p for p in read("planning_records.csv")}
        settlements = read("planning_settlements.csv")
        self.assertEqual(len({s["source_record_id"] for s in settlements}), len(settlements))
        settled = {}
        for s in settlements:
            plan, row = plans[s["planning_id"]], self.by_id[s["source_record_id"]]
            self.assertNotIn(s["planning_id"], settled)
            settled[s["planning_id"]] = row
            self.assertEqual((row["fund_id"], row["category"]), (plan["fund_id"], plan["category"]))
            self.assertEqual(row["transaction_type"], "outflow" if plan["kind"] == "commitment" else "inflow")
            self.assertEqual((row["transaction_date"], row["amount"]), (s["settlement_date"], s["settled_amount"]))
            self.assertEqual(plan["status_date"], row["transaction_date"])
            self.assertGreaterEqual(row["transaction_date"], plan["known_date"])
        for p in plans.values():
            self.assertIn(p["kind"], ("commitment", "expected_inflow"))
            self.assertLessEqual(p["known_date"], p["effective_date"])
            self.assertLessEqual(p["known_date"], "2025-12-31")
            done, open_ = ("Completed", "Planned") if p["kind"] == "commitment" else ("Received", "Expected")
            if p["planning_id"] in settled:
                self.assertEqual(p["status"], done)
            elif p["status"] == "Cancelled":
                self.assertTrue(p["known_date"] <= p["status_date"] <= p["effective_date"])
            else:
                self.assertEqual((p["status"], p["status_date"]), (open_, ""))
        self.assertTrue(any(p["status"] == "Cancelled" for p in plans.values()))
        slipped = sum(1 for i, row in settled.items() if row["transaction_date"] != plans[i]["effective_date"])
        differed = sum(1 for i, row in settled.items() if row["amount"] != plans[i]["scheduled_amount"])
        self.assertGreater(slipped, 0)
        self.assertGreater(differed, 0)

    @unittest.skipUnless(shutil.which("php"), "php is not on PATH")
    def test_contract_validator_accepts_every_row(self):
        result = subprocess.run(
            ["php", "scripts/validate_seed.php", "data/simulation/cedar_hollow/transactions.csv",
             "--source=cedar-hollow-sim-v1", "--profile=phase2b"],
            cwd=ROOT, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout)
        self.assertIn(f"{len(self.rows)} accepted, 0 rejected", result.stdout)


if __name__ == "__main__":
    unittest.main()
