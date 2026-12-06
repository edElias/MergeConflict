#!/usr/bin/env python3
"""MER-62: Generate the Cedar Hollow 2022-2025 simulated cash history (Phase 2B dataset).

    python3 ml/simulate_cedar_hollow.py              # writes data/simulation/cedar_hollow/
    python3 ml/simulate_cedar_hollow.py OUT_DIR      # writes somewhere else (used by the test)

Everything here is a documented assumption about a fictional city, not real public data.
See data/simulation/cedar_hollow/README.md for the patterns, the files, and the handoff
to ML-01.

Determinism: the only randomness is random.Random(SEED).random(), turned into amounts
with +, -, * and / only (no log/exp/pow), and money is kept in integer cents. Running it
again writes byte-identical files.
"""

import csv
import datetime as dt
import hashlib
import io
import json
import random
import sys
from pathlib import Path

GENERATOR_VERSION = "1.0.0"
DATASET_VERSION = "1.0.0"
SCENARIO = "cedar-hollow-2022-2025"
SEED = 62
SOURCE_NAMESPACE = "cedar-hollow-sim-v1"
START = dt.date(2022, 1, 1)
END = dt.date(2025, 12, 31)
YEARS = range(START.year, END.year + 1)
DEFAULT_OUT = Path(__file__).resolve().parent.parent / "data" / "simulation" / "cedar_hollow"

# Opening balances at start of day 2022-01-01, in cents. They total $18,750,000.00.
FUNDS = [
    ("GEN", "General Fund", 705_000_000),
    ("CAP", "Capital Projects Fund", 425_000_000),
    ("WTR", "Water Utility Fund", 360_000_000),
    ("TRN", "Transportation Fund", 165_000_000),
    ("GRT", "Grant Fund", 100_000_000),
    ("PRK", "Parks and Recreation Fund", 120_000_000),
]
FUND_ORDER = {code: i for i, (code, _, _) in enumerate(FUNDS)}

# Phase 2B canonical categories: code, name, typical direction, and the proposed contract
# v0.2 / CivicFunds category. The mapping is NOT approved (open item U02).
CATEGORIES = [
    ("R01", "Local tax receipts", "inflow", "Property taxes or Sales taxes (by description)"),
    ("R02", "Licenses and permits", "inflow", "Fees and permits"),
    ("R03", "Service fees and fines", "inflow", "Charges for services"),
    ("R04", "Water service collections", "inflow", "Utility charges"),
    ("R05", "Transportation distributions", "inflow", "Intergovernmental"),
    ("R06", "Recreation fees", "inflow", "Charges for services or Rentals (by description)"),
    ("R07", "Parking receipts", "inflow", "Charges for services"),
    ("R08", "Grant reimbursement", "inflow", "Grants"),
    ("R09", "Other nonrecurring receipts", "inflow", "Bond proceeds (bond draws); no v0.2 equivalent for other receipts"),
    ("E01", "Wages and benefits", "outflow", "Payroll"),
    ("E02", "Operating contracts", "outflow", "Contracted services"),
    ("E03", "Supplies and maintenance", "outflow", "Supplies or Repairs and maintenance (by description)"),
    ("E04", "Utility operations", "outflow", "Utilities or Treatment chemicals (by description)"),
    ("E05", "Capital milestones", "outflow", "Capital improvements or Engineering services (by description)"),
    ("E06", "Emergency response costs", "outflow", "Repairs and maintenance (no v0.2 equivalent)"),
    ("E07", "Program operations", "outflow", "Grant program costs"),
    ("T01", "Internal transfer", "paired inflow/outflow", "Transfers in (inflow leg) or Transfers out (outflow leg)"),
]
CATEGORY_NAME = {code: name for code, name, _, _ in CATEGORIES}
MAPPING_STATUS = "proposed — pending team review"
MAPPING_VERSION = "phase2b-v0.2-proposal-1"

MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August",
          "September", "October", "November", "December"]

# --- Assumptions (documented in the README) -----------------------------------------
PROPERTY_TAX_2022 = 4_650_000          # GEN, annual county distributions, +3.5%/yr
PROPERTY_TAX_SHARE = [.06, .03, .02, .05, .24, .06, .02, .02, .02, .06, .22, .20]
SALES_TAX_2022 = 2_750_000             # GEN, annual state remittances, +4%/yr
SALES_TAX_SHARE = [.075, .095, .072, .075, .082, .085, .087, .088, .086, .085, .083, .087]
PAYROLL_COLA = {2022: .04, 2023: .035, 2024: .03, 2025: .03}   # effective each July 1
WATER_COLLECTIONS_2022 = 5_000_000     # WTR, annual, before rate increases
WATER_RATE = {2022: 1.0, 2023: 1.05, 2024: 1.097, 2025: 1.141}  # January rate increases
WATER_DEMAND = [.92, .88, .86, .88, .95, 1.08, 1.22, 1.30, 1.20, 1.05, .92, .90]
FUEL_TAX_2022 = 1_300_000              # TRN, annual state motor fuel tax, +1.5%/yr
FUEL_TAX_SEASON = [.88, .86, .93, .98, 1.03, 1.08, 1.12, 1.12, 1.06, 1.00, .97, .97]
TRANSFERS = {  # T01 schedule: purpose -> (source, destination, amounts by year)
    "annual capital contribution": ("GEN", "CAP", {2022: 900_000, 2023: 950_000, 2024: 1_000_000, 2025: 1_000_000}),
    "payment in lieu of taxes": ("WTR", "GEN", {2022: 360_000, 2023: 375_000, 2024: 392_000, 2025: 410_000}),
    "quarterly operating subsidy": ("GEN", "PRK", {2022: 205_000, 2023: 211_000, 2024: 217_000, 2025: 224_000}),
}


def month_dates():
    for y in YEARS:
        for m in range(1, 13):
            yield y, m


