# Cedar Hollow seed dataset (MER-61)

A small development dataset for the fictional city of Cedar Hollow. Use it to check
the import path, balance calculations, fund identifiers, transaction fields, and
data-quality rules before generating the full historical simulation.

> **Contract v0.2.** ED (MER-60) confirmed on 2026-11-30:
> - the seven columns and their order
> - the fund codes
> - positive amounts, with the type giving the direction
> - duplicates are judged by `source_record_id` plus the import source
> - categories come from a controlled list
>
> Still open: future-dated imports, how to mark transfers, and where to store the source
> and record ID (issues 6, 9, 10). The records are hand-built examples, not simulation
> output.

| File | What it is |
|---|---|
| `funds.csv` | The six FUND-02 funds, with an identifier, opening balance, and opening-balance date |
| `transactions.csv` | 57 posted transactions, 2026-07-01 to 2026-09-30 |
| `expected_balances.csv` | Each fund's inflows, outflows, and balance on 2026-09-30, for checking an import |
| `test_cases.csv` | Rows that test duplicate and invalid-record handling (see below) |
| `importer_sample.csv` | 15 records across all six funds for a first importer test. Lines 5 and 6 are two identical shelter rentals with different source record IDs: both are real and both must be accepted |

## Check it

```
php scripts/validate_seed.php data/seed/cedar_hollow/transactions.csv
php scripts/validate_seed.php data/seed/cedar_hollow/test_cases.csv --after=data/seed/cedar_hollow/transactions.csv
php scripts/validate_seed.php data/seed/cedar_hollow/importer_sample.csv
php tests/cedar_hollow_seed_test.php
```

- The validator lists each rejected row with its reasons, then each fund's totals.
  Nothing is written to the database.
- `--source=<name>` sets the import source; the default is `cedar-hollow-seed`.
  `--after=<file>` treats that file as already imported from the same source.
- The test also loads the dataset into `data/app.sqlite` inside a transaction that is
  rolled back. It checks that the rows appear on the Transactions and fund pages,
  count in balances and the dashboard, and leave commitments and expected inflows
  alone.
- The contract rules live in `scripts/seed_contract.php`, so the TRANS-06 importer
  (MER-56) can reuse them.

## Data contract v0.2

**File rules:**
- CSV, UTF-8, comma-separated.
- The first row is the header, with exactly these columns in this order.
- Wrap a value containing a comma in double quotes.
- A wrong header rejects the whole file. Otherwise each row is accepted or rejected
  on its own, with reasons.

### funds.csv

| Column | Rule |
|---|---|
| `fund_id` | 2 to 10 capital letters, unique: `GEN`, `CAP`, `WTR`, `TRN`, `GRT`, `PRK` |
| `fund_name` | Required. Matched to the CivicFunds fund with this exact name |
| `opening_balance` | 0 or more, up to 2 decimals, digits only (no `$` or commas) |
| `opening_balance_date` | `YYYY-MM-DD` |

### transactions.csv

| Column | Rule |
|---|---|
| `source_record_id` | Required and unique: up to 40 letters, digits, and hyphens. The seed uses `CH-<fund>-<nnnn>` |
| `transaction_date` | A real `YYYY-MM-DD` date. Not in the future, and not before the fund's `opening_balance_date` |
| `fund_id` | A `fund_id` from `funds.csv` |
| `transaction_type` | `inflow` or `outflow` (lowercase) |
| `amount` | Greater than 0, up to 2 decimals, digits only. No `$`, commas, or minus sign: the type gives the direction |
| `category` | Required, and exactly one of the controlled categories below |
| `description` | Required, up to 500 characters (same as manual entry) |

**Categories (controlled list).** Bond proceeds, Capital improvements, Charges for
services, Contracted services, Engineering services, Fees and permits, Grant program
costs, Grants, Intergovernmental, Payroll, Property taxes, Rentals, Repairs and
maintenance, Sales taxes, Supplies, Transfers in, Transfers out, Treatment chemicals,
Utilities, Utility charges. The list is in `SEED_CATEGORIES` in
`scripts/seed_contract.php`; change it there.

**Duplicates.** The import source is the name given when a file is imported. It isn't
a column: the seed files use `cedar-hollow-seed`. A row is a duplicate when its
`source_record_id` was already imported from the same source, or appears earlier in
the same file.
- Importing the same file twice rejects every row the second time.
- The same ID from a different source is not a duplicate.
- Rows with identical details but different IDs are separate real transactions, and
  both are accepted.

**Mapping to CivicFunds:**

| CSV | `transactions` table |
|---|---|
| `fund_id` | `fund_id`: the id of the fund named in `funds.csv` |
| `transaction_date` | `transaction_date` |
| `amount` | `amount`: positive for inflows, negative for outflows |
| `category` | `category` |
| `description` | `description` |

