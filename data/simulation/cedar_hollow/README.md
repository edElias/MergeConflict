# Cedar Hollow simulated history, 2022 to 2025 (MER-62)

> **Simulated data.** Cedar Hollow is a fictional city. Every amount here comes from the
> generator's documented assumptions, not from a real city's records. Label any result
> built on it as simulated.

The Phase 2B history the ML tickets (ML-01 to ML-06) train and evaluate on: four years of
posted cash activity across the six funds, plus the planning records (commitments and
expected inflows) that were known in advance.

| | |
|---|---|
| Dataset version | 1.0.0 (scenario `cedar-hollow-2022-2025`) |
| Generator | `ml/simulate_cedar_hollow.py` 1.0.0, seed `62` |
| Source namespace (import source) | `cedar-hollow-sim-v1` |
| Coverage | 2022-01-01 to 2025-12-31 |
| Currency, time zone | USD, America/Chicago |
| Ledger format | Contract v0.2's seven columns; categories from the Phase 2B profile (below) |

## Files

| File | What it is |
|---|---|
| `transactions.csv` | The ledger: 4,161 posted transactions in the seven contract columns |
| `funds.csv` | The six funds, in the `funds.csv` contract format, with opening balances dated 2022-01-01 |
| `expected_balances.csv` | Each fund's balance at the end of 2022, 2023, 2024, on 2025-10-31 and 2025-12-31, plus total inflows and outflows, for reconciliation |
| `category_register.csv` | The 17 Phase 2B categories: code, name, typical direction, and a *proposed* contract v0.2 category |
| `transfer_groups.csv` | One row per interfund transfer, naming its two ledger rows |
| `planning_records.csv` | 205 commitments and expected inflows, with when each applied and when it was known |
| `planning_settlements.csv` | Which ledger row settled each planning record |
| `manifest.json` | Dataset and import context, settings, row counts, and the SHA-256 of every file above |

The generator writes every file except this README. Don't edit them by hand: change the
generator, bump the versions, and regenerate.

## Regenerate and check

```
python3 ml/simulate_cedar_hollow.py
python3 ml/test_simulate_cedar_hollow.py
php scripts/validate_seed.php data/simulation/cedar_hollow/transactions.csv --source=cedar-hollow-sim-v1 --profile=phase2b
```

- Regenerating writes byte-identical files. The only randomness is
  `random.Random(62).random()`, turned into amounts with plain arithmetic, and money is
  kept in whole cents.
- The test regenerates twice and compares both runs with the committed files. It also
  checks the manifest hashes, the date range, the funds and openings, the source record
  IDs, the categories, the reconciliation to the cent, that no fund ends a day below zero,
  the transfer pairs, the planning links, and the validator.
- The validator takes `funds.csv` from the same folder, so the 2022 openings apply.
  `--profile=phase2b` checks categories against the 17 Phase 2B names
  (`PHASE2B_CATEGORIES` in `scripts/seed_contract.php`) instead of contract v0.2's 20.
  Expected result: `4161 accepted, 0 rejected`. Without the option every row is rejected
  for its category, because the two lists don't overlap.

## Opening balances

The opening scenario is $18,750,000.00 across the six funds immediately before
January 1, 2022. Each balance is the fund's cash at the **start of day 2022-01-01**, so
transactions dated 2022-01-01 come after the opening (the first business day is
2022-01-03).

| Fund | Phase 2B alias | Opening balance |
|---|---|---|
| GEN General Fund | F01 | 7,050,000.00 |
| CAP Capital Projects Fund | F02 | 4,250,000.00 |
| WTR Water Utility Fund | F03 | 3,600,000.00 |
| TRN Transportation Fund | F04 | 1,650,000.00 |
| GRT Grant Fund | F05 | 1,000,000.00 |
| PRK Parks and Recreation Fund | F06 | 1,200,000.00 |
| **Total** | | **18,750,000.00** |

- The fund codes are the stable external codes. The aliases F01 to F06 are for reading
  older Phase 2B notes only; no file uses them.
- Fund names match `data/seed/cedar_hollow/funds.csv` exactly.
- **This is a separate scenario from the 2026 fixtures.** The September 2026
  reconciliation files and the October importer sample in `data/seed/cedar_hollow/`
  open at $5,555,000.00 on 2026-07-01. Never combine the two sets of openings, and don't
  import this history into the 2026 app database.

