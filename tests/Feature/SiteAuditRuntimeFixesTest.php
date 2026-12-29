<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Attendance\Presentation\AttendancePage;
use App\Modules\Organization\Application\PermissionAccess;
use App\Modules\Organization\Application\SyncAdministratorPermissions;
use App\Modules\Organization\Domain\Company;
use App\Modules\Projects\Application\TenderActions;
use App\Modules\Projects\Presentation\TenderPage;
use App\Modules\Sales\Domain\Quotation;
use App\Modules\Sales\Domain\QuotationTerm;
use App\Modules\Sales\Presentation\QuotationDetailsPage;
use App\Modules\Sales\Presentation\QuotationFormPage;
use App\Modules\Sales\Presentation\SalesOrderFormPage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class SiteAuditRuntimeFixesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        if (! DB::table('companies')->where('id', 1)->exists()) {
            Company::factory()->create([
                'setup_complete' => true,
                'legal_name' => 'شركة تكنيكال باور للاختبار',
                'address' => 'القاهرة',
            ]);
        } else {
            DB::table('companies')->where('id', 1)->update([
                'setup_complete' => true,
                'legal_name' => 'شركة تكنيكال باور للاختبار',
                'address' => 'القاهرة',
            ]);
        }
    }

    private function makeAdmin(): User
    {
        $user = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
        ]);
        $roleId = DB::table('roles')->where('code', 'Administrator')->value('id');
        if (! $roleId) {
            $roleId = DB::table('roles')->insertGetId([
                'code' => 'Administrator',
                'name' => 'مدير النظام',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        DB::table('user_roles')->insertOrIgnore(['user_id' => $user->id, 'role_id' => $roleId]);
        app(SyncAdministratorPermissions::class)->execute();
        PermissionAccess::forgetRequestSnapshot();

        return $user;
    }

    private function makeBranch(): int
    {
        $existing = DB::table('branches')->where('company_id', 1)->where('active', true)->value('id');
        if ($existing) {
            return (int) $existing;
        }

        return (int) DB::table('branches')->insertGetId([
            'company_id' => 1,
            'code' => 'AUD-BR-'.Str::upper(Str::random(4)),
            'name' => 'فرع اختبار المراجعة',
            'address' => 'القاهرة',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_quotation_form_clearing_terms_does_not_throw_22p02_and_validates_empty_import(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        $paymentTerm = QuotationTerm::factory()->create([
            'kind' => 'payment',
            'active' => true,
            'body' => '50% مقدم و50% عند التسليم',
        ]);
        $deliveryTerm = QuotationTerm::factory()->create([
            'kind' => 'delivery',
            'active' => true,
            'body' => 'التسليم خلال 14 يوم عمل',
        ]);

        Livewire::test(QuotationFormPage::class)
            ->set('form.payment_term_id', (string) $paymentTerm->id)
            ->assertSet('form.payment_terms', '50% مقدم و50% عند التسليم')
            ->set('form.payment_term_id', '')
            ->assertSet('form.payment_terms', '')
            ->set('form.payment_term_id', 'abc')
            ->assertSet('form.payment_terms', '')
            ->set('form.delivery_term_id', (string) $deliveryTerm->id)
            ->assertSet('form.delivery_terms', 'التسليم خلال 14 يوم عمل')
            ->set('form.delivery_term_id', '')
            ->assertSet('form.delivery_terms', '')
            ->call('previewImport')
            ->assertHasErrors(['importFile']);
    }

    public function test_sales_order_form_clearing_terms_does_not_throw_22p02(): void
    {
        $admin = $this->makeAdmin();
        $this->makeBranch();
        $this->actingAs($admin);

        $paymentTerm = QuotationTerm::factory()->create([
            'kind' => 'payment',
            'active' => true,
            'body' => 'دفع آجل 30 يومًا',
        ]);
        $deliveryTerm = QuotationTerm::factory()->create([
            'kind' => 'delivery',
            'active' => true,
            'body' => 'تسليم بمخزن العميل',
        ]);

        Livewire::test(SalesOrderFormPage::class)
            ->set('paymentTermId', (string) $paymentTerm->id)
            ->assertSet('form.payment_terms', 'دفع آجل 30 يومًا')
            ->set('paymentTermId', '')
            ->assertSet('form.payment_terms', 'دفع آجل 30 يومًا')
            ->set('paymentTermId', 'not-an-id')
            ->assertSet('form.payment_terms', 'دفع آجل 30 يومًا')
            ->set('deliveryTermId', (string) $deliveryTerm->id)
            ->assertSet('form.delivery_terms', 'تسليم بمخزن العميل')
            ->set('deliveryTermId', '')
            ->assertSet('form.delivery_terms', 'تسليم بمخزن العميل')
            ->set('deliveryTermId', 'invalid')
            ->assertSet('form.delivery_terms', 'تسليم بمخزن العميل');
    }

    public function test_quotation_details_upload_document_validates_null_file(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        $quotation = Quotation::factory()->create([
            'status' => 'draft',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        Livewire::test(QuotationDetailsPage::class, ['quotation' => $quotation->id])
            ->call('uploadDocument')
            ->assertHasErrors(['document']);
    }

    public function test_tender_page_validates_null_attachment_and_boq_and_handles_invalid_date(): void
    {
        $admin = $this->makeAdmin();
        $branchId = $this->makeBranch();
        $this->actingAs($admin);

        $tenderId = app(TenderActions::class)->save($admin->id, null, 0, (string) Str::uuid(), [
            'external_reference' => 'EXT-AUD-'.Str::upper(Str::random(6)),
            'title' => 'مناقصة اختبار المراجعة الشاملة',
            'description' => 'وصف اختباري',
            'issuer' => 'هيئة اختبارية',
            'customer_id' => null,
            'category' => 'supply',
            'branch_id' => $branchId,
            'responsible_id' => $admin->id,
            'published_on' => now('Africa/Cairo')->toDateString(),
            'requirements' => 'متطلبات اختبارية',
            'deadlines' => array_replace(array_fill_keys(TenderActions::DATES, ''), [
                'final_at' => now('Africa/Cairo')->addDays(7)->toIso8601String(),
            ]),
        ]);

        Livewire::test(TenderPage::class, ['tender' => $tenderId])
            ->call('saveAttachment')
            ->assertHasErrors(['uploadTitle', 'file'])
            ->call('importBoq')
            ->assertHasErrors(['boq'])
            ->set('form.deadlines.site_visit_at', 'not-a-valid-date')
            ->set('reason', 'تحديث موعد المعاينة للمراجعة')
            ->call('saveEvent')
            ->assertHasErrors(['operation']);
    }

    public function test_attendance_page_import_validates_null_file(): void
    {
        $admin = $this->makeAdmin();
        $this->makeBranch();
        $this->actingAs($admin);

        Livewire::test(AttendancePage::class)
            ->call('import')
            ->assertHasErrors(['file']);
    }
}