def holidays():
    days = set()
    for y in range(START.year - 1, END.year + 2):
        for fixed in (dt.date(y, 1, 1), dt.date(y, 7, 4), dt.date(y, 12, 25)):
            if fixed.weekday() == 5:
                fixed -= dt.timedelta(days=1)
            elif fixed.weekday() == 6:
                fixed += dt.timedelta(days=1)
            days.add(fixed)
        nov1 = dt.date(y, 11, 1)
        days.add(nov1 + dt.timedelta(days=(3 - nov1.weekday()) % 7 + 21))  # Thanksgiving
    return days


HOLIDAYS = holidays()


def is_bday(d):
    return d.weekday() < 5 and d not in HOLIDAYS


def bday(d):
    """d, or the next business day."""
    while not is_bday(d):
        d += dt.timedelta(days=1)
    return d


def bday_before(d):
    while not is_bday(d):
        d -= dt.timedelta(days=1)
    return d


def nth_bday(y, m, n):
    d = bday(dt.date(y, m, 1))
    for _ in range(n - 1):
        d = bday(d + dt.timedelta(days=1))
    return d


def add_months(d, n):
    y, m = divmod(d.month - 1 + n, 12)
    return dt.date(d.year + y, m + 1, min(d.day, 28))


def weekdays(weekday):
    d = START + dt.timedelta(days=(weekday - START.weekday()) % 7)
    while d <= END:
        yield d
        d += dt.timedelta(days=7)


def growth(d, rate):
    """Linear year-over-year growth from 2022-01-01."""
    return 1 + rate * (d - START).days / 365.25


def cola(d):
    factor = 1.0
    for y, rate in PAYROLL_COLA.items():
        if d >= dt.date(y, 7, 1):
            factor *= 1 + rate
    return factor


def to_cents(x):
    return int(round(x * 100))


def money(cents):
    return f"{cents // 100}.{cents % 100:02d}"


