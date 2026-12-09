# Seed data — authoritative definitions (Phase 1)

## Industry profiles (8) — `industry_profiles`
| slug | name | modules | inventory_behaviour |
|---|---|---|---|
| general_retail | General Retail | dashboard,pos,sales,products,inventory,purchases,customers,suppliers,expenses,reports | standard |
| grocery | Grocery / Supermarket | + expiry, batches, unit_conversions, promotions | expiry_tracked, batch_tracked, unit_conversions |
| clothing | Clothing / Fashion | + variants, collections | variant_tracked |
| electronics | Electronics / Gadgets | + serials, warranty, service | serial_tracked, warranty |
| cosmetics | Cosmetics | + batches, expiry, fefo | batch_tracked, expiry_tracked, fefo |
| pharmacy | Pharmacy | + pharmacy, batches, expiry, fefo, prescriptions | batch_tracked, expiry_tracked, fefo, prescription_records |
| wholesale | Wholesale / Distribution | + wholesale_pricing, sales_orders, credit, distribution | standard + credit |
| manufacturing | Manufacturing | + production, bom, quality, maintenance | raw_materials, bom |

Each row also stores `pos_layout`, `report_keys`, `product_attributes` JSON.
Profiles are data, editable by Super Admin — never hardcoded branches.

## Module registry (seeded catalogue)
dashboard, pos, sales, products, inventory, purchases, customers, suppliers,
expenses, accounting, hr, pharmacy, production, branches, reports, settings,
wholesale, variants, serials, batches, expiry, promotions.

## Feature registry (seeded catalogue, subset)
pos.barcode_scan, pos.discount, pos.partial_payment, pos.returns,
inventory.transfers, inventory.adjustments, inventory.fefo,
purchases.approvals, expenses.approvals, accounting.journals,
accounting.reports, hr.payroll, pharmacy.prescriptions, pharmacy.batch_recall,
production.bom, production.quality, reports.export_pdf, reports.export_excel,
users.invite, branches.create, products.import.

## Packages — 4, prices in BDT, editable by Super Admin (seed values only)
| Plan | Monthly | Yearly | Trial | Users | Branches | Products | Storage MB | Modules |
|---|---|---|---|---|---|---|---|---|
| Basic | 999 | 9990 | 14d | 3 | 1 | 500 | 1024 | dashboard,pos,sales,products,inventory,purchases,customers,suppliers,expenses,reports |
| SME | 2499 | 24990 | 14d | 10 | 3 | 5000 | 5120 | Basic + branches, wholesale, variants, batches, expiry, promotions |
| Professional | 4999 | 49990 | 14d | 25 | 10 | 20000 | 20480 | SME + accounting, hr, serials, approvals |
| Enterprise | 9999 | 99990 | 30d | 100 | 50 | 100000 | 102400 | Professional + pharmacy, production, custom entitlements |

Grace period default: 7 days (configurable per plan). Prices are seed defaults
for the founder to edit in Super Admin — they are commercial settings, not claims
about market pricing. No discounts seeded.

## Super Admin
Seeded ONLY from env (`SUPER_ADMIN_EMAIL`, `SUPER_ADMIN_PASSWORD`) at seed time;
if env is absent, no super-admin is created and the founder must create one via
`php artisan bikrify:create-super-admin`. No default password is committed.