## Ledger (`transactions.csv`)

- The header is exactly
  `source_record_id,transaction_date,fund_id,transaction_type,amount,category,description`.
- `source_record_id` is `CHS-<fund>-<year>-<nnnn>`, numbered in date order within each
  fund and year. The IDs are stable for this dataset version and never collide with the
  fixtures' `CH-...` IDs. A duplicate is the same (source namespace, source record ID).
- `transaction_date` is the simulated settlement date, organization-local. Every
  transaction falls on a business day: Monday to Friday, except New Year's Day,
  Independence Day, Thanksgiving, and Christmas (observed). Other holidays are ignored.
- `amount` is positive with two decimals; `transaction_type` gives the direction.
- Rows are sorted by date, then fund (GEN, CAP, WTR, TRN, GRT, PRK).

## Categories (Phase 2B profile)

The ledger uses all 17 Phase 2B canonical categories and nothing else. The `category`
column holds the name; the code is in `category_register.csv`.

| Code | Category | Direction | Used for |
|---|---|---|---|
| R01 | Local tax receipts | inflow | GEN property tax distributions and sales tax remittances |
| R02 | Licenses and permits | inflow | Building permits and business licenses (GEN), tap fees (WTR), right-of-way permits (TRN) |
| R03 | Service fees and fines | inflow | Court fines and service fees (GEN), late and reconnection fees (WTR) |
| R04 | Water service collections | inflow | WTR billing collections |
| R05 | Transportation distributions | inflow | State motor fuel tax and county road distributions (TRN) |
| R06 | Recreation fees | inflow | Pool admissions, program registrations, rentals (PRK) |
| R07 | Parking receipts | inflow | Meter collections and garage permits (TRN) |
| R08 | Grant reimbursement | inflow | Grant reimbursement claims (GRT) |
| R09 | Other nonrecurring receipts | inflow | **Bond draws (CAP)**, insurance recoveries, surplus auctions |
| E01 | Wages and benefits | outflow | Biweekly payroll and monthly benefits |
| E02 | Operating contracts | outflow | Dispatch, IT, legal, insurance premium, lab, billing, mowing, signal maintenance |
| E03 | Supplies and maintenance | outflow | Purchases, repairs, main breaks, road salt, pool chemicals |
| E04 | Utility operations | outflow | Electricity and gas, and WTR treatment chemicals |
| E05 | Capital milestones | outflow | Design milestones, construction pay applications, change orders, retainage |
| E06 | Emergency response costs | outflow | Storm and main-failure events |
| E07 | Program operations | outflow | Grant-funded program costs (GRT), summer camp and leagues (PRK) |
| T01 | Internal transfer | paired | Interfund transfers (see below) |

- Phase 2B has no bond-proceeds category, so bond draws use **R09 Other nonrecurring
  receipts**. They're the largest R09 rows; their descriptions and planning records say
  "general obligation bond proceeds".
- **The mapping to contract v0.2 is not approved.** `category_register.csv` proposes a
  v0.2 category for each code, and every row is marked `proposed — pending team review`
  (open item U02). Several codes map to more than one v0.2 category, and E06 and some
  R09 receipts have no v0.2 equivalent.

## Patterns by fund

Rows per year (2022 / 2023 / 2024 / 2025) in brackets.

| Fund | Rows | Recurring | Seasonal | Irregular | Project-related (planned) |
|---|---|---|---|---|---|
| GEN | 1,230 (308 / 312 / 309 / 301) | Biweekly payroll; monthly benefits, dispatch, IT, fleet, utilities, court fees | Property tax peaks in May, Nov, Dec; sales tax peaks in Feb; permits peak Apr to Sep; license renewals Jan to Feb; heating and cooling bills | Daily purchases and repairs; legal bills; large commercial permits; surplus auctions; emergencies | Annual insurance premium; insurance recoveries |
| CAP | 67 (16 / 11 / 30 / 10) | Annual transfer in from GEN | | Change orders | Bond draws (2023 and 2025 issues), design milestones, construction pay applications, retainage, a deferred design contract |
| WTR | 953 (254 / 227 / 227 / 245) | Two billing collections a month; biweekly payroll; monthly power, lab, billing contract; chemical deliveries every three weeks | Summer demand (collections, power, chemicals), scaled by each year's summer heat; winter main breaks | Main breaks; tap fees; purchases; transmission main failures | Annual main replacement program; 2024 tower repainting |
| TRN | 820 (200 / 210 / 206 / 204) | Monthly fuel tax; weekly parking meters; biweekly payroll | Fuel tax and parking seasonality; road salt Nov to Mar (scaled by winter severity); pothole patching Mar to May; streetlights | Purchases; storms | Annual resurfacing program |
| GRT | 152 (38 / 41 / 34 / 39) | Block grant program costs every month | | Block grant costs; refiled claims; disallowed costs | Lead service line, Safe Routes sidewalk, radio equipment, and trail connector grants: costs first, then reimbursement claims |
| PRK | 939 (228 / 242 / 239 / 230) | Biweekly payroll; weekly registrations; quarterly GEN subsidy | Pool season (June to early September); seasonal staff payroll mid-May to early September; spring and fall registrations; rentals and mowing Apr to Oct | Purchases and repairs; rainy pool weeks; storms | Pool filtration upgrade (2022 to 2023); playground replacements (2024) |