class Simulation:
    def __init__(self):
        self.rng = random.Random(SEED)
        self.rows = []
        self.plans = []
        self.groups = []
        # Shared drivers: a monthly local-economy factor (AR(1)), summer heat and winter severity.
        self.econ, e = {}, 0.0
        for y, m in month_dates():
            e = 0.75 * e + 0.015 * self.z()
            self.econ[y, m] = 1 + e
        self.heat = {y: 1 + 0.07 * self.z() for y in YEARS}
        self.winter = {y: max(0.5, 1 + 0.3 * self.z()) for y in range(START.year, END.year + 2)}

    # --- randomness, from rng.random() only ---
    def u(self, a, b):
        return a + (b - a) * self.rng.random()

    def z(self):
        """Approximately standard normal (Irwin-Hall), in [-6, 6]."""
        return sum(self.rng.random() for _ in range(12)) - 6

    def noisy(self, x, sd):
        return x * max(0.2, 1 + sd * self.z())

    def chance(self, p):
        return self.rng.random() < p

    def skewed(self, lo, hi):
        """Right-skewed amount: most near lo, a few near hi."""
        r = self.rng.random()
        return lo + (hi - lo) * r * r * r

    def pick(self, items):
        return items[int(self.rng.random() * len(items))]

    def winter_of(self, d):
        return self.winter[d.year + 1 if d.month == 12 else d.year]

    # --- posting ---
    def post(self, d, fund, kind, amount_cents, code, description):
        """Adds a posted row, or returns None when it settles after the coverage end."""
        assert d >= START and is_bday(d), (d, description)
        assert amount_cents > 0, description
        if d > END:
            return None
        row = {"date": d, "fund": fund, "type": kind, "cents": amount_cents,
               "category": CATEGORY_NAME[code], "description": description, "seq": len(self.rows)}
        self.rows.append(row)
        return row

    def post_amount(self, d, fund, kind, dollars, code, description):
        return self.post(d, fund, kind, to_cents(dollars), code, description)

    def transfer(self, d, source, destination, dollars, purpose):
        names = dict((code, name) for code, name, _ in FUNDS)
        cents = to_cents(dollars)
        out = self.post(d, source, "outflow", cents, "T01", f"Transfer to {names[destination]}: {purpose}")
        into = self.post(d, destination, "inflow", cents, "T01", f"Transfer from {names[source]}: {purpose}")
        if out:
            self.groups.append({"date": d, "out": out, "in": into, "source": source,
                                "destination": destination, "cents": cents, "purpose": purpose})

    # --- planning records ---
    def plan(self, kind, fund, code, dollars, due, known, name):
        """A commitment or expected inflow, as recorded on `known` for settlement on `due`."""
        assert known <= due and known >= START
        if known > END:
            return None
        record = {"kind": kind, "fund": fund, "code": code, "cents": to_cents(dollars), "due": due,
                  "known": known, "name": name, "status_date": None, "row": None, "cancelled": False}
        self.plans.append(record)
        return record

    def settle(self, record, d, dollars=None):
        """Posts the row that settles a planning record (or leaves it open past the end)."""
        if record is None:
            return None
        assert d >= record["known"]
        kind = "outflow" if record["kind"] == "commitment" else "inflow"
        cents = record["cents"] if dollars is None else to_cents(dollars)
        row = self.post(d, record["fund"], kind, cents, record["code"], record["name"])
        if row:
            record["row"], record["status_date"] = row, d
        return row

    def cancel(self, record, d):
        if record is not None and d <= END:
            assert record["known"] <= d <= record["due"]
            record["cancelled"], record["status_date"] = True, d

    def slip(self, due):
        """Actual settlement date for a scheduled item: usually close, sometimes late."""
        r = self.rng.random()
        days = self.u(-4, 6) if r < 0.6 else self.u(7, 30) if r < 0.92 else self.u(31, 55)
        return bday(due + dt.timedelta(days=int(days)))

    def scheduled_payments(self, fund, code, name, label, award, first_due, count, total,
                           retainage_due=None, cancel_p=0.25):
        """A contract's payments as commitments known at award, then settled with slips.
        With probability cancel_p the work finishes early and the last payment is cancelled."""
        held = 0.05 if retainage_due else 0.0
        weights = [min(i + 1, count - i) for i in range(count)]   # triangular: ramp up, ramp down
        posted = []
        for i, w in enumerate(weights):
            due = bday(add_months(first_due, i))
            amount = round(total * (1 - held) * w / sum(weights), 2)
            record = self.plan("commitment", fund, code, amount, due, award, f"{name}, {label} {i + 1}")
            if i == count - 1 and self.chance(cancel_p):
                self.cancel(record, bday_before(due - dt.timedelta(days=int(self.u(3, 20)))))
                continue
            posted.append(self.settle(record, self.slip(due), self.noisy(amount, 0.08)))
        if retainage_due:
            record = self.plan("commitment", fund, code, round(total * held, 2), bday(retainage_due),
                               award, f"{name}, retainage release")
            posted.append(self.settle(record, self.slip(record["due"])))
        return [row for row in posted if row]

    def run(self):
        self.general()
        self.capital()
        self.water()
        self.transportation()
        self.grants()
        self.parks()
        self.emergencies()
        self.transfers()
        return self

    # --- funds -------------------------------------------------------------------------
    def payroll(self, fund, base, description="Payroll", extra=None):
        payday = dt.date(2022, 1, 7)
        while payday <= END:
            d = bday_before(payday)
            amount = self.noisy(base * cola(d), 0.012)
            if extra and extra[0](d):
                amount += self.noisy(extra[1] * cola(d), 0.06)
            self.post_amount(d, fund, "outflow", amount, "E01",
                             f"{description}, period ending {payday - dt.timedelta(days=7)}")
            payday += dt.timedelta(days=14)

    def daily_purchases(self, fund, p, lo, hi, items):
        d = START
        while d <= END:
            if is_bday(d) and self.chance(p):
                self.post_amount(d, fund, "outflow", self.skewed(lo, hi) * growth(d, 0.03), "E03", self.pick(items))
            d += dt.timedelta(days=1)

    def general(self):
        for y, m in month_dates():
            first, month = dt.date(y, m, 1), f"{MONTHS[m - 1]} {y}"
            prior = MONTHS[(m - 2) % 12]
            self.post_amount(nth_bday(y, m, 8), "GEN", "inflow",
                             self.noisy(PROPERTY_TAX_2022 * growth(first, 0.035) * PROPERTY_TAX_SHARE[m - 1], 0.05),
                             "R01", f"County property tax distribution, {month}")
            self.post_amount(nth_bday(y, m, 15), "GEN", "inflow",
                             self.noisy(SALES_TAX_2022 * growth(first, 0.04) * SALES_TAX_SHARE[m - 1] * self.econ[y, m], 0.03),
                             "R01", f"State sales tax remittance, {month}")
            self.post_amount(nth_bday(y, m, 4), "GEN", "inflow", self.noisy(21_500 * growth(first, 0.02), 0.12),
                             "R03", f"Municipal court fines and service fees, {prior}")
            self.post_amount(nth_bday(y, m, 1), "GEN", "outflow", self.noisy(52_000 * cola(first), 0.02),
                             "E01", f"Employee health insurance and pension contributions, {month}")
            self.post_amount(nth_bday(y, m, 10), "GEN", "outflow", 38_000 * (1 + 0.03 * (y - 2022)),
                             "E02", f"County emergency dispatch services, {month}")
            self.post_amount(nth_bday(y, m, 12), "GEN", "outflow", self.noisy(9_500 * growth(first, 0.03), 0.05),
                             "E02", f"Information technology and software services, {month}")
            self.post_amount(nth_bday(y, m, 16), "GEN", "outflow", self.skewed(3_000, 28_000),
                             "E02", f"Outside legal services, {prior}")
            self.post_amount(nth_bday(y, m, 6), "GEN", "outflow", self.noisy(13_500 * growth(first, 0.03), 0.15),
                             "E03", f"Fleet fuel and maintenance, {prior}")
            season = [1.35, 1.3, 1.05, .85, .8, 1.0, 1.25, 1.25, 1.0, .8, .95, 1.2][m - 1]
            self.post_amount(nth_bday(y, m, 18), "GEN", "outflow", self.noisy(20_000 * season * growth(first, 0.04), 0.06),
                             "E04", f"City Hall and public safety buildings electric and gas, {prior}")
        # Building permits: weekly deposits, busier in the construction season, plus a few large ones.
        permit_season = [.55, .6, .9, 1.15, 1.3, 1.3, 1.25, 1.2, 1.1, .95, .7, .55]
        for d in weekdays(3):
            if not is_bday(d):
                continue
            self.post_amount(d, "GEN", "inflow",
                             7_200 * permit_season[d.month - 1] * self.econ[d.year, d.month] * growth(d, 0.03) * self.u(0.5, 1.5),
                             "R02", f"Building permit fees, week of {d - dt.timedelta(days=3)}")
            if self.chance(0.05):
                self.post_amount(d, "GEN", "inflow", self.skewed(20_000, 95_000), "R02", "Commercial building permit fee")
            if d.month in (1, 2):
                self.post_amount(d, "GEN", "inflow", self.noisy(26_000 if d.month == 1 else 9_000, 0.2) * growth(d, 0.02),
                                 "R02", "Business license renewals")
        for y in YEARS:
            if self.chance(0.8):
                self.post_amount(nth_bday(y, 5, int(self.u(5, 18))), "GEN", "inflow", self.skewed(12_000, 70_000),
                                 "R09", f"Surplus vehicle and equipment auction proceeds, {y}")
            # Property and liability insurance renewal: quoted in June, paid in July.
            quote = self.noisy(285_000 * (1 + 0.07 * (y - 2022)), 0.03)
            record = self.plan("commitment", "GEN", "E02", round(quote, 2), nth_bday(y, 7, 11),
                               nth_bday(y, 6, int(self.u(1, 8))), f"Property and liability insurance premium, {y}-{y + 1}")
            self.settle(record, self.slip(record["due"]), quote * self.u(0.99, 1.02))
        self.payroll("GEN", 168_000)
        self.daily_purchases("GEN", 0.4, 350, 14_000, [
            "Office supplies", "Public safety equipment and supplies", "Building maintenance supplies",
            "Janitorial supplies", "Uniforms and protective gear", "HVAC service call", "Facility repair",
            "Small tools and equipment", "Printing and postage"])

    def capital(self):
        # Bond draws are expected inflows known when the bonds are priced (R09; no bond category in Phase 2B).
        for issue, known, draws in (
            ("2023 general obligation bond", dt.date(2023, 4, 12),
             [(dt.date(2023, 5, 17), 4_000_000), (dt.date(2023, 12, 13), 3_000_000), (dt.date(2024, 5, 15), 2_000_000)]),
            ("2025 general obligation bond", dt.date(2025, 4, 9),
             [(dt.date(2025, 5, 14), 3_500_000), (dt.date(2025, 11, 12), 2_500_000)]),
        ):
            for i, (due, amount) in enumerate(draws, 1):
                record = self.plan("expected_inflow", "CAP", "R09", amount, due, known, f"{issue} proceeds, draw {i}")
                self.settle(record, bday(due + dt.timedelta(days=int(self.u(0, 10)))))

        projects = [  # name, label, award, first payment, payments, contract, retainage release
            ("Main Street reconstruction", "pay application", dt.date(2022, 2, 15), dt.date(2022, 4, 20), 8, 3_150_000, dt.date(2023, 2, 15)),
            ("Fire Station 2 replacement design", "milestone", dt.date(2022, 5, 16), dt.date(2022, 7, 20), 5, 450_000, None),
            ("Fire Station 2 replacement", "pay application", dt.date(2023, 5, 22), dt.date(2023, 7, 20), 14, 6_800_000, dt.date(2024, 12, 16)),
            ("City Hall roof and HVAC", "pay application", dt.date(2024, 2, 26), dt.date(2024, 4, 22), 7, 1_400_000, dt.date(2024, 12, 9)),
            ("Public works facility expansion design", "milestone", dt.date(2024, 8, 19), dt.date(2024, 9, 20), 6, 380_000, None),
            ("Public works facility expansion", "pay application", dt.date(2025, 5, 19), dt.date(2025, 7, 21), 12, 5_500_000, dt.date(2026, 8, 17)),
        ]
        for name, label, award, first_due, count, total, retainage in projects:
            posted = self.scheduled_payments("CAP", "E05", name, label, award, first_due, count, total, retainage)
            if label == "pay application":  # Unscheduled change orders during construction.
                for k in range(1, 1 + int(self.u(1, 4))):
                    d = bday(first_due + dt.timedelta(days=int(self.u(30, 30 * count))))
                    self.post_amount(d, "CAP", "outflow", total * self.u(0.008, 0.035), "E05", f"{name}, change order {k}")
        # A design contract deferred by council after three milestones: the rest are cancelled.
        award = dt.date(2024, 1, 22)
        for i in range(5):
            due = bday(add_months(dt.date(2024, 3, 20), i))
            record = self.plan("commitment", "CAP", "E05", 32_000.0, due, award,
                               f"Downtown streetscape phase 2 design, milestone {i + 1}")
            if i < 3:
                self.settle(record, self.slip(due), self.noisy(32_000, 0.05))
            else:
                self.cancel(record, dt.date(2024, 6, 11))

    def water(self):
        demand_mean = sum(WATER_DEMAND) / 12
        for y, m in month_dates():
            first, month = dt.date(y, m, 1), f"{MONTHS[m - 1]} {y}"
            demand = WATER_DEMAND[m - 1] / demand_mean * (self.heat[y] if m in (7, 8, 9, 10) else 1)
            for cycle, n in (("north cycle", 3), ("south cycle", 13)):
                self.post_amount(nth_bday(y, m, n), "WTR", "inflow",
                                 self.noisy(WATER_COLLECTIONS_2022 / 24 * WATER_RATE[y] * demand * growth(first, 0.008), 0.03),
                                 "R04", f"Water billing collections, {cycle}, {month}")
            self.post_amount(nth_bday(y, m, 17), "WTR", "inflow", self.noisy(5_800, 0.2),
                             "R03", f"Water late payment and reconnection fees, {month}")
            self.post_amount(nth_bday(y, m, 1), "WTR", "outflow", self.noisy(17_500 * cola(first), 0.02),
                             "E01", f"Utility staff health insurance and pension contributions, {month}")
            self.post_amount(nth_bday(y, m, 9), "WTR", "outflow", self.noisy(36_000 * demand * growth(first, 0.03), 0.05),
                             "E04", f"Pump station and treatment plant electricity, {MONTHS[(m - 2) % 12]}")
            self.post_amount(nth_bday(y, m, 11), "WTR", "outflow", self.noisy(7_400 * growth(first, 0.03), 0.04),
                             "E02", f"Laboratory water quality testing, {month}")
            self.post_amount(nth_bday(y, m, 14), "WTR", "outflow", 11_200 * (1 + 0.03 * (y - 2022)),
                             "E02", f"Utility billing and meter reading services, {month}")
        for d in weekdays(1):  # Treatment chemical deliveries every third Tuesday.
            if (d - START).days % 21 < 7 and is_bday(d):
                price = 1.0 if d < dt.date(2022, 7, 1) else 1.18 if d < dt.date(2023, 7, 1) else 1.12
                demand = WATER_DEMAND[d.month - 1] / demand_mean
                self.post_amount(d, "WTR", "outflow", self.noisy(17_500 * demand * price, 0.08), "E04",
                                 self.pick(["Chlorine and coagulant delivery", "Treatment chemical delivery",
                                            "Fluoride and corrosion control chemicals"]))
        for d in weekdays(2):
            if is_bday(d) and self.chance(0.4 if 3 <= d.month <= 10 else 0.15):
                self.post_amount(d, "WTR", "inflow", self.skewed(1_800, 24_000), "R02", "Water tap and connection fees")
            winter = d.month in (12, 1, 2)
            if is_bday(d) and self.chance(0.3 * self.winter_of(d) if winter else 0.08):
                self.post_amount(d, "WTR", "outflow", self.skewed(7_000, 48_000), "E03",
                                 f"Water main break repair, {self.pick(['Elm', 'Oak', 'Cedar', 'Maple', 'Mill', 'River', 'Church', 'Lincoln'])} Street")
        self.payroll("WTR", 61_000, "Utility crew payroll")
        self.daily_purchases("WTR", 0.3, 300, 16_000, [
            "Meters and fittings", "Valve and hydrant repair parts", "Pump repair", "Pipe and repair clamps",
            "Safety supplies", "Equipment rental"])
        for y in YEARS:  # Annual water main replacement program.
            total = self.noisy(1_050_000 * (1 + 0.05 * (y - 2022)), 0.05)
            self.scheduled_payments("WTR", "E05", f"{y} water main replacement program", "pay application",
                                    nth_bday(y, 3, int(self.u(8, 15))), dt.date(y, 5, 20), 6, round(total, -3),
                                    dt.date(y, 12, 10))
        self.scheduled_payments("WTR", "E05", "Elevated water tower repainting", "pay application",
                                dt.date(2024, 3, 1), dt.date(2024, 6, 20), 4, 640_000, dt.date(2024, 11, 18))

    def transportation(self):
        light = [1.25, 1.2, 1.0, .9, .8, .8, .8, .8, .9, 1.0, 1.2, 1.25]
        for y, m in month_dates():
            first, month = dt.date(y, m, 1), f"{MONTHS[m - 1]} {y}"
            self.post_amount(nth_bday(y, m, 16), "TRN", "inflow",
                             self.noisy(FUEL_TAX_2022 / 12 * FUEL_TAX_SEASON[m - 1] * self.econ[y, m] * growth(first, 0.015), 0.04),
                             "R05", f"State motor fuel tax distribution, {month}")
            if m in (6, 12):
                self.post_amount(nth_bday(y, m, 10), "TRN", "inflow", self.noisy(180_000 * growth(first, 0.03), 0.03),
                                 "R05", f"County road and bridge distribution, {month}")
            self.post_amount(nth_bday(y, m, 1), "TRN", "inflow", self.noisy(9_200 * growth(first, 0.03), 0.06),
                             "R07", f"Parking garage monthly permits, {month}")
            self.post_amount(nth_bday(y, m, 11), "TRN", "inflow", self.skewed(1_500, 9_000),
                             "R02", f"Right-of-way and excavation permits, {month}")
            self.post_amount(nth_bday(y, m, 1), "TRN", "outflow", self.noisy(7_000 * cola(first), 0.02),
                             "E01", f"Street crew health insurance and pension contributions, {month}")
            self.post_amount(nth_bday(y, m, 13), "TRN", "outflow", self.noisy(9_500 * light[m - 1] * growth(first, 0.03), 0.04),
                             "E04", f"Streetlight and traffic signal electricity, {MONTHS[(m - 2) % 12]}")
            if m in (1, 4, 7, 10):
                self.post_amount(nth_bday(y, m, 7), "TRN", "outflow", 18_000 * (1 + 0.03 * (y - 2022)),
                                 "E02", f"Traffic signal maintenance contract, quarter {(m + 2) // 3} {y}")
            if m == 8:
                self.post_amount(nth_bday(y, m, 12), "TRN", "outflow", self.noisy(46_000 * growth(first, 0.04), 0.05),
                                 "E02", f"Pavement marking contract, {y}")
        parking_season = [.85, .85, .95, 1.0, 1.05, 1.1, 1.15, 1.1, 1.0, 1.0, 1.05, 1.2]
        for d in weekdays(0):
            d = bday(d)
            rate = 1.25 if d >= dt.date(2024, 1, 1) else 1.0   # Meter rate increase in 2024.
            self.post_amount(d, "TRN", "inflow",
                             self.noisy(4_200 * parking_season[d.month - 1] * self.econ[d.year, d.month] * rate * growth(d, 0.02), 0.12),
                             "R07", "Parking meter collections")
        for d in weekdays(2):
            if not is_bday(d):
                continue
            if d.month in (11, 12, 1, 2, 3) and self.chance(0.3 * self.winter_of(d)):
                self.post_amount(d, "TRN", "outflow", self.skewed(9_000, 32_000), "E03", "Road salt delivery")
            if d.month in (3, 4, 5) and self.chance(0.5):
                self.post_amount(d, "TRN", "outflow", self.skewed(2_000, 15_000), "E03", "Pothole patching materials")
        self.payroll("TRN", 24_500, "Street crew payroll")
        self.daily_purchases("TRN", 0.15, 150, 7_000, [
            "Signs and posts", "Equipment parts", "Asphalt and gravel", "Traffic cones and barricades", "Vehicle repair"])
        for y in YEARS:  # Annual resurfacing program.
            total = self.noisy(700_000 * (1 + 0.04 * (y - 2022)), 0.05)
            self.scheduled_payments("TRN", "E05", f"{y} street resurfacing program", "pay application",
                                    nth_bday(y, 4, int(self.u(12, 18))), dt.date(y, 6, 20), 4, round(total, -3),
                                    dt.date(y, 11, 16))

    def claims(self, grant, rows, share, every_months, lag_days=45):
        """Reimbursement claims for posted grant costs, filed after each period ends."""
        if not rows:
            return
        first = min(row["date"] for row in rows)
        period_end = dt.date(first.year, first.month, 1)
        last = max(row["date"] for row in rows)
        n = 0
        while period_end <= add_months(last, every_months):
            start, period_end = period_end, add_months(period_end, every_months)
            costs = sum(r["cents"] for r in rows if start <= r["date"] < period_end)
            if not costs:
                continue
            n += 1
            filed = nth_bday(period_end.year, period_end.month, 10)
            claimed = costs * share / 100
            name = f"{grant}, reimbursement claim {n}"
            record = self.plan("expected_inflow", "GRT", "R08", round(claimed, 2), bday(filed + dt.timedelta(days=lag_days)), filed, name)
            if record and self.chance(0.06):  # Returned for corrections, then refiled.
                returned = bday(filed + dt.timedelta(days=int(self.u(20, 40))))
                self.cancel(record, returned)
                record = self.plan("expected_inflow", "GRT", "R08", round(claimed, 2),
                                   bday(returned + dt.timedelta(days=lag_days)), returned, f"{name} (refiled)")
            if record:
                disallowed = 0 if self.chance(0.85) else self.u(0.005, 0.04)
                received = bday(record["due"] + dt.timedelta(days=int(self.u(-10, 35))))
                self.settle(record, received, claimed * (1 - disallowed))

    def grants(self):
        lead = self.scheduled_payments("GRT", "E07", "Lead service line replacement", "contractor invoice",
                                       dt.date(2022, 3, 15), dt.date(2022, 4, 20), 14, 1_200_000, None, cancel_p=0)
        self.claims("Lead service line replacement grant", lead, 1.0, 1)

        self.match(dt.date(2023, 9, 5), 170_000, "local match, Safe Routes sidewalk grant")
        sidewalks = self.scheduled_payments("GRT", "E07", "Safe Routes sidewalk design", "milestone",
                                            dt.date(2023, 8, 15), dt.date(2023, 11, 20), 2, 110_000, None, cancel_p=0)
        sidewalks += self.scheduled_payments("GRT", "E07", "Safe Routes sidewalk construction", "pay application",
                                             dt.date(2024, 2, 20), dt.date(2024, 4, 22), 5, 740_000, dt.date(2024, 10, 21), cancel_p=0)
        self.claims("Safe Routes sidewalk grant", sidewalks, 0.8, 3)

        record = self.plan("commitment", "GRT", "E07", 238_400.0, dt.date(2024, 5, 20), dt.date(2024, 3, 1),
                           "Public safety radio equipment purchase (grant funded)")
        row = self.settle(record, self.slip(record["due"]))
        self.claims("Public safety equipment grant", [row], 1.0, 3)

        self.match(dt.date(2025, 3, 17), 120_000, "local match, trail connector grant")
        trail = self.scheduled_payments("GRT", "E07", "Riverside trail connector", "pay application",
                                        dt.date(2025, 3, 3), dt.date(2025, 6, 20), 6, 600_000, dt.date(2026, 2, 16), cancel_p=0)
        self.claims("Riverside trail connector grant", trail, 0.8, 3)

        # Community development block grant: unscheduled program costs, quarterly reimbursement.
        cdbg = []
        for y, m in month_dates():
            for _ in range(int(self.u(1, 4))):
                d = nth_bday(y, m, int(self.u(2, 19)))
                cdbg.append(self.post_amount(d, "GRT", "outflow", self.skewed(3_000, 30_000) * growth(d, 0.02), "E07",
                                             self.pick(["Housing rehabilitation grant payment", "Subrecipient public services invoice",
                                                        "Homeowner accessibility repair", "Fair housing services invoice"])))
        self.claims("Community development block grant", cdbg, 1.0, 3)

    def match(self, d, dollars, purpose):
        self.transfer(bday(d), "GEN", "GRT", dollars, purpose)

    def parks(self):
        for y, m in month_dates():
            first, month = dt.date(y, m, 1), f"{MONTHS[m - 1]} {y}"
            self.post_amount(nth_bday(y, m, 1), "PRK", "outflow", self.noisy(5_200 * cola(first), 0.02),
                             "E01", f"Parks staff health insurance and pension contributions, {month}")
            self.post_amount(nth_bday(y, m, 15), "PRK", "outflow",
                             self.noisy((6_500 + (9_000 * self.heat[y] if m in (6, 7, 8) else 0)) * growth(first, 0.03), 0.06),
                             "E04", f"Parks facilities and pool electric, gas, and water, {MONTHS[(m - 2) % 12]}")
            if 4 <= m <= 10:
                self.post_amount(nth_bday(y, m, 8), "PRK", "outflow", 14_500 * (1 + 0.03 * (y - 2022)),
                                 "E02", f"Park mowing and grounds contract, {month}")
        registration = [.6, .9, 1.6, 1.4, 1.0, .8, .5, 1.3, 1.2, .7, .5, .4]
        for d in weekdays(0):
            d = bday(d)
            if dt.date(d.year, 6, 1) <= d <= dt.date(d.year, 9, 8):   # Pool season.
                peak = 1.2 if d.month == 7 else 1.0
                rain = 0.55 if self.chance(0.15) else 1.0
                self.post_amount(d, "PRK", "inflow", self.noisy(17_500 * peak * rain * self.heat[d.year] * growth(d, 0.03), 0.15),
                                 "R06", "Pool admissions and concessions")
                self.post_amount(d, "PRK", "outflow", self.noisy(3_800, 0.15), "E07", "Summer camp and youth league program costs")
                if (d - START).days % 14 < 7:
                    self.post_amount(d, "PRK", "outflow", self.noisy(4_500, 0.12), "E03", "Pool chemicals and supplies")
        for d in weekdays(1):
            if is_bday(d):
                self.post_amount(d, "PRK", "inflow", self.noisy(4_200 * registration[d.month - 1] * growth(d, 0.03), 0.2),
                                 "R06", "Recreation program registrations")
        for d in weekdays(4):
            if is_bday(d) and 4 <= d.month <= 10:
                self.post_amount(d, "PRK", "inflow", self.noisy(3_200 * growth(d, 0.03), 0.25),
                                 "R06", "Shelter, field, and facility rentals")
        self.payroll("PRK", 21_500, "Parks payroll",
                     extra=(lambda d: dt.date(d.year, 5, 15) <= d <= dt.date(d.year, 9, 5), 27_000))
        self.daily_purchases("PRK", 0.18, 200, 9_000, [
            "Playground repair parts", "Athletic field supplies", "Restroom repair", "Irrigation repair",
            "Recreation program supplies", "Trail maintenance materials"])
        self.scheduled_payments("PRK", "E05", "Pool filtration upgrade", "pay application",
                                dt.date(2022, 9, 15), dt.date(2022, 11, 21), 6, 520_000, dt.date(2023, 6, 19))
        self.scheduled_payments("PRK", "E05", "Playground replacements", "pay application",
                                dt.date(2024, 2, 20), dt.date(2024, 4, 22), 3, 410_000, dt.date(2024, 8, 19))

    def emergencies(self):
        """Unplanned events: a burst of E06 costs across funds, sometimes an insurance recovery."""
        p = [.06, .05, .03, .04, .045, .04, .03, .03, .02, .015, .02, .045]
        for monday in weekdays(0):
            winter = monday.month in (12, 1, 2, 3)
            if self.chance(p[monday.month - 1] * (self.winter_of(monday) if winter else 1)):
                event = ("Ice storm response", {"GEN": .3, "TRN": .5, "PRK": .2}) if winter else \
                    ("Severe storm and flooding response", {"GEN": .35, "TRN": .25, "WTR": .2, "PRK": .2}) if monday.month <= 9 else \
                    ("Wind storm cleanup", {"GEN": .4, "TRN": .4, "PRK": .2})
            elif self.chance(0.01):
                event = ("Water transmission main failure", {"WTR": 1.0})
            else:
                continue
            name, shares = event
            started = bday(monday)
            if started > END:
                continue
            total = self.skewed(60_000, 520_000)
            for fund, share in shares.items():
                parts = int(self.u(1, 4))
                for k in range(parts):
                    d = bday(started + dt.timedelta(days=int(self.u(0, 35))))
                    item = self.pick(["debris removal contractor", "overtime and equipment", "emergency repairs",
                                      "materials and equipment rental"])
                    self.post_amount(d, fund, "outflow", total * share / parts * self.u(0.7, 1.3), "E06",
                                     f"{name} ({MONTHS[started.month - 1]} {started.year}), {item}")
            if self.chance(0.5):
                fund = "WTR" if list(shares) == ["WTR"] else "GEN"
                known = bday(started + dt.timedelta(days=int(self.u(60, 150))))
                record = self.plan("expected_inflow", fund, "R09", round(total * self.u(0.3, 0.7), 2),
                                   bday(known + dt.timedelta(days=int(self.u(20, 40)))), known,
                                   f"Insurance recovery, {name.lower()} ({MONTHS[started.month - 1]} {started.year})")
                if record:
                    self.settle(record, self.slip(record["due"]), record["cents"] / 100 * self.u(0.9, 1.0))

    def transfers(self):
        for purpose, (source, destination, amounts) in TRANSFERS.items():
            for y, amount in amounts.items():
                if purpose == "quarterly operating subsidy":
                    for m in (1, 4, 7, 10):
                        self.transfer(nth_bday(y, m, 2), source, destination, amount, f"{purpose}, Q{(m + 2) // 3} {y}")
                else:
                    month = 8 if destination == "CAP" else 9
                    self.transfer(nth_bday(y, month, 3), source, destination, amount, f"{purpose}, {y}")


