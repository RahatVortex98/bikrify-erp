# Bikrify ERP — ER Diagram (Phase 1 core + forward schema)

Mermaid ER diagram. Phase 1 implements the **Platform / Tenancy / Auth** groups
plus empty-shell tables needed for navigation; Phases 3–8 add the remaining
groups exactly as drawn. All tenant-owned tables carry `tenant_id`.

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
    units ||--o{ unit_conversions : converts
    products ||--o{ product_variants : has
    products ||--o{ inventory_batches : tracked_in
    products ||--o{ stock_balances : stocked_as
    products ||--o{ sale_items : sold_as
    products ||--o{ purchase_items : bought_as

    warehouses ||--o{ stock_balances : holds
    stock_balances ||--o{ stock_movements : changes_via
    inventory_batches ||--o{ stock_movements : issued_from
    stock_movements }o--|| sales : caused_by
    stock_movements }o--|| purchases : caused_by

    customers ||--o{ sales : buys_in
    sales ||--o{ sale_items : contains
    sales ||--o{ sale_payments : paid_by
    sales ||--o{ sale_returns : reversed_by
    suppliers ||--o{ purchases : supplies
    purchases ||--o{ purchase_items : contains
    purchases ||--o{ purchase_payments : paid_by
    purchase_items ||--o{ inventory_batches : creates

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

## Key constraints (enforced in migrations)

- `UNIQUE(tenant_id, sku)` on products; `UNIQUE(tenant_id, batch_number, product_id)` on inventory_batches.
- `UNIQUE(tenant_id, email)` on users/customers/suppliers where applicable; platform users (`tenant_id NULL`) unique on email globally.
- `CHECK`/app-level: journal entries balanced; `stock_balances.quantity >= 0` for non-negative items; batch `expiry_date >= manufacturing_date` when both present; serialized items unique active serial.
- Indexes: `(tenant_id, created_at)` on transactions; `(tenant_id, product_id, warehouse_id)` on stock; `(tenant_id, expiry_date)` on batches (FEFO + expiry alerts).
- Decimals: money `decimal(15,2)`, quantities `decimal(15,3)`, costs `decimal(15,4)` where unit-cost precision matters.
