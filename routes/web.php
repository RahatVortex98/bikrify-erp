<?php

use App\Http\Controllers\AccountingExportController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\BusinessCreateController;
use App\Http\Controllers\Admin\SubscriptionAdminController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\HrAccessController;
use App\Http\Controllers\ManufacturingExportController;
use App\Http\Controllers\PharmacyAccessController;
use App\Http\Controllers\PharmacyExportController;
use App\Http\Controllers\InvitationAcceptController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\ProductExportController;
use App\Http\Controllers\ProductImageController;
use App\Http\Controllers\PublicSiteController;
use App\Http\Controllers\TenantDashboardController;
use App\Http\Controllers\TenantSettingsController;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// ---------- Public website ----------
Route::get('/', [PublicSiteController::class, 'home'])->name('home');
Route::get('/features', fn () => app(PublicSiteController::class)->page('features'))->name('features');
Route::get('/industries', fn () => app(PublicSiteController::class)->page('industries'))->name('industries');
Route::get('/solutions', fn () => app(PublicSiteController::class)->page('solutions'))->name('solutions');
Route::get('/pricing', fn () => app(PublicSiteController::class)->page('pricing'))->name('pricing');
Route::get('/about', fn () => app(PublicSiteController::class)->page('about'))->name('about');
Route::get('/contact', fn () => app(PublicSiteController::class)->page('contact'))->name('contact');
Route::get('/privacy', fn () => app(PublicSiteController::class)->page('privacy'))->name('privacy');
Route::get('/terms', fn () => app(PublicSiteController::class)->page('terms'))->name('terms');
Route::post('/demo-request', [PublicSiteController::class, 'demo'])->name('demo.request');

// Invitation acceptance (guest, token-scoped).
Route::get('/invitations/{token}/accept', [InvitationAcceptController::class, 'show'])->name('invitations.accept');
Route::post('/invitations/{token}/accept', [InvitationAcceptController::class, 'store'])->middleware('throttle:5,1');

// ---------- Auth ----------
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:5,1');
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store']);
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])->middleware('throttle:5,1')->name('password.update');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::get('/email/verify', fn () => view('auth.verify-email'))->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
        $request->fulfill();
        return redirect()->route('app.dashboard')->with('status', 'Email verified.');
    })->middleware('signed')->name('verification.verify');
    Route::post('/email/verification-notification', function (Request $request) {
        $request->user()->sendEmailVerificationNotification();
        return back()->with('status', 'Verification link sent.');
    })->middleware('throttle:3,1')->name('verification.send');
});