**Shared drivers.** These are drawn once from the seed and documented so a model's errors
can be explained:
- a monthly local-economy factor (a slow random walk around 1) that moves sales tax,
  permits, fuel tax, and parking together;
- a summer heat factor per year (water demand and pool attendance);
- a winter severity factor per winter (road salt, main breaks, ice storms).

**Growth.** Revenues grow linearly, about 1 to 4% a year depending on the source. Payroll
rises each July 1 (4.0% in 2022, 3.5% in 2023, 3.0% in 2024 and 2025). Water rates rise
each January (5.0%, 4.5%, 4.0%). Parking meter rates rise 25% in January 2024. Treatment
chemical prices are 18% higher from July 2022 to June 2023 and 12% higher after.

**Emergencies (E06)** in this seed: severe storm and flooding (June 2022, April 2025,
June 2025), water transmission main failures (October 2022, May 2024), an ice storm
(January 2024), and wind storms (October 2024, November 2025). 2023 has none. About half
of the events lead to an insurance recovery (R09) months later.

## Interfund transfers (T01)

Each transfer is one zero-net event, written as two ledger rows with their own source
record IDs: an outflow from one fund and an equal inflow to another on the same date.
`transfer_groups.csv` links them. Don't infer pairs from descriptions.

| Column | Meaning |
|---|---|
| `transfer_group_id` | `TG-<year>-<nnn>` |
| `outflow_source_record_id`, `inflow_source_record_id` | The two ledger rows |
| `source_fund_id`, `destination_fund_id` | Where the money left and arrived |
| `settlement_date`, `amount` | Same on both rows |
| `purpose` | Why |

There are 26 groups (52 rows): the GEN to PRK quarterly operating subsidy, the GEN to
CAP annual capital contribution, WTR's annual payment in lieu of taxes to GEN, and two
GEN local-match transfers to GRT. Both legs are always present, and transfers net to zero
across the organization. How the app should mark transfers is still open (issue 10).

## Planning records (`planning_records.csv`, `planning_settlements.csv`)

The ledger can't say which posted rows were scheduled in advance, so these files hold the
commitments and expected inflows as the city would have recorded them. Everything
project-related is planned. Routine activity (taxes, billing, payroll, purchases, repairs,
emergencies) is not: that's the uncertain part the model learns.

| Column | Meaning |
|---|---|
| `planning_id` | `CHS-PC-<nnnn>` (commitment) or `CHS-PI-<nnnn>` (expected inflow), one sequence ordered by `known_date` |
| `kind` | `commitment` (planned outflow) or `expected_inflow` |
| `fund_id`, `category` | As in the ledger (Phase 2B name) |
| `scheduled_amount` | The amount as recorded in advance |
| `effective_date` | When it was scheduled to apply (due date) |
| `known_date` | When it was recorded, so it became available to a forecast |
| `status` | Final status at 2025-12-31: commitments `Planned`, `Completed`, `Cancelled`; expected inflows `Expected`, `Received`, `Cancelled` |
| `status_date` | When it became Completed or Received (the settlement date) or Cancelled; empty while open |
| `name` | Description, matching the ledger row that settled it |

`planning_settlements.csv` has `planning_id`, `source_record_id`, `settlement_date`, and
`settled_amount`. Each settled record links to exactly one ledger row, and no ledger row
settles more than one record.

