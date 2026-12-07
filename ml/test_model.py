"""MER-64: Checks for the ML-02 organization-wide model (ml/model.py).

    .venv/bin/python ml/test_model.py
"""

import datetime as dt
import hashlib
import json
import re
import shutil
import sys
import tempfile
import unittest
from pathlib import Path

import numpy as np
import sklearn

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "ml"))
sys.dont_write_bytecode = True
import model  # noqa: E402
import prepare as prep  # noqa: E402
from test_prepare import truncate  # noqa: E402

DAY = dt.timedelta(1)
DEMO_FILE = model.MODEL_DIR / f"ml_forecast_{prep.DEMO_ORIGIN}.json"
MONEY = re.compile(r"-?[0-9]+\.[0-9]{2}")


class FrozenModelTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.p = prep.prepare()
        cls.m = model.load_model()

    def test_artifact_matches_its_record_and_a_change_fails_loudly(self):
        record = self.m.record
        data = (model.MODEL_DIR / model.ARTIFACT).read_bytes()
        self.assertEqual(hashlib.sha256(data).hexdigest(), record["artifact"]["sha256"])
        with tempfile.TemporaryDirectory() as tmp:
            for name in (model.ARTIFACT, model.RECORD, model.CUMULATIVE):
                shutil.copy(model.MODEL_DIR / name, Path(tmp) / name)
            model.load_model(tmp)
            changed = json.loads(data)
            changed["coefficients"][0] += 1.0
            (Path(tmp) / model.ARTIFACT).write_text(json.dumps(changed, indent=2) + "\n")
            with self.assertRaises(model.ModelError):
                model.load_model(tmp)
            (Path(tmp) / model.ARTIFACT).unlink()
            with self.assertRaises(model.ModelError):
                model.load_model(tmp)

    def test_cumulative_interval_must_belong_to_the_artifact(self):
        self.assertEqual(self.m.cumulative["model_artifact_sha256"], self.m.record["artifact"]["sha256"])
        self.assertEqual(sorted(self.m.cumulative["offsets_cents"]), ["1", "2", "3", "4", "5"])
        with tempfile.TemporaryDirectory() as tmp:
            for name in (model.ARTIFACT, model.RECORD, model.CUMULATIVE):
                shutil.copy(model.MODEL_DIR / name, Path(tmp) / name)
            other = dict(self.m.cumulative, model_artifact_sha256="0" * 64)
            (Path(tmp) / model.CUMULATIVE).write_text(json.dumps(other, indent=2) + "\n")
            with self.assertRaises(model.ModelError):
                model.load_model(tmp)
            (Path(tmp) / model.CUMULATIVE).unlink()
            with self.assertRaises(model.ModelError):
                model.load_model(tmp)

    def test_record_retains_model_and_dataset_version(self):
        r = self.m.record
        self.assertEqual(r["model_version"], model.MODEL_VERSION)
        self.assertTrue(r["simulated_training_data"])
        self.assertEqual(r["dataset"]["dataset_version"], prep.DATASET_VERSION)
        self.assertEqual(r["dataset"]["inputs"], self.p.identity["inputs"])
        self.assertEqual(r["dataset"]["manifest_sha256"], self.p.identity["manifest_sha256"])
        self.assertEqual(r["preparation_version"], prep.PREPARATION_VERSION)
        self.assertEqual(r["libraries"], {"python": sys.version.split()[0], "numpy": np.__version__,
                                          "scikit-learn": sklearn.__version__})
        self.assertEqual(r["seed"], model.SEED)
        self.assertEqual(r["algorithm"]["feature_names"], self.m.artifact["feature_names"])
        self.assertEqual(r["training"]["cutoff_last_outcome_day"], "2025-07-01")
        names = {x["name"] for x in r["development"]["results"]}
        self.assertEqual(names, {c["name"] for c in model.CANDIDATES} | set(model.REFERENCES))
        self.assertIn("method", r["interval"])

    def test_same_days_last_year_candidate_was_compared_on_development_only(self):
        dev = self.m.record["development"]
        rows = [r for r in dev["results"] if r["name"] == "ridge_calendar_tax_days_sdly"]
        self.assertEqual(model.FEATURE_SETS[rows[0]["features"]],
                         model.CALENDAR + model.TAX_DAYS + ["hist_same_days_last_year"])
        self.assertEqual([r["hyperparameters"]["alpha"] for r in rows], [1.0, 10.0, 100.0])
        self.assertEqual({r["training_origins"] for r in rows}, {337})  # needs a full prior year
        self.assertIn("ridge_calendar_tax_days_sdly", dev["post_hoc_candidates"])
        self.assertEqual(dev["selected"]["name"], "ridge_calendar_tax_days")

    def test_training_is_reproducible(self):
        with tempfile.TemporaryDirectory() as tmp:
            model.train(self.p, tmp)
            for name in (model.ARTIFACT, model.RECORD, model.CUMULATIVE):
                self.assertEqual((Path(tmp) / name).read_bytes(), (model.MODEL_DIR / name).read_bytes(), name)

    def test_origin_periods_follow_the_chronology(self):
        counts = {period: len(model.origins(period)) for period in model.PERIODS}
        self.assertEqual(counts, {"train": 700, "development": 518, "fit": 1248, "final": 154})
        h = prep.HORIZON_DAYS * DAY
        self.assertEqual(model.origins("train")[-1] + h, prep.TRAIN_OUTCOMES_END)
        self.assertEqual(model.origins("fit")[-1] + h, dt.date(2025, 7, 1))
        self.assertGreater(model.origins("development")[0] + DAY, prep.TRAIN_OUTCOMES_END)
        self.assertGreater(model.origins("final")[0] + DAY, model.FIT_CUTOFF)
        self.assertEqual(model.origins("development")[-1], prep.DEV_ORIGIN_END)
        self.assertEqual(model.origins("final")[-1], prep.FINAL_ORIGIN_END)

    def test_no_training_example_extends_past_its_cutoff(self):
        for period, cutoff in (("train", model.TRAIN_CUTOFF), ("fit", model.FIT_CUTOFF)):
            for origin in model.origins(period):
                self.assertLessEqual(prep.horizon_groups(origin)[-1][1], cutoff, origin)
        training = self.m.record["training"]
        last = dt.date.fromisoformat(training["last_origin"])
        self.assertEqual(prep.horizon_groups(last)[-1][1], model.FIT_CUTOFF)
        self.assertEqual(training["origins"], len(model.origins("fit")))
        for row in self.m.record["development"]["results"]:
            if row["kind"] == "candidate":
                self.assertLessEqual(dt.date.fromisoformat(row["training_origin_range"][1]) + 30 * DAY,
                                     model.TRAIN_CUTOFF)
        late = model.origins("fit")[-1] + DAY
        cache = {late: (model.features(self.p, late), model.targets(self.p, late))}
        with self.assertRaises(ValueError):
            model._examples(cache, [late], ["business_days"], model.FIT_CUTOFF)

    def test_predictions_cover_thirty_days_in_five_groups(self):
        for origin in (prep.DEV_ORIGIN_START, prep.FINAL_ORIGIN_START, dt.date(2025, 8, 15), prep.DEMO_ORIGIN):
            result = model.predict(self.m, self.p, origin)
            self.assertEqual([(r["first_day"], r["last_day"]) for r in result], prep.horizon_groups(origin))
            self.assertEqual([r["days"] for r in result], [7, 7, 7, 7, 2])
            for r in result:
                for key in ("point", "lower", "upper"):
                    self.assertIsInstance(r[key], int)
                self.assertLessEqual(r["lower"], r["point"])
                self.assertLessEqual(r["point"], r["upper"])
            cumulative = 0
            for r in result:
                cumulative += r["point"]
                low, high = self.m.cumulative["offsets_cents"][str(r["group"])]
                self.assertEqual((r["cumulative_lower"], r["cumulative_upper"]), (cumulative + low, cumulative + high))
                self.assertLessEqual(r["cumulative_lower"], cumulative)
                self.assertLessEqual(cumulative, r["cumulative_upper"])

    def test_nothing_posts_on_non_business_days(self):
        # Why a group with no business days gets prediction 0 and interval [0, 0].
        for day in self.p.daily:
            if not model._business_day(day["date"]):
                self.assertEqual(day["transactions"], 0, day["date"])
        weekend = model.predict(self.m, self.p, prep.DEMO_ORIGIN)[4]
        self.assertEqual((weekend["point"], weekend["lower"], weekend["upper"]), (0, 0, 0))

    def test_demo_forecast_file_is_the_frozen_models_output(self):
        doc = json.loads(DEMO_FILE.read_text(encoding="utf-8"))
        self.assertEqual(doc, model.forecast_document(self.m, self.p, prep.DEMO_ORIGIN, doc["generated_at"]))
        self.assertRegex(doc["generated_at"], r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$")
        self.assertIs(doc["simulated_history"], True)
        self.assertEqual(doc["reference_date"], "2025-10-31")
        self.assertEqual((doc["model_version"], doc["dataset_version"]), (model.MODEL_VERSION, prep.DATASET_VERSION))
        self.assertEqual([(g["first_day"], g["last_day"]) for g in doc["groups"]],
                         [("2025-11-01", "2025-11-07"), ("2025-11-08", "2025-11-14"), ("2025-11-15", "2025-11-21"),
                          ("2025-11-22", "2025-11-28"), ("2025-11-29", "2025-11-30")])
        for g in doc["groups"]:
            for key in ("predicted_residual_net", "lower", "upper"):
                self.assertRegex(g[key], MONEY)

    def test_model_files_use_lf_line_endings(self):
        for path in model.MODEL_DIR.iterdir():
            self.assertNotIn(b"\r", path.read_bytes(), path.name)


class LeakageTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.p = prep.prepare()
        cls.m = model.load_model()

    def test_features_and_predictions_ignore_everything_after_the_origin(self):
        for origin in (dt.date(2022, 3, 15), dt.date(2023, 6, 30), prep.DEV_ORIGIN_END, prep.FINAL_ORIGIN_START,
                       prep.DEMO_ORIGIN, prep.FINAL_ORIGIN_END):
            with tempfile.TemporaryDirectory() as tmp:
                cut = prep.prepare(truncate(Path(tmp), origin), verify_identity=False)
                self.assertEqual(cut.issues, [], origin)
                self.assertEqual(model.features(cut, origin), model.features(self.p, origin), origin)
                self.assertEqual(model.predict(self.m, cut, origin), model.predict(self.m, self.p, origin), origin)
        self.assertIsNone(model.features(self.p, dt.date(2022, 3, 15))[0]["hist_same_days_last_year"])

    def test_the_check_would_notice_a_change_on_or_before_the_origin(self):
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
        self.assertNotEqual(model.features(changed, origin)[0]["hist_same_days_last_year"],
                            model.features(self.p, origin)[0]["hist_same_days_last_year"])


if __name__ == "__main__":
    unittest.main()
