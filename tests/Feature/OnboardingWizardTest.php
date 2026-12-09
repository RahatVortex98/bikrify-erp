<?php

namespace Tests\Feature;

use App\Livewire\Tenant\OnboardingWizard;
use App\Models\Tenant;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OnboardingWizardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function owner(): array
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'secret-password',
            'business_name' => 'Wizard Shop', 'industry_slug' => 'grocery', 'plan_slug' => 'sme',
        ]);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        return [$tenant, $owner->fresh()];
    }

    public function test_wizard_saves_each_step_and_can_resume(): void
    {
        [$tenant, $owner] = $this->owner();
        $this->actingAs($owner);
        $this->get(route('app.onboarding'))->assertOk();

        Livewire::test(OnboardingWizard::class)
            ->set('phone', '01700000000')
            ->set('city', 'Dhaka')
            ->call('saveStep')
            ->assertHasNoErrors()
            ->assertSet('step', 2);
        $this->assertSame(2, $tenant->fresh()->onboarding_step);
        $this->assertSame('01700000000', $tenant->fresh()->phone);

        // Cannot jump ahead of saved progress.
        Livewire::test(OnboardingWizard::class)
            ->call('goToStep', 9)
            ->assertSet('step', 2);
    }

    public function test_wizard_industry_branch_warehouse_and_settings_steps(): void
    {
        [$tenant, $owner] = $this->owner();
        $this->actingAs($owner);
        // Each step is a fresh component mount (as in a real page load),
        // reading saved progress from the database.
        Livewire::test(OnboardingWizard::class)
            ->set('phone', '017')->call('saveStep')->assertHasNoErrors()->assertSet('step', 2);
        Livewire::test(OnboardingWizard::class)
            ->set('industrySlug', 'pharmacy')->set('hybridSlugs', ['grocery'])->call('saveStep')->assertHasNoErrors()->assertSet('step', 3);
        $fresh = $tenant->fresh();
        $this->assertSame('pharmacy', $fresh->industryProfile->slug);
        $this->assertSame(['grocery'], $fresh->hybridIndustrySlugs());
        // Capability keys are module keys, not slugs: primary (pharmacy)
        // plus hybrid (grocery-only) modules must both be present.
        $caps = $fresh->capabilityModuleKeys();
        $this->assertContains('pharmacy', $caps);
        $groceryOnly = array_diff(
            (array) \App\Models\IndustryProfile::where('slug', 'grocery')->first()->modules,
            (array) \App\Models\IndustryProfile::where('slug', 'pharmacy')->first()->modules
        );
        if ($groceryOnly) {
            $this->assertNotEmpty(array_intersect($groceryOnly, $caps));
        }

        Livewire::test(OnboardingWizard::class)
            ->set('branchName', 'Main Branch')->set('newBranchName', 'Uttara Branch')->call('saveStep')->assertHasNoErrors()->assertSet('step', 4);
        $this->assertDatabaseHas('branches', ['tenant_id' => $tenant->id, 'name' => 'Uttara Branch']);

        Livewire::test(OnboardingWizard::class)
            ->set('warehouseName', 'Main Warehouse')->call('saveStep')->assertHasNoErrors()->assertSet('step', 5);
        Livewire::test(OnboardingWizard::class)
            ->set('currency', 'BDT')->set('timezone', 'Asia/Dhaka')->set('defaultTaxPercent', '5')->set('invoicePrefix', 'INV-')->call('saveStep')->assertHasNoErrors()->assertSet('step', 6);
        $this->assertSame('5', $tenant->fresh()->setting('default_tax_percent'));
    }

    public function test_wizard_products_customers_suppliers_are_tenant_scoped(): void
    {
        [$tenant, $owner] = $this->owner();
        $other = app(TenantService::class)->registerTenant([
            'name' => 'Other', 'email' => 'other@example.test', 'password' => 'secret-password',
            'business_name' => 'Other Shop', 'industry_slug' => 'grocery', 'plan_slug' => 'sme',
        ]);
        $this->actingAs($owner);
        Livewire::test(OnboardingWizard::class)->set('phone', '017')->call('saveStep')->assertHasNoErrors();
        Livewire::test(OnboardingWizard::class)->set('industrySlug', 'grocery')->call('saveStep')->assertHasNoErrors();
        Livewire::test(OnboardingWizard::class)->set('branchName', 'Main Branch')->call('saveStep')->assertHasNoErrors();
        Livewire::test(OnboardingWizard::class)->set('warehouseName', 'Main Warehouse')->call('saveStep')->assertHasNoErrors();
        $step6 = Livewire::test(OnboardingWizard::class)
            ->set('currency', 'BDT')->set('timezone', 'Asia/Dhaka')->set('defaultTaxPercent', '0')->set('invoicePrefix', 'INV-')->call('saveStep')->assertHasNoErrors();
        $this->assertSame(6, $step6->get('step'));

        $step6->set('productName', 'Rice 5kg')->set('productSellingPrice', '320')->set('productPurchasePrice', '280')->call('addProduct')->assertHasNoErrors();
        $step7 = Livewire::test(OnboardingWizard::class);
        $step7->set('customerName', 'Rahim')->set('customerCreditLimit', '5000')->call('addCustomer')->assertHasNoErrors();
        $step8 = Livewire::test(OnboardingWizard::class);
        $step8->set('supplierName', 'Dhaka Foods')->call('addSupplier')->assertHasNoErrors();

        $this->assertDatabaseHas('products', ['tenant_id' => $tenant->id, 'name' => 'Rice 5kg']);
        $this->assertDatabaseMissing('products', ['tenant_id' => $other->id, 'name' => 'Rice 5kg']);
        $this->assertDatabaseHas('customers', ['tenant_id' => $tenant->id, 'name' => 'Rahim']);
        $this->assertDatabaseHas('suppliers', ['tenant_id' => $tenant->id, 'name' => 'Dhaka Foods']);

        Livewire::test(OnboardingWizard::class)->call('finish');
        $fresh = $tenant->fresh();
        $this->assertNotNull($fresh->onboarding_completed_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'onboarding.completed', 'tenant_id' => $tenant->id]);
    }

    public function test_staff_user_cannot_use_onboarding_wizard(): void
    {
        [$tenant, $owner] = $this->owner();
        $staff = \App\Models\User::create([
            'name' => 'Staff', 'email' => 'staff@example.test', 'password' => bcrypt('secret-password'),
            'tenant_id' => $tenant->id, 'role' => 'staff',
        ]);
        $staff->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($staff->fresh())->get(route('app.onboarding'))->assertForbidden();
    }
}