// ---------- Tenant app (verified + usable subscription) ----------
// Phase 2 fix: email verification is now enforced here. Billing stays
// reachable without verification/subscription so tenants can pay.
Route::middleware(['auth', 'tenant', 'verified', 'subscription.usable'])->prefix('app')->name('app.')->group(function (): void {
    Route::get('/dashboard', [TenantDashboardController::class, 'index'])->name('dashboard');
    Route::get('/onboarding', [OnboardingController::class, 'show'])->name('onboarding');
    Route::get('/settings', [TenantSettingsController::class, 'profile'])->name('settings');
    Route::patch('/settings', [TenantSettingsController::class, 'updateProfile'])->name('settings.update');
    Route::patch('/settings/industry', [TenantSettingsController::class, 'updateIndustry'])->name('settings.industry');
    Route::get('/settings/branches', [TenantSettingsController::class, 'branches'])->name('settings.branches');
    Route::post('/settings/branches', [TenantSettingsController::class, 'storeBranch'])->name('settings.branches.store');
    Route::post('/settings/warehouses', [TenantSettingsController::class, 'storeWarehouse'])->name('settings.warehouses.store');
    Route::get('/settings/team', [TenantSettingsController::class, 'team'])->name('settings.team');
    Route::post('/settings/team/branches', [TenantSettingsController::class, 'updateUserBranches'])->name('settings.team.branches');
    Route::post('/settings/team/status', [TenantSettingsController::class, 'updateUserStatus'])->name('settings.team.status');
    Route::post('/settings/team/invitations', [TenantSettingsController::class, 'storeInvitation'])->name('settings.team.invitations.store');
    Route::post('/settings/team/invitations/cancel', [TenantSettingsController::class, 'cancelInvitation'])->name('settings.team.invitations.cancel');
    Route::get('/billing/history', [BillingController::class, 'history'])->name('billing.history');
    Route::get('/billing/change-plan', [BillingController::class, 'changePlanForm'])->name('billing.change-plan');
    Route::post('/billing/change-plan', [BillingController::class, 'storeChangePlan'])->name('billing.change-plan.store');
    Route::post('/billing/change-plan/cancel', [BillingController::class, 'cancelChangeRequest'])->name('billing.change-plan.cancel');

    // ---------- Phase 3: catalog & inventory ----------
    Route::middleware('entitled:module,products')->group(function (): void {
        Route::get('/products', fn () => view('app.products'))->name('products');
        Route::get('/catalog', fn () => view('app.catalog'))->name('catalog');
        Route::get('/products/export', [ProductExportController::class, 'export'])->name('products.export');
        Route::get('/product-images/{image}', [ProductImageController::class, 'show'])->name('product-images.show');
        Route::get('/products/{product}/image', [ProductImageController::class, 'productPrimary'])->name('products.image');
    });
    Route::middleware('entitled:module,inventory')->group(function (): void {
        Route::get('/inventory', fn () => view('app.inventory'))->name('inventory');
        Route::get('/inventory/operations', fn () => view('app.inventory-operations'))->name('inventory.operations');
        Route::get('/inventory/counts', fn () => view('app.inventory-counts'))->name('inventory.counts');
    });
    Route::middleware('entitled:feature,inventory.transfers')->group(function (): void {
        Route::get('/inventory/transfers', fn () => view('app.inventory-transfers'))->name('inventory.transfers');
    });
    Route::middleware('entitled:feature,inventory.adjustments')->group(function (): void {
        Route::get('/inventory/adjustments', fn () => view('app.inventory-adjustments'))->name('inventory.adjustments');
    });

    // ---------- Phase 4: purchases & suppliers ----------
    Route::middleware('entitled:module,purchases')->group(function (): void {
        Route::get('/purchases', fn () => view('app.purchases'))->name('purchases');
    });
    Route::middleware('entitled:module,suppliers')->group(function (): void {
        Route::get('/suppliers', fn () => view('app.suppliers'))->name('suppliers');
    });

    // ---------- Phase 5: sales & POS ----------
    Route::middleware('entitled:module,pos')->group(function (): void {
        Route::get('/pos', fn () => view('app.pos'))->name('pos');
        Route::get('/registers', fn () => view('app.registers'))->name('registers');
    });
    Route::middleware('entitled:module,sales')->group(function (): void {
        Route::get('/sales', fn () => view('app.sales'))->name('sales');
    });
    Route::middleware('entitled:module,customers')->group(function (): void {
        Route::get('/customers', fn () => view('app.customers'))->name('customers');
    });
    Route::middleware('entitled:module,reports')->group(function (): void {
        Route::get('/reports', fn () => view('app.reports'))->name('reports');
    });
    Route::middleware('entitled:module,expenses')->group(function (): void {
        Route::get('/expenses', fn () => view('app.expenses'))->name('expenses');
    });
    Route::middleware('entitled:module,accounting')->group(function (): void {
        Route::get('/accounting', fn () => view('app.accounting'))->name('accounting');
        Route::get('/accounting/chart', fn () => view('app.accounting-chart'))->name('accounting.chart');
        Route::get('/accounting/journals', fn () => view('app.accounting-journals'))->name('accounting.journals');
        Route::get('/accounting/ledger', fn () => view('app.accounting-ledger'))->name('accounting.ledger');
        Route::get('/accounting/reports', fn () => view('app.accounting-reports'))->name('accounting.reports');
        Route::get('/accounting/cash-bank', fn () => view('app.cash-bank'))->name('accounting.cash-bank');
        Route::get('/accounting/receivables', fn () => view('app.receivables'))->name('accounting.receivables');
        Route::get('/accounting/payables', fn () => view('app.payables'))->name('accounting.payables');
        Route::get('/accounting/settings', fn () => view('app.accounting-settings'))->name('accounting.settings');
        Route::get('/accounting/export', [AccountingExportController::class, 'export'])->name('accounting.export');
        Route::get('/accounting/expenses/{expense}/attachment', [AccountingExportController::class, 'expenseAttachment'])->name('accounting.expense-attachment');
    });
    Route::middleware('entitled:module,hr')->group(function (): void {
        Route::get('/hr', fn () => view('app.hr'))->name('hr');
        Route::get('/hr/employees', fn () => view('app.hr-employees'))->name('hr.employees');
        Route::get('/hr/attendance', fn () => view('app.hr-attendance'))->name('hr.attendance');
        Route::get('/hr/leave', fn () => view('app.hr-leave'))->name('hr.leave');
        Route::get('/hr/payroll', fn () => view('app.hr-payroll'))->name('hr.payroll');
        Route::get('/hr/advances', fn () => view('app.hr-advances'))->name('hr.advances');
        Route::get('/hr/settings', fn () => view('app.hr-settings'))->name('hr.settings');
        Route::get('/hr/payslips/{item}', [HrAccessController::class, 'payslip'])->name('hr.payslip');
        Route::get('/hr/documents/{document}', [HrAccessController::class, 'document'])->name('hr.document');
    });
    Route::middleware('entitled:module,pharmacy')->group(function (): void {
        Route::get('/pharmacy', fn () => view('app.pharmacy'))->name('pharmacy');
        Route::get('/pharmacy/medicines', fn () => view('app.pharmacy-medicines'))->name('pharmacy.medicines');
        Route::get('/pharmacy/batches', fn () => view('app.pharmacy-batches'))->name('pharmacy.batches');
        Route::get('/pharmacy/prescriptions', fn () => view('app.pharmacy-prescriptions'))->name('pharmacy.prescriptions');
        Route::get('/pharmacy/dispense', fn () => view('app.pharmacy-dispense'))->name('pharmacy.dispense');
        Route::get('/pharmacy/recalls', fn () => view('app.pharmacy-recalls'))->name('pharmacy.recalls');
        Route::get('/pharmacy/reports', fn () => view('app.pharmacy-reports'))->name('pharmacy.reports');
        Route::get('/pharmacy/settings', fn () => view('app.pharmacy-settings'))->name('pharmacy.settings');
        Route::get('/pharmacy/prescriptions/{prescription}/attachment', [PharmacyAccessController::class, 'prescriptionAttachment'])->name('pharmacy.prescription.attachment');
        Route::get('/pharmacy/recalls/{recall}/document', [PharmacyAccessController::class, 'recallDocument'])->name('pharmacy.recall.document');
        Route::get('/pharmacy/export/{report}', [PharmacyExportController::class, 'export'])->name('pharmacy.export');
    });
    Route::middleware('entitled:module,production')->group(function (): void {
        Route::get('/manufacturing', fn () => view('app.manufacturing'))->name('manufacturing');
        Route::get('/manufacturing/boms', fn () => view('app.manufacturing-boms'))->name('manufacturing.boms');
        Route::get('/manufacturing/plans', fn () => view('app.manufacturing-plans'))->name('manufacturing.plans');
        Route::get('/manufacturing/orders', fn () => view('app.manufacturing-orders'))->name('manufacturing.orders');
        Route::get('/manufacturing/quality', fn () => view('app.manufacturing-quality'))->name('manufacturing.quality');
        Route::get('/manufacturing/reports', fn () => view('app.manufacturing-reports'))->name('manufacturing.reports');
        Route::get('/manufacturing/export/{report}', [ManufacturingExportController::class, 'export'])->name('manufacturing.export');
    });
});