| Kind | What | Known when |
|---|---|---|
| Commitment | Construction pay applications, design milestones, retainage (CAP, WTR, TRN, PRK; Capital milestones) | The contract award |
| Commitment | Grant-funded contractor invoices, pay applications, retainage, and the radio equipment purchase (GRT; Program operations) | The contract award or the order |
| Commitment | Property and liability insurance premium (GEN, each July) | The June quote |
| Expected inflow | Bond draws (CAP) | The bond pricing |
| Expected inflow | Grant reimbursement claims (GRT) | The claim filing, due 45 days later |
| Expected inflow | Insurance recoveries (GEN, WTR) | The claim settlement, due 20 to 40 days later |

**Plans and actuals differ.** Records are never revised after `known_date`, and what
posted differs from them on purpose:
- About 60% of scheduled payments and insurance recoveries settle within a few days of
  the effective date, about 30% are 1 to 4 weeks late, and the rest 4 to 8 weeks late.
  Grant reimbursements arrive from 10 days early to 5 weeks late; bond draws up to
  10 days late.
- Pay applications differ from the schedule by about 8%. Grant claims are sometimes
  partly disallowed (0.5 to 4%). Insurance recoveries pay 90 to 100% of the settlement.
- Some contracts finish early, so their last pay application is cancelled. One design
  contract (downtown streetscape phase 2) was deferred after three milestones. Some grant
  claims were returned, cancelled, and refiled as a new record.
- Change orders, block grant program costs, and emergency costs post without a planning
  record.

Counts: 159 commitments (142 Completed, 9 Planned, 8 Cancelled) and 46 expected inflows
(42 Received, 4 Cancelled); 184 settlements. The nine open commitments at the end are the
public works facility contract, which runs into 2026, and the trail connector retainage
due in February 2026. One facility pay application, due 2025-12-22, slipped past the end
of the data.

## Expected balances

| Date | Organization cash |
|---|---|
| 2022-01-01 (opening) | 18,750,000.00 |
| 2022-12-31 | 16,069,564.69 |
| 2023-12-31 | 22,311,975.06 |
| 2024-12-31 | 18,323,178.91 |
| 2025-10-31 (forecast origin) | 21,260,160.02 |
| 2025-12-31 | 24,973,347.87 |

Per-fund values are in `expected_balances.csv`. The rises in 2023 and 2025 are the bond
draws; the money is spent on the projects over the following months.

## Known limitations

- Amounts and patterns are assumptions chosen to look like a small city. No public data
  was used to calibrate them (see `../public_reference/README.md`).
- Planning records are never revised: a slipped item keeps its original date and amount.
- Only four holidays are observed; settlement dates can fall on other federal holidays.
- Payroll and benefits are perfectly regular apart from small noise, so they're easy to
  predict. Real overtime and turnover are noisier.
- There is no debt service, so bond proceeds are never repaid in this history.
- The v0.2 category mapping is a proposal, not approved (U02). Until it is, this ledger
  can't go through the TRANS-06 importer, and it isn't meant to.

## Handoff to ML-01

- **Use:** `transactions.csv` for posted history, with `funds.csv` openings; the planning
  files for known activity; `transfer_groups.csv` to set transfers aside (they net to zero
  across the organization anyway); `manifest.json` for the version and hashes to record
  with every run.
- **Chronology (preserve this):** initial training outcomes are 2022 to 2023. Development
  origins run through 2024 to June 1, 2025, so their 30-day outcomes end by July 1, 2025.
  Final scoring origins are July 1 to December 1, 2025. The demonstration origin is the
  end of October 31, 2025, forecasting November 1 to 30, 2025. An origin t is the end of a
  local day; its targets are days t+1 through t+30.
- **No leakage:** at origin t, a planning record is known only if `known_date <= t`. It's
  still open at t unless `status_date <= t`. Never use `status`, `status_date`, or the
  settlement of a record after t.
- **Residual:** under the hybrid design (ADR-004), the model learns activity that isn't
  scheduled. Ledger rows not listed in `planning_settlements.csv` and not in
  `transfer_groups.csv` are unscheduled. Exactly how to treat slips and amount
  differences on planned items is for ML-01 and ML-03 to decide.
- **Still open:** the v0.2 mapping (U02), how the app marks transfers (issue 10), and
  where provenance is stored (issue 6).
