# Bikrify ERP — ER Diagram (Phases 1–4 implemented + forward schema)

Mermaid ER diagram. Phases 1–4 implement the **Platform / Tenancy / Auth**,
**Catalog**, **Inventory ledger** and **Purchases / Suppliers** groups;
Phases 5–8 add the remaining groups exactly as drawn. All tenant-owned
tables carry `tenant_id`.

```mermaid
erDiagram
    tenants ||--o{ tenant_settings : has
    tenants ||--o{ users : has
    tenants ||--o{ branches : has
    tenants ||--o{ warehouses : has
    tenants ||--o{ subscriptions : has
    tenants ||--o{ tenant_entitlements : has
    tenants ||--o{ tenant_usage : has
    tenants ||--o{ audit_logs : has
    tenants ||--o{ products : owns
    tenants ||--o{ customers : owns
    tenants ||--o{ suppliers : owns
    tenants ||--o{ sales : owns
    tenants ||--o{ purchases : owns
    tenants ||--o{ stock_balances : owns
    tenants ||--o{ accounts : owns

    industry_profiles ||--o{ tenants : configures
    subscription_plans ||--o{ subscriptions : defines
    subscription_plans ||--o{ plan_modules : grants
    subscription_plans ||--o{ plan_features : grants
    module_registry ||--o{ plan_modules : catalogues
    feature_registry ||--o{ plan_features : catalogues
    subscriptions ||--o{ subscription_payments : paid_by
    subscriptions ||--o{ subscription_histories : audited_in
    tenants ||--o{ custom_agreements : may_have

    users ||--o{ user_branch_assignments : assigned_to
    branches ||--o{ user_branch_assignments : staffed_by
    branches ||--o{ warehouses : contains
    users }o--o{ roles : has
    roles }o--o{ permissions : grants
    users ||--o{ audit_logs : performs

    categories ||--o{ products : groups
    brands ||--o{ products : brands
    units ||--o{ products : measured_in
    units ||--o{ units : converts_to
    products ||--o{ product_variants : has
    products ||--o{ product_images : pictured_in
    products ||--o{ product_price_tiers : priced_by
    products ||--o{ product_bundle_components : bundled_as
    product_bundle_components }o--|| products : contains
    products ||--o{ batches : tracked_in
    products ||--o{ serial_numbers : serialized_as
    products ||--o{ stock_balances : stocked_as
    products ||--o{ sale_items : sold_as
    products ||--o{ purchase_items : bought_as

    warehouses ||--o{ stock_balances : holds
    branches ||--o{ stock_balances : holds
    batches ||--o{ stock_balances : batched_as
    stock_balances ||--o{ stock_movements : changes_via
    batches ||--o{ stock_movements : issued_from
    stock_movements }o--|| sales : caused_by
    stock_movements }o--|| purchases : caused_by
    stock_transfers ||--o{ stock_transfer_items : contains
    stock_adjustments ||--o{ stock_adjustment_items : contains
    stock_counts ||--o{ stock_count_items : contains
    products ||--o{ stock_reservations : reserved_as

    customers ||--o{ sales : buys_in
    customers ||--o{ customer_product_prices : priced_for
    products ||--o{ customer_product_prices : priced_as
    sales ||--o{ sale_items : contains
    sales ||--o{ sale_payments : paid_by
    sales ||--o{ sale_returns : reversed_by
    sale_returns ||--o{ sale_return_items : contains
    sales ||--o{ register_sessions : rung_on
    register_sessions ||--o{ register_movements : records
    suppliers ||--o{ purchases : supplies
    purchases ||--o{ purchase_items : contains
    purchases ||--o{ purchase_payments : paid_by
    purchase_items ||--o{ batches : creates
    purchases ||--o{ purchase_receipts : received_in
    purchase_receipts ||--o{ purchase_receipt_items : contains
    purchases ||--o{ purchase_returns : returned_in
    purchase_returns ||--o{ purchase_return_items : contains
    purchase_receipts }o--|| stock_movements : posts
    purchase_returns }o--|| stock_movements : posts

    accounts ||--o{ journal_entry_lines : posted_to
    journal_entries ||--o{ journal_entry_lines : contains
    sales }o--|| journal_entries : posts_to
    purchases }o--|| journal_entries : posts_to

    products ||--o{ medicines : extends
    medicines ||--o{ prescription_records : dispensed_under
    prescription_records ||--o{ dispensing_records : fulfils

    products ||--o{ bills_of_materials : built_from
    bills_of_materials ||--o{ bom_items : needs
    production_orders ||--o{ production_order_items : produces
```

## Key constraints (enforced in migrations and services)

- `UNIQUE(tenant_id, sku)` on products and `UNIQUE(tenant_id, sku)` /
  `UNIQUE(tenant_id, barcode)` on product_variants at the DB level; the
  shared SKU/barcode namespace across products + variants (case-insensitive)
  is enforced in `ProductService::assertCodeAvailable`.
- `UNIQUE(tenant_id, product_id, variant_id, batch_number)` on batches;
  `UNIQUE(tenant_id, product_id, serial_number)` on serial_numbers.
- `UNIQUE(tenant_id, branch_id, warehouse_id, product_id, variant_id,
  batch_id)` on stock_balances (`variant_id`/`batch_id` use the `0` sentinel
  for "none", so the key works identically on MySQL and SQLite).
- `UNIQUE(tenant_id, idempotency_key)` on stock_movements (nullable; NULL
  keys are distinct). Movements are insert-only (no `updated_at`).
