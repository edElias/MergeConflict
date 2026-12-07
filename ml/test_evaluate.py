"""MER-69: Checks for the ML-06 evaluation (ml/evaluate.py).

    .venv/bin/python ml/test_evaluate.py
"""

import csv
import datetime as dt
import hashlib
import json
import sys
import tempfile
import unittest
from decimal import Decimal
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "ml"))
sys.dont_write_bytecode = True
import evaluate as ev  # noqa: E402
import model  # noqa: E402
import prepare as prep  # noqa: E402
from test_prepare import truncate  # noqa: E402

DAY = dt.timedelta(1)
CHECK_ORIGINS = (prep.FINAL_ORIGIN_START, dt.date(2025, 8, 15), dt.date(2025, 9, 30), prep.DEMO_ORIGIN,
                 dt.date(2025, 11, 14), prep.FINAL_ORIGIN_END)


class EvaluationTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.p = prep.prepare()
        cls.m = model.load_model()
        cls.results = ev.evaluate(cls.p, cls.m)

    def test_metric_code_reproduces_the_development_references(self):
        # The baselines and MAE definitions are the ones development used: rerun them on the development
        # origins and compare with the model record (the frozen model itself is in-sample there, so skip it).
        dev = ev.evaluate(self.p, self.m, model.origins("development"))
        recorded = {r["name"]: r for r in self.m.record["development"]["results"]}
        for name in ev.BASELINES:
            ours, theirs = dev["methods"][name], recorded[name]
            pairs = list(zip(ours["mae_by_group"], theirs["mae_by_group"])) + [
                (ours["mae_pooled"], theirs["mae_overall"]), (ours["rmse_pooled"], theirs["rmse_overall"]),
                (ours["mae_30_day_total"], theirs["mae_30_day_total"])]
            for a, b in pairs:
                self.assertLessEqual(abs(Decimal(a) - Decimal(b)), Decimal("0.01"), name)

    def test_baselines_equal_the_models_history_features(self):
        for origin in CHECK_ORIGINS:
            base, feats = ev.baselines(self.p, origin), model.features(self.p, origin)
            self.assertEqual(base["same_days_last_year"], [round(f["hist_same_days_last_year"] * 100) for f in feats])
            for ours, f in zip(base["mean_of_prior_years"], feats):
                self.assertAlmostEqual(ours, f["hist_mean_prior_years"] * 100, delta=0.5)
            self.assertEqual(base["zero"], [0] * 5)

    def test_baselines_and_predictions_ignore_everything_after_the_origin(self):
        for origin in CHECK_ORIGINS:
            with tempfile.TemporaryDirectory() as tmp:
                cut = prep.prepare(truncate(Path(tmp), origin), verify_identity=False)
                self.assertEqual(cut.issues, [], origin)
                self.assertEqual(ev.baselines(cut, origin), ev.baselines(self.p, origin), origin)
                self.assertEqual(model.predict(self.m, cut, origin), model.predict(self.m, self.p, origin), origin)

    def test_the_truncation_check_would_notice_a_change_on_or_before_the_origin(self):
        origin = prep.DEMO_ORIGIN
        with tempfile.TemporaryDirectory() as tmp:
            folder = truncate(Path(tmp), origin)
            lines = (folder / "transactions.csv").read_text(encoding="utf-8").splitlines()
            window = [str(origin + n * DAY - 364 * DAY) for n in range(1, 8)]  # last year's days for group 1
            settled = {line.split(",")[1] for line in (folder / "planning_settlements.csv").read_text().splitlines()}
            i = next(n for n, line in enumerate(lines) if line.split(",")[1] in window
                     and "Internal transfer" not in line and line.split(",")[0] not in settled)
            del lines[i]
            (folder / "transactions.csv").write_text("\n".join(lines) + "\n", encoding="utf-8")
            changed = prep.prepare(folder, verify_identity=False)
        self.assertNotEqual(ev.baselines(changed, origin)["same_days_last_year"][0],
                            ev.baselines(self.p, origin)["same_days_last_year"][0])

    def test_frozen_model_is_unchanged_and_trained_before_every_final_target(self):
        r = self.results
        on_disk = hashlib.sha256((model.MODEL_DIR / model.ARTIFACT).read_bytes()).hexdigest()
        self.assertEqual({r["model"]["artifact_sha256_before"], r["model"]["artifact_sha256_after"],
                          r["model"]["artifact_sha256_record"], on_disk}, {self.m.record["artifact"]["sha256"]})
        self.assertTrue(r["leakage"]["artifact_unchanged"])
        self.assertTrue(r["leakage"]["training_cutoff_before_first_target"])
        for origin in model.origins("final"):
            self.assertGreater(prep.horizon_groups(origin)[0][0], model.FIT_CUTOFF, origin)
        self.assertEqual(r["origins"]["count"], 154)
        self.assertEqual((r["origins"]["first_target_day"], r["origins"]["last_target_day"]), ("2025-07-02", "2025-12-31"))

    def test_committed_results_and_report_are_reproducible(self):
        committed = json.loads((ev.EVAL_DIR / ev.METRICS_FILE).read_text(encoding="utf-8"))
        self.assertEqual(json.loads(json.dumps(self.results)), committed)
        with open(ev.EVAL_DIR / ev.PER_ORIGIN_FILE, newline="", encoding="utf-8") as f:
            rows = list(csv.DictReader(f))
        fresh = [{k: str(v) for k, v in row.items()} for row in ev.per_origin_rows(self.p, self.m, model.origins("final"))]
        self.assertEqual(rows, fresh)
        report = ev.REPORT.read_text(encoding="utf-8").replace("\r\n", "\n")
        self.assertEqual(ev.render_report(committed).replace("\r\n", "\n"), report)
        self.assertNotIn("{{", report)

    def test_per_origin_csv_agrees_with_the_metrics(self):
        # Independent arithmetic (Decimal, from the CSV) for the headline numbers.
        with open(ev.EVAL_DIR / ev.PER_ORIGIN_FILE, newline="", encoding="utf-8") as f:
            rows = list(csv.DictReader(f))
        self.assertEqual(len(rows), 154 * 5)
        for name in ev.METHODS:
            errors = [Decimal(r["actual"]) - Decimal(r[name] if name != "model" else r["model"]) for r in rows]
            mae = sum(abs(e) for e in errors) / len(errors)
            self.assertLessEqual(abs(mae - Decimal(self.results["methods"][name]["mae_pooled"])), Decimal("0.01"))
            totals = {}
            for r, e in zip(rows, errors):
                totals[r["origin"]] = totals.get(r["origin"], 0) + e
            mae_total = sum(abs(t) for t in totals.values()) / len(totals)
            self.assertLessEqual(abs(mae_total - Decimal(self.results["methods"][name]["mae_30_day_total"])),
                                 Decimal("0.01"))
        inside = sum(int(r["inside_interval"]) for r in rows) / len(rows)
        self.assertAlmostEqual(inside, self.results["interval_coverage"]["overall"], delta=0.0005)

    def test_cumulative_range_coverage_agrees_with_the_csv(self):
        # Independent arithmetic from the per-origin CSV and the offsets file: running sums per origin.
        with open(ev.EVAL_DIR / ev.PER_ORIGIN_FILE, newline="", encoding="utf-8") as f:
            rows = list(csv.DictReader(f))
        offsets = json.loads((model.MODEL_DIR / model.CUMULATIVE).read_text(encoding="utf-8"))["offsets_cents"]
        inside, running = {g: [] for g in range(1, 6)}, {}
        for r in rows:
            err = running.get(r["origin"], 0) + (Decimal(r["actual"]) - Decimal(r["model"])) * 100
            running[r["origin"]] = err
            low, high = offsets[r["group"]]
            inside[int(r["group"])].append(low <= err <= high)
        cr = self.results["cumulative_range_coverage"]
        for g in range(1, 6):
            self.assertAlmostEqual(sum(inside[g]) / 154, cr["cumulative_residual"]["by_group_end"][g - 1], delta=0.0005)
        self.assertIn("measurement only", cr["note"])
        self.assertEqual(cr["development_in_sample"], self.m.cumulative["coverage_on_development_in_sample"]["by_group"])
        for block in ("cumulative_residual", "ending_balance"):
            for g in range(5):
                x = cr[block]
                self.assertAlmostEqual(x["by_group_end"][g] + x["below_lower"][g] + x["above_upper"][g], 1, delta=0.0015)

    def test_demo_and_non_overlapping_origins(self):
        demo = self.results["demo"]
        self.assertTrue(demo["forecast_file_matches_frozen_model"])
        self.assertEqual(demo["origin"], "2025-10-31")
        self.assertEqual([g["first_day"] for g in demo["groups"]],
                         ["2025-11-01", "2025-11-08", "2025-11-15", "2025-11-22", "2025-11-29"])
        actual = model.targets(self.p, prep.DEMO_ORIGIN)
        self.assertEqual(demo["cumulative"][4]["actual"], ev._d(sum(actual)))
        windows = [(o["targets"][0], o["targets"][1]) for o in self.results["non_overlapping_origins"]]
        self.assertEqual(len(windows), 6)
        for (_, last), (first, _) in zip(windows, windows[1:]):
            self.assertLess(last, first)  # the six 30-day windows do not overlap

    def test_post_hoc_candidate_is_labelled_and_was_not_chosen_on_final_scores(self):
        ph = self.results["post_hoc_sdly_candidate"]
        self.assertIn("not a clean holdout", ph["note"])
        self.assertFalse(ph["selected_on_development"])
        rows = ph["development"]["candidate_by_alpha"]
        self.assertEqual(ph["hyperparameters"], min(rows, key=lambda r: float(r["mae_overall"]))["hyperparameters"])
        self.assertEqual(ph["fit"]["cutoff_last_outcome_day"], self.m.record["training"]["cutoff_last_outcome_day"])
        self.assertLess(ph["fit"]["origins"], ph["fit"]["frozen_model_origins"])
        self.assertIn("not a clean holdout", ev.REPORT.read_text(encoding="utf-8"))

    def test_verdict_rule(self):
        self.assertEqual(ev._verdict(-5, [-9, -1]), "model better")
        self.assertEqual(ev._verdict(5, [1, 9]), "baseline better")
        self.assertEqual(ev._verdict(-5, [-9, 1]), "not distinguishable (model lower)")
        self.assertEqual(ev._verdict(5, [-1, 9]), "not distinguishable (baseline lower)")

    def test_accuracy_is_not_on_any_php_page(self):
        for path in (ROOT / "public").rglob("*"):
            if path.is_file() and path.suffix in (".php", ".js", ".html"):
                text = path.read_text(encoding="utf-8", errors="replace")
                self.assertNotIn("data/evaluation", text, path)
                self.assertNotIn("metrics.json", text, path)


if __name__ == "__main__":
    unittest.main()