// Billing: reachable without a usable subscription (and without verification)
// so expired/unverified tenants can always submit payment. Scoped to the
// resolved tenant only — no tenant ID is ever taken from the request.
Route::middleware(['auth', 'tenant'])->group(function (): void {
    Route::get('/billing', [BillingController::class, 'notice'])->name('billing.notice');
    Route::post('/billing/payment', [BillingController::class, 'submitPayment'])->name('billing.payment');
    Route::get('/app/logo', [TenantSettingsController::class, 'logo'])->name('app.logo');
});

// ---------- Super Admin ----------
Route::middleware(['auth', 'platform.admin'])->prefix('admin')->name('admin.')->group(function (): void {
    Route::get('/dashboard', [AdminDashboardController::class, 'dashboard'])->name('dashboard');
    Route::get('/businesses', [AdminDashboardController::class, 'tenants'])->name('tenants');
    Route::get('/businesses/create', [BusinessCreateController::class, 'create'])->name('tenants.create');
    Route::post('/businesses', [BusinessCreateController::class, 'store'])->name('tenants.store');
    Route::get('/businesses/{tenant}', [AdminDashboardController::class, 'tenantShow'])->name('tenants.show');
    Route::patch('/businesses/{tenant}', [AdminDashboardController::class, 'tenantUpdate'])->name('tenants.update');
    Route::post('/businesses/{tenant}/assign-plan', [SubscriptionAdminController::class, 'assignPlan'])->name('tenants.assign-plan');
    Route::get('/payments', [AdminDashboardController::class, 'payments'])->name('payments');
    Route::post('/payments/{payment}/review', [AdminDashboardController::class, 'paymentReview'])->name('payments.review');
    Route::get('/packages', fn () => view('admin.packages'))->name('packages');
    Route::get('/plans', fn () => redirect()->route('admin.packages'))->name('plans');
    Route::get('/industry-profiles', fn () => view('admin.industry-profiles'))->name('industry-profiles');
    Route::get('/subscriptions', [SubscriptionAdminController::class, 'subscriptions'])->name('subscriptions');
    Route::get('/change-requests', [SubscriptionAdminController::class, 'changeRequests'])->name('change-requests');
    Route::post('/change-requests/{changeRequest}/review', [SubscriptionAdminController::class, 'reviewChangeRequest'])->name('change-requests.review');
    Route::get('/agreements', fn () => view('admin.agreements'))->name('agreements');
    Route::get('/audit-logs', [SubscriptionAdminController::class, 'auditLogs'])->name('audit-logs');
    Route::get('/demo-requests', [SubscriptionAdminController::class, 'demoRequests'])->name('demo-requests');
    Route::patch('/demo-requests/{demo}', [SubscriptionAdminController::class, 'demoRequestUpdate'])->name('demo-requests.update');
});