- `UNIQUE(tenant_id, slug)` on categories/brands; `UNIQUE(tenant_id, name)`
  on units; `UNIQUE(tenant_id, reference)` on transfers/adjustments/counts.
- `UNIQUE(tenant_id, email)` on users/customers/suppliers where applicable; platform users (`tenant_id NULL`) unique on email globally.
- `UNIQUE(tenant_id, code)` on suppliers (case-insensitive enforced in `SupplierService`); `UNIQUE(tenant_id, reference)` on purchases; `UNIQUE(tenant_id, receipt_no)` / `UNIQUE(tenant_id, return_no)` / `UNIQUE(tenant_id, idempotency_key)` on receipts, returns and payments.
- App-level: journal entries balanced (Phase 6, enforced in `JournalService` with bcmath); batch `expiry_date >= manufacturing_date` is enforced in `InventoryService::resolveBatch` on batch creation; serialized items unique active serial.
- Indexes: `(tenant_id, created_at)` on transactions; `(tenant_id, product_id, warehouse_id)` on stock; `(tenant_id, expiry_date)` on batches (FEFO + expiry alerts).
- Decimals: money `decimal(15,2)`, quantities `decimal(15,4)` in stock tables (Phase 1 shells used `decimal(15,3)` for `min_stock`), costs `decimal(15,4)` where unit-cost precision matters.

## Phase 6 — Accounting entities

- `accounts`: `UNIQUE(tenant_id, code)`; self-referencing `parent_id`
  (nullOnDelete); type in asset/liability/equity/income/expense.
- `fiscal_years` → `accounting_periods` (12 monthly periods per year,
  status open/locked).
- `journal_entries`: `UNIQUE(tenant_id, reference)`,
  `UNIQUE(tenant_id, idempotency_key)`; `reversal_of_id` self-FK;
  `source_type`/`source_id` polymorphic source (Sale, PurchaseReceipt,
  PurchasePayment, PurchaseReturn, SaleReturn, Expense,
  CashBankTransaction, RegisterSession, Customer, Supplier).
- `journal_lines`: FKs to journal_entries (cascade), accounts, branches;
  `customer_id`/`supplier_id` dimensions for AR/AP/advances.
- `account_mappings`: `UNIQUE(tenant_id, key, branch_id)`; `branch_id = 0`
  is the default mapping.
- `cash_bank_accounts` → `cash_bank_transactions` (counterpart account
  for transfers; `UNIQUE(tenant_id, idempotency_key)`);
  `bank_reconciliations` per cash/bank account.
- `expense_categories` → `expenses` (`UNIQUE(tenant_id, idempotency_key)`,
  journal_entry FK, private attachment path).
- `tax_rates`: configurable rate + GL account + effective dates.
- HR (Phase 7): `departments` → `employees` (branch, department,
  designation, linked `users` row); `employees` → `employee_documents`
  (private `file_path`), `salary_structures` (effective_from/to,
  basic) → `salary_components` (earning/deduction, fixed/percent_of_basic);
  `attendance_records` (`UNIQUE(tenant_id, employee_id, work_date)`);
  `leave_types` → `leave_requests` (pending/approved/rejected);
  `salary_advances` (`UNIQUE(tenant_id, idempotency_key)`, journal_entry FK,
  recovered_amount); `payroll_runs` (`UNIQUE(tenant_id, idempotency_key)`,
  self-FK `corrects_run_id` for supplementary runs, approval/payment
  journal FKs) → `payroll_items` (`UNIQUE(payroll_run_id, employee_id)`,
  JSON `snapshot`, gross/deductions/advance_recovery/net).
- Pharmacy (Phase 8): `medicine_details` 1:1 → `products`; `batches`
  gain `status`/`manufacturer`/`recall_id`/quarantine fields (stock
  still in `stock_balances`); `prescriptions` (`UNIQUE(tenant_id,
  reference)`, branch, attachment path) → `prescription_items`
  (quantity_prescribed/dispensed, verification) → `prescription_dispensings`
  (`UNIQUE(tenant_id, sale_item_id, batch_id)`, FKs to sales,
  sale_items, batches); `batch_recalls` (`UNIQUE(tenant_id, reference)`,
  affected_stock_snapshot JSON) → `batches.recall_id`; `sales.prescription_id`
  and `sale_items.prescription_item_id` link dispensing sales.
- Manufacturing (Phase 9): `products.manufacturing_type`; `boms`
  (`UNIQUE(tenant_id, product_id, version)`, status, approved_by) →
  `bom_lines` (quantity, wastage_percent, substitute_product_id);
  `production_plans` (`UNIQUE(tenant_id, reference)`, branch,
  warehouse, bom) → `production_orders` (`UNIQUE(tenant_id,
  reference)`, `bom_snapshot` JSON, `UNIQUE(tenant_id,
  idempotency_key)`, branch, warehouse) → `material_issues`
  (kind issue/return, journal_entry FK, `UNIQUE(tenant_id,
  idempotency_key)`), `production_logs`, `production_completions`
  (good/rejected/damaged, batch, unit/total cost, qc_status,
  is_corrected, `UNIQUE(tenant_id, idempotency_key)`),
  `production_costs` (cost_type, is_estimate, employee/cash-bank
  FKs, journal_entry FK); `quality_templates` → `quality_checkpoints`;
  `quality_inspections` (order/completion/template, stage, status)
  → `inspection_results`; `rework_orders` (order/completion);
  `scrap_records` (order/completion/product, journal_entry FK).
  Stock movements link by `reference_type` MaterialIssue /
  ProductionCompletion / ProductionOrder; journals link by
  `source_type` of the same records.
