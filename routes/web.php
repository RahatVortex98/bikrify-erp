<?php

use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\PublicSiteController;
use App\Http\Controllers\TenantDashboardController;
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

// ---------- Auth ----------
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:5,1');
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store']);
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

// ---------- Tenant app ----------
Route::middleware(['auth', 'tenant', 'subscription.usable'])->prefix('app')->name('app.')->group(function (): void {
    Route::get('/dashboard', [TenantDashboardController::class, 'index'])->name('dashboard');
    Route::post('/billing/payment', [BillingController::class, 'submitPayment'])->name('billing.payment');
});

// Billing notice is reachable even when the subscription is not usable.
Route::middleware(['auth', 'tenant'])->group(function (): void {
    Route::get('/billing', [BillingController::class, 'notice'])->name('billing.notice');
});

// ---------- Super Admin ----------
Route::middleware(['auth', 'platform.admin'])->prefix('admin')->name('admin.')->group(function (): void {
    Route::get('/dashboard', [AdminDashboardController::class, 'dashboard'])->name('dashboard');
    Route::get('/businesses', [AdminDashboardController::class, 'tenants'])->name('tenants');
    Route::get('/businesses/{tenant}', [AdminDashboardController::class, 'tenantShow'])->name('tenants.show');
    Route::patch('/businesses/{tenant}', [AdminDashboardController::class, 'tenantUpdate'])->name('tenants.update');
    Route::get('/payments', [AdminDashboardController::class, 'payments'])->name('payments');
    Route::post('/payments/{payment}/review', [AdminDashboardController::class, 'paymentReview'])->name('payments.review');
    Route::get('/plans', [AdminDashboardController::class, 'plans'])->name('plans');
});
