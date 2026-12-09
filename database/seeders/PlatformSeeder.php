<?php

namespace Database\Seeders;

use App\Models\FeatureRegistry;
use App\Models\IndustryProfile;
use App\Models\ModuleRegistry;
use App\Models\Permission;
use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

/**
 * Platform catalogue seed. Idempotent (updateOrCreate) so re-running it
 * never duplicates registries or plans. Prices are editable defaults —
 * see docs/SEED_DATA.md.
 */
class PlatformSeeder extends Seeder
{
    public function run(): void
    {
        $modules = [
            ['key' => 'dashboard', 'name' => 'Dashboard', 'route_name' => 'app.dashboard', 'sort_order' => 1],
            ['key' => 'pos', 'name' => 'POS', 'route_name' => 'app.dashboard', 'sort_order' => 2],
            ['key' => 'sales', 'name' => 'Sales', 'route_name' => 'app.dashboard', 'sort_order' => 3],
            ['key' => 'products', 'name' => 'Products', 'route_name' => 'app.dashboard', 'sort_order' => 4],
            ['key' => 'inventory', 'name' => 'Inventory', 'route_name' => 'app.dashboard', 'sort_order' => 5],
            ['key' => 'purchases', 'name' => 'Purchases', 'route_name' => 'app.dashboard', 'sort_order' => 6],
            ['key' => 'customers', 'name' => 'Customers', 'route_name' => 'app.dashboard', 'sort_order' => 7],
            ['key' => 'suppliers', 'name' => 'Suppliers', 'route_name' => 'app.dashboard', 'sort_order' => 8],
            ['key' => 'expenses', 'name' => 'Expenses', 'route_name' => 'app.dashboard', 'sort_order' => 9],
            ['key' => 'accounting', 'name' => 'Accounting', 'route_name' => 'app.dashboard', 'sort_order' => 10],
            ['key' => 'hr', 'name' => 'HR & Payroll', 'route_name' => 'app.dashboard', 'sort_order' => 11],
            ['key' => 'pharmacy', 'name' => 'Pharmacy', 'route_name' => 'app.dashboard', 'sort_order' => 12],
            ['key' => 'production', 'name' => 'Production', 'route_name' => 'app.dashboard', 'sort_order' => 13],
            ['key' => 'branches', 'name' => 'Branches', 'route_name' => 'app.dashboard', 'sort_order' => 14],
            ['key' => 'reports', 'name' => 'Reports', 'route_name' => 'app.dashboard', 'sort_order' => 15],
            ['key' => 'wholesale', 'name' => 'Wholesale', 'route_name' => 'app.dashboard', 'sort_order' => 16],
            ['key' => 'variants', 'name' => 'Variants', 'route_name' => 'app.dashboard', 'sort_order' => 17],
            ['key' => 'serials', 'name' => 'Serial Tracking', 'route_name' => 'app.dashboard', 'sort_order' => 18],
            ['key' => 'batches', 'name' => 'Batch Tracking', 'route_name' => 'app.dashboard', 'sort_order' => 19],
            ['key' => 'expiry', 'name' => 'Expiry Tracking', 'route_name' => 'app.dashboard', 'sort_order' => 20],
            ['key' => 'promotions', 'name' => 'Promotions', 'route_name' => 'app.dashboard', 'sort_order' => 21],
            ['key' => 'settings', 'name' => 'Settings', 'route_name' => 'app.dashboard', 'sort_order' => 22],
        ];
        foreach ($modules as $m) {
            ModuleRegistry::updateOrCreate(['key' => $m['key']], $m);
        }

        $features = [
            ['key' => 'pos.barcode_scan', 'name' => 'Barcode scanning', 'module_key' => 'pos'],
            ['key' => 'pos.discount', 'name' => 'POS discounts', 'module_key' => 'pos'],
            ['key' => 'pos.partial_payment', 'name' => 'Partial payments', 'module_key' => 'pos'],
            ['key' => 'pos.returns', 'name' => 'Sales returns', 'module_key' => 'pos'],
            ['key' => 'inventory.transfers', 'name' => 'Stock transfers', 'module_key' => 'inventory'],
            ['key' => 'inventory.adjustments', 'name' => 'Stock adjustments', 'module_key' => 'inventory'],
            ['key' => 'inventory.fefo', 'name' => 'FEFO issuing', 'module_key' => 'inventory'],
            ['key' => 'purchases.approvals', 'name' => 'Purchase approvals', 'module_key' => 'purchases'],
            ['key' => 'expenses.approvals', 'name' => 'Expense approvals', 'module_key' => 'expenses'],
            ['key' => 'accounting.journals', 'name' => 'Journal entries', 'module_key' => 'accounting'],
            ['key' => 'accounting.reports', 'name' => 'Financial reports', 'module_key' => 'accounting'],
            ['key' => 'hr.payroll', 'name' => 'Payroll', 'module_key' => 'hr'],
            ['key' => 'pharmacy.prescriptions', 'name' => 'Prescription records', 'module_key' => 'pharmacy'],
            ['key' => 'pharmacy.batch_recall', 'name' => 'Batch recall', 'module_key' => 'pharmacy'],
            ['key' => 'production.bom', 'name' => 'Bill of materials', 'module_key' => 'production'],
            ['key' => 'production.quality', 'name' => 'Quality control', 'module_key' => 'production'],
            ['key' => 'reports.export_pdf', 'name' => 'PDF export', 'module_key' => 'reports'],
            ['key' => 'reports.export_excel', 'name' => 'Excel export', 'module_key' => 'reports'],
            ['key' => 'users.invite', 'name' => 'Invite users', 'module_key' => 'settings'],
            ['key' => 'branches.create', 'name' => 'Create branches', 'module_key' => 'branches'],
            ['key' => 'products.import', 'name' => 'Product import', 'module_key' => 'products'],
        ];
        foreach ($features as $f) {
            FeatureRegistry::updateOrCreate(['key' => $f['key']], $f);
        }

        $profiles = [
            ['slug' => 'general_retail', 'name' => 'General Retail', 'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports'], 'inventory_behaviour' => ['standard'], 'sort_order' => 1],
            ['slug' => 'grocery', 'name' => 'Grocery / Supermarket', 'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'expiry', 'batches', 'promotions'], 'inventory_behaviour' => ['expiry_tracked', 'batch_tracked', 'unit_conversions'], 'sort_order' => 2],
            ['slug' => 'clothing', 'name' => 'Clothing / Fashion', 'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'variants'], 'inventory_behaviour' => ['variant_tracked'], 'sort_order' => 3],
            ['slug' => 'electronics', 'name' => 'Electronics / Gadgets', 'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'serials'], 'inventory_behaviour' => ['serial_tracked', 'warranty'], 'sort_order' => 4],
            ['slug' => 'cosmetics', 'name' => 'Cosmetics', 'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'batches', 'expiry', 'variants'], 'inventory_behaviour' => ['batch_tracked', 'expiry_tracked', 'fefo'], 'sort_order' => 5],
            ['slug' => 'pharmacy', 'name' => 'Pharmacy', 'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'pharmacy', 'batches', 'expiry'], 'inventory_behaviour' => ['batch_tracked', 'expiry_tracked', 'fefo', 'prescription_records'], 'sort_order' => 6],
            ['slug' => 'wholesale', 'name' => 'Wholesale / Distribution', 'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'wholesale', 'branches'], 'inventory_behaviour' => ['standard', 'credit'], 'sort_order' => 7],
            ['slug' => 'manufacturing', 'name' => 'Manufacturing', 'modules' => ['dashboard', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'production', 'branches'], 'inventory_behaviour' => ['raw_materials', 'bom'], 'sort_order' => 8],
        ];
        foreach ($profiles as $p) {
            IndustryProfile::updateOrCreate(['slug' => $p['slug']], array_merge($p, [
                'description' => $p['name'].' industry profile.',
                'product_attributes' => [], 'pos_layout' => ['standard'], 'report_keys' => ['sales', 'stock'],
            ]));
        }

        $plans = [
            ['slug' => 'basic', 'name' => 'Basic', 'monthly_price' => 999, 'yearly_price' => 9990, 'trial_days' => 14, 'user_limit' => 3, 'branch_limit' => 1, 'product_limit' => 500, 'storage_limit_mb' => 1024, 'grace_period_days' => 7, 'sort_order' => 1,
             'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'settings'],
             'features' => ['pos.barcode_scan', 'pos.discount', 'products.import', 'reports.export_pdf']],
            ['slug' => 'sme', 'name' => 'SME', 'monthly_price' => 2499, 'yearly_price' => 24990, 'trial_days' => 14, 'user_limit' => 10, 'branch_limit' => 3, 'product_limit' => 5000, 'storage_limit_mb' => 5120, 'grace_period_days' => 7, 'sort_order' => 2,
             'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'branches', 'wholesale', 'variants', 'batches', 'expiry', 'promotions', 'settings'],
             'features' => ['pos.barcode_scan', 'pos.discount', 'pos.partial_payment', 'pos.returns', 'inventory.transfers', 'inventory.adjustments', 'products.import', 'reports.export_pdf', 'reports.export_excel', 'branches.create']],
            ['slug' => 'professional', 'name' => 'Professional', 'monthly_price' => 4999, 'yearly_price' => 49990, 'trial_days' => 14, 'user_limit' => 25, 'branch_limit' => 10, 'product_limit' => 20000, 'storage_limit_mb' => 20480, 'grace_period_days' => 7, 'sort_order' => 3,
             'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'branches', 'wholesale', 'variants', 'batches', 'expiry', 'promotions', 'accounting', 'hr', 'serials', 'settings'],
             'features' => ['pos.barcode_scan', 'pos.discount', 'pos.partial_payment', 'pos.returns', 'inventory.transfers', 'inventory.adjustments', 'purchases.approvals', 'expenses.approvals', 'accounting.journals', 'accounting.reports', 'hr.payroll', 'products.import', 'reports.export_pdf', 'reports.export_excel', 'branches.create', 'users.invite']],
            ['slug' => 'enterprise', 'name' => 'Enterprise', 'monthly_price' => 9999, 'yearly_price' => 99990, 'trial_days' => 30, 'user_limit' => 100, 'branch_limit' => 50, 'product_limit' => 100000, 'storage_limit_mb' => 102400, 'grace_period_days' => 7, 'sort_order' => 4,
             'modules' => ['dashboard', 'pos', 'sales', 'products', 'inventory', 'purchases', 'customers', 'suppliers', 'expenses', 'reports', 'branches', 'wholesale', 'variants', 'batches', 'expiry', 'promotions', 'accounting', 'hr', 'serials', 'pharmacy', 'production', 'settings'],
             'features' => ['pos.barcode_scan', 'pos.discount', 'pos.partial_payment', 'pos.returns', 'inventory.transfers', 'inventory.adjustments', 'inventory.fefo', 'purchases.approvals', 'expenses.approvals', 'accounting.journals', 'accounting.reports', 'hr.payroll', 'pharmacy.prescriptions', 'pharmacy.batch_recall', 'production.bom', 'production.quality', 'products.import', 'reports.export_pdf', 'reports.export_excel', 'branches.create', 'users.invite']],
        ];
        foreach ($plans as $planData) {
            $moduleKeys = $planData['modules'];
            $featureKeys = $planData['features'];
            unset($planData['modules'], $planData['features']);
            $plan = SubscriptionPlan::updateOrCreate(['slug' => $planData['slug']], $planData);
            $plan->modules()->sync(ModuleRegistry::whereIn('key', $moduleKeys)->pluck('id'));
            $plan->features()->sync(FeatureRegistry::whereIn('key', $featureKeys)->pluck('id'));
        }

        $permissions = [
            ['key' => 'products.view', 'name' => 'View products', 'module_key' => 'products'],
            ['key' => 'products.manage', 'name' => 'Manage products', 'module_key' => 'products'],
            ['key' => 'sales.create', 'name' => 'Create sales / POS', 'module_key' => 'pos'],
            ['key' => 'sales.view', 'name' => 'View sales', 'module_key' => 'sales'],
            ['key' => 'inventory.manage', 'name' => 'Manage inventory', 'module_key' => 'inventory'],
            ['key' => 'purchases.manage', 'name' => 'Manage purchases', 'module_key' => 'purchases'],
            ['key' => 'customers.manage', 'name' => 'Manage customers', 'module_key' => 'customers'],
            ['key' => 'suppliers.manage', 'name' => 'Manage suppliers', 'module_key' => 'suppliers'],
            ['key' => 'accounting.view', 'name' => 'View accounting', 'module_key' => 'accounting'],
            ['key' => 'accounting.manage', 'name' => 'Manage accounting', 'module_key' => 'accounting'],
            ['key' => 'accounting.post', 'name' => 'Post journal entries', 'module_key' => 'accounting'],
            ['key' => 'accounting.reverse', 'name' => 'Reverse journal entries', 'module_key' => 'accounting'],
            ['key' => 'accounting.reports', 'name' => 'View financial reports', 'module_key' => 'accounting'],
            ['key' => 'accounting.accounts.manage', 'name' => 'Manage chart of accounts', 'module_key' => 'accounting'],
            ['key' => 'accounting.expenses.manage', 'name' => 'Manage expenses', 'module_key' => 'accounting'],
            ['key' => 'accounting.bank.manage', 'name' => 'Manage cash and bank', 'module_key' => 'accounting'],
            ['key' => 'accounting.periods.manage', 'name' => 'Manage accounting periods', 'module_key' => 'accounting'],
            ['key' => 'hr.view', 'name' => 'View HR', 'module_key' => 'hr'],
            ['key' => 'hr.manage', 'name' => 'Manage HR records', 'module_key' => 'hr'],
            ['key' => 'hr.payroll', 'name' => 'Run and pay payroll', 'module_key' => 'hr'],
            ['key' => 'pharmacy.view', 'name' => 'View pharmacy', 'module_key' => 'pharmacy'],
            ['key' => 'pharmacy.manage', 'name' => 'Manage pharmacy', 'module_key' => 'pharmacy'],
            ['key' => 'pharmacy.prescriptions.view', 'name' => 'View prescriptions', 'module_key' => 'pharmacy'],
            ['key' => 'pharmacy.prescriptions.manage', 'name' => 'Manage prescriptions', 'module_key' => 'pharmacy'],
            ['key' => 'pharmacy.dispense', 'name' => 'Dispense medicines', 'module_key' => 'pharmacy'],
            ['key' => 'pharmacy.recall.manage', 'name' => 'Manage batch recalls', 'module_key' => 'pharmacy'],
            ['key' => 'pharmacy.batch.manage', 'name' => 'Manage batches and quarantine', 'module_key' => 'pharmacy'],
            ['key' => 'pharmacy.reports', 'name' => 'View pharmacy reports', 'module_key' => 'pharmacy'],
            ['key' => 'manufacturing.view', 'name' => 'View manufacturing', 'module_key' => 'production'],
            ['key' => 'manufacturing.manage', 'name' => 'Manage manufacturing', 'module_key' => 'production'],
            ['key' => 'manufacturing.bom.manage', 'name' => 'Manage bills of materials', 'module_key' => 'production'],
            ['key' => 'manufacturing.plan.manage', 'name' => 'Manage production plans', 'module_key' => 'production'],
            ['key' => 'manufacturing.order.manage', 'name' => 'Manage production orders', 'module_key' => 'production'],
            ['key' => 'manufacturing.material.issue', 'name' => 'Issue and return production materials', 'module_key' => 'production'],
            ['key' => 'manufacturing.production.execute', 'name' => 'Execute production and completions', 'module_key' => 'production'],
            ['key' => 'manufacturing.quality.manage', 'name' => 'Manage quality inspections, rework and scrap', 'module_key' => 'production'],
            ['key' => 'manufacturing.cost.view', 'name' => 'View manufacturing costs', 'module_key' => 'production'],
            ['key' => 'manufacturing.reports', 'name' => 'View manufacturing reports', 'module_key' => 'production'],
            ['key' => 'settings.manage', 'name' => 'Manage settings', 'module_key' => 'settings'],
        ];
        foreach ($permissions as $perm) {
            Permission::updateOrCreate(['key' => $perm['key']], $perm);
        }
    }
}