`source_record_id` has nowhere to go yet (issue 6). Each fund's balance is its opening
balance plus its posted transactions (FIN-01).

**Not in these files.** Commitments and expected inflows are planning records, not
posted transactions. A row typed `commitment` (or anything other than `inflow` or
`outflow`) is rejected.

## Dataset v0.1

| Fund | Rows | Pattern |
|---|---|---|
| GEN General Fund | 16 | Biweekly payroll; monthly sales tax; property tax distributions; one transfer out |
| CAP Capital Projects Fund | 7 | Bond proceeds draw, then construction pay applications; one transfer in |
| WTR Water Utility Fund | 11 | Monthly billing receipts; chemicals, power, payroll; one main-break repair |
| TRN Transportation Fund | 7 | Monthly state motor fuel tax; resurfacing and maintenance |
| GRT Grant Fund | 6 | Spend first, then a reimbursement; one block grant draw |
| PRK Parks and Recreation Fund | 10 | Pool admissions and rentals; seasonal payroll; supplies and repairs |

- Every fund has both inflows and outflows.
- One interfund transfer appears as a pair: $150,000 out of GEN and into CAP on
  2026-09-02.
- `expected_balances.csv` has the resulting balances. Total cash across the six funds
  goes from $5,555,000.00 to $5,484,788.42.

## Test cases (`test_cases.csv`)

Validate this file after `transactions.csv` (with `--after`), so the re-import case
works. Each row breaks exactly one rule.

| Line | Case | Expected |
|---|---|---|
| 2 | Valid row, first copy | Accepted |
| 3 | Same row again in the same file | Rejected: duplicate source record |
| 4 | `CH-GEN-0001`, already in `transactions.csv` | Rejected: duplicate source record |
| 5 | Missing source record ID | Rejected: `source_record_id` |
| 6–9 | Impossible date, wrong date format, before the opening balance date, future date | Rejected: `transaction_date` |
| 10–11 | Unknown and missing fund identifier | Rejected: `fund_id` |
| 12–13 | Type `commitment`, missing type | Rejected: `transaction_type` |
| 14–17 | Zero, negative, thousands separator, three decimals | Rejected: `amount` |
| 18 | Missing category | Rejected: `category` |
| 19 | Missing description | Rejected: `description` |
| 20 | Category `Miscellaneous` (not on the list) | Rejected: `category` |
| 21 | Only 5 fields | Rejected: whole row |

## Issues found before full simulation

| # | Issue | Suggested owner |
|---|---|---|
| 1 | **Partly resolved (ED, 2026-11-30):** columns, fund codes, amounts, duplicates, and categories are confirmed. Issues 6, 9, and 10 are still open. | MER-60 (OD-04) |
| 2 | The app's funds don't match FUND-02. `init_db.php` seeds General, Special Revenue, Capital Projects, Debt Service, and Downtown Parks Grant. Water Utility, Transportation, Grant, and Parks and Recreation don't exist yet, so the test creates them inside its rolled-back transaction. | MER-52 |
| 3 | Funds have no stable identifier. `funds.id` is an auto-increment number that differs between databases, so the seed uses codes (`GEN`, …) and matches funds by name. A fund code column would make imports reliable. | MER-51 / MER-52 |
| 4 | Funds have no opening-balance date, which FUND-02 requires. Without it, an import can't tell whether a transaction is already counted in the opening balance. | MER-51 / MER-52 |
| 5 | General Fund and Capital Projects Fund already have their own opening balances and MER-34 sample transactions (dated relative to today). Loading Cedar Hollow on top mixes two datasets. The full simulation needs a clean database or a decision to replace the samples. | MER-52 / MER-55 |
| 6 | `transactions` has no columns for the import source or `source_record_id`. Since duplicates are now judged by those two together, the importer needs somewhere to store them, or it can't reject a re-import (TRANS-06 also requires the provenance). | MER-56 / MER-51 |
| 7 | **Resolved (ED, 2026-11-30):** duplicates are `source_record_id` plus the import source. Identical details with different IDs are both accepted (see `importer_sample.csv`). | — |
| 8 | **Resolved for imports (ED, 2026-11-30):** controlled list above. Manual entry (TRANS-07) still takes free text, so the two can disagree until manual entry uses the same list. | MER-60 / TRANS-07 owner |
| 9 | Manual entry allows future-dated transactions, but this contract rejects them for import. The two should agree. | MER-56 |
| 10 | An interfund transfer is two unlinked rows that net to zero organization-wide. The contract may need to mark transfers so the forecast doesn't treat them as real activity. | MER-60 |
| 11 | On `main`, databases created before MER-38 lack `expected_inflows.status`/`source`, so tests that touch inflows fail there. PR #24 (PLAN-03) fixes this with schema version 8. | PR #24 |