# --- output ------------------------------------------------------------------------------
def csv_text(header, rows):
    buffer = io.StringIO()
    writer = csv.writer(buffer, lineterminator="\n")
    writer.writerow(header)
    writer.writerows(rows)
    return buffer.getvalue()


def balances_on(rows, day):
    balance = {code: opening for code, _, opening in FUNDS}
    for row in rows:
        if row["date"] <= day:
            balance[row["fund"]] += row["cents"] if row["type"] == "inflow" else -row["cents"]
    return balance


def build(sim):
    rows = sorted(sim.rows, key=lambda r: (r["date"], FUND_ORDER[r["fund"]], r["seq"]))
    counters = {}
    for row in rows:
        key = (row["fund"], row["date"].year)
        counters[key] = counters.get(key, 0) + 1
        assert counters[key] <= 9999
        row["id"] = f"CHS-{row['fund']}-{row['date'].year}-{counters[key]:04d}"

    # No fund may end any day below zero.
    balance = {code: opening for code, _, opening in FUNDS}
    lowest = dict(balance)
    for i, row in enumerate(rows):
        balance[row["fund"]] += row["cents"] if row["type"] == "inflow" else -row["cents"]
        if i + 1 == len(rows) or rows[i + 1]["date"] != row["date"]:
            for code in balance:
                lowest[code] = min(lowest[code], balance[code])
    assert all(v >= 0 for v in lowest.values()), lowest

    files = {}
    files["funds.csv"] = csv_text(["fund_id", "fund_name", "opening_balance", "opening_balance_date"],
                                  [[c, n, money(o), START.isoformat()] for c, n, o in FUNDS])
    files["transactions.csv"] = csv_text(
        ["source_record_id", "transaction_date", "fund_id", "transaction_type", "amount", "category", "description"],
        [[r["id"], r["date"].isoformat(), r["fund"], r["type"], money(r["cents"]), r["category"], r["description"]] for r in rows])

    checkpoints = [dt.date(2022, 12, 31), dt.date(2023, 12, 31), dt.date(2024, 12, 31), dt.date(2025, 10, 31), END]
    snapshots = [balances_on(rows, day) for day in checkpoints]
    totals = {(c, t): 0 for c, _, _ in FUNDS for t in ("inflow", "outflow")}
    for row in rows:
        totals[row["fund"], row["type"]] += row["cents"]
    files["expected_balances.csv"] = csv_text(
        ["fund_id", "opening_balance_2022_01_01"] + [f"balance_{d.isoformat().replace('-', '_')}" for d in checkpoints]
        + ["total_inflows", "total_outflows"],
        [[c, money(o)] + [money(s[c]) for s in snapshots] + [money(totals[c, "inflow"]), money(totals[c, "outflow"])]
         for c, _, o in FUNDS])

    files["category_register.csv"] = csv_text(
        ["code", "phase2b_name", "typical_direction", "proposed_v02_category", "mapping_status"],
        [[code, name, direction, proposed, MAPPING_STATUS] for code, name, direction, proposed in CATEGORIES])

    groups = sorted(sim.groups, key=lambda g: (g["date"], g["out"]["id"]))
    year_count = {}
    for g in groups:
        year_count[g["date"].year] = year_count.get(g["date"].year, 0) + 1
        g["id"] = f"TG-{g['date'].year}-{year_count[g['date'].year]:03d}"
    files["transfer_groups.csv"] = csv_text(
        ["transfer_group_id", "outflow_source_record_id", "inflow_source_record_id", "source_fund_id",
         "destination_fund_id", "settlement_date", "amount", "purpose"],
        [[g["id"], g["out"]["id"], g["in"]["id"], g["source"], g["destination"], g["date"].isoformat(),
          money(g["cents"]), g["purpose"]] for g in groups])

    plans = sorted(sim.plans, key=lambda p: (p["known"], p["due"], FUND_ORDER[p["fund"]], p["name"]))
    plan_rows, settlement_rows = [], []
    for i, p in enumerate(plans, 1):
        prefix = "PC" if p["kind"] == "commitment" else "PI"
        p["id"] = f"CHS-{prefix}-{i:04d}"
        if p["cancelled"]:
            status = "Cancelled"
        elif p["row"]:
            status = "Completed" if p["kind"] == "commitment" else "Received"
        else:
            status = "Planned" if p["kind"] == "commitment" else "Expected"
        plan_rows.append([p["id"], p["kind"], p["fund"], CATEGORY_NAME[p["code"]], money(p["cents"]),
                          p["due"].isoformat(), p["known"].isoformat(), status,
                          p["status_date"].isoformat() if p["status_date"] else "", p["name"]])
        if p["row"]:
            settlement_rows.append([p["id"], p["row"]["id"], p["row"]["date"].isoformat(), money(p["row"]["cents"])])
    files["planning_records.csv"] = csv_text(
        ["planning_id", "kind", "fund_id", "category", "scheduled_amount", "effective_date", "known_date",
         "status", "status_date", "name"], plan_rows)
    files["planning_settlements.csv"] = csv_text(
        ["planning_id", "source_record_id", "settlement_date", "settled_amount"], settlement_rows)

    # Counts for the manifest.
    by_fund_year = {}
    for row in rows:
        key = f"{row['fund']} {row['date'].year}"
        by_fund_year[key] = by_fund_year.get(key, 0) + 1
    status_counts = {}
    for p in plan_rows:
        key = f"{p[1]} {p[7]}"
        status_counts[key] = status_counts.get(key, 0) + 1

    manifest = {
        "dataset": {
            "name": "Cedar Hollow simulated municipal cash history",
            "scenario": SCENARIO,
            "dataset_version": DATASET_VERSION,
            "generator": "ml/simulate_cedar_hollow.py",
            "generator_version": GENERATOR_VERSION,
            "seed": SEED,
            "simulated": True,
            "ticket": "MER-62",
        },
        "context": {
            "contract": "CivicFunds data contract v0.2: seven columns, fund codes, positive amounts with a type",
            "category_profile": "Phase 2B canonical categories (17), MER-60 Shared Data Contract v1.0 (proposed)",
            "mapping_version": MAPPING_VERSION,
            "mapping_status": MAPPING_STATUS + " (open item U02)",
            "source_namespace": SOURCE_NAMESPACE,
            "duplicate_key": "(source_namespace, source_record_id)",
            "currency": "USD",
            "timezone": "America/Chicago",
            "coverage_start": START.isoformat(),
            "coverage_end": END.isoformat(),
            "opening_balances_as_of": "start of day 2022-01-01; rows dated 2022-01-01 are after the opening",
            "transaction_date_meaning": "simulated settlement date, organization-local",
            "opening_total": money(sum(o for _, _, o in FUNDS)),
            "openings": {c: money(o) for c, _, o in FUNDS},
        },
        "settings": {
            "property_tax_2022": PROPERTY_TAX_2022,
            "sales_tax_2022": SALES_TAX_2022,
            "payroll_cola_july": PAYROLL_COLA,
            "water_collections_2022": WATER_COLLECTIONS_2022,
            "water_rate_index": WATER_RATE,
            "fuel_tax_2022": FUEL_TAX_2022,
            "transfers": {k: {"from": s, "to": d, "amounts": a} for k, (s, d, a) in TRANSFERS.items()},
            "business_days": "Monday to Friday, except New Year's Day, Independence Day, Thanksgiving, Christmas (observed)",
        },
        "counts": {
            "transactions": len(rows),
            "transactions_by_fund_year": dict(sorted(by_fund_year.items())),
            "transfer_groups": len(groups),
            "planning_records": len(plan_rows),
            "planning_records_by_kind_status": dict(sorted(status_counts.items())),
            "planning_settlements": len(settlement_rows),
        },
        "files": {name: {"sha256": hashlib.sha256(text.encode()).hexdigest(), "rows": text.count("\n") - 1}
                  for name, text in sorted(files.items())},
    }
    files["manifest.json"] = json.dumps(manifest, indent=2) + "\n"
    return files


def main(argv):
    out = Path(argv[1]) if len(argv) > 1 else DEFAULT_OUT
    out.mkdir(parents=True, exist_ok=True)
    files = build(Simulation().run())
    for name, text in files.items():
        (out / name).write_text(text, encoding="utf-8", newline="")
    counts = json.loads(files["manifest.json"])["counts"]
    print(f"Wrote {len(files)} files to {out}: {counts['transactions']} transactions, "
          f"{counts['planning_records']} planning records, {counts['transfer_groups']} transfer groups")


if __name__ == "__main__":
    main(sys.argv)
