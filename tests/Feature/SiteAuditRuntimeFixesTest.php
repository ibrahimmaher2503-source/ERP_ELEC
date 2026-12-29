<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Attendance\Presentation\AttendancePage;
use App\Modules\Organization\Application\PermissionAccess;
use App\Modules\Organization\Application\SyncAdministratorPermissions;
use App\Modules\Organization\Domain\Company;
use App\Modules\Organization\Presentation\RolesPage;
use App\Modules\Parties\Domain\Customer;
use App\Modules\Products\Presentation\ProductFormPage;
use App\Modules\Projects\Application\TenderActions;
use App\Modules\Projects\Presentation\TenderPage;
use App\Modules\Sales\Domain\Quotation;
use App\Modules\Sales\Domain\QuotationTerm;
use App\Modules\Sales\Presentation\QuotationDetailsPage;
use App\Modules\Sales\Presentation\QuotationFormPage;
use App\Modules\Sales\Presentation\SalesOrderFormPage;
use App\Modules\WorkshopRepairs\Application\WorkshopActions;
use App\Modules\WorkshopRepairs\Presentation\TemporaryOutsPage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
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

    public function test_tender_export_rejects_array_filters_and_exports_arabic_labels(): void
    {
        $admin = $this->makeAdmin();
        $branchId = $this->makeBranch();
        $this->actingAs($admin);

        app(TenderActions::class)->save($admin->id, null, 0, (string) Str::uuid(), [
            'external_reference' => 'EXP-AUD-'.Str::upper(Str::random(6)),
            'title' => 'مناقصة تصدير عربية',
            'description' => 'وصف اختباري',
            'issuer' => 'هيئة الكهرباء',
            'customer_id' => null,
            'category' => 'supply',
            'branch_id' => $branchId,
            'responsible_id' => $admin->id,
            'published_on' => now('Africa/Cairo')->toDateString(),
            'requirements' => 'متطلبات',
            'deadlines' => array_replace(array_fill_keys(TenderActions::DATES, ''), [
                'final_at' => now('Africa/Cairo')->addDays(7)->toIso8601String(),
            ]),
        ]);

        $this->get('/tenders/exports/xlsx?search[]=bad')
            ->assertSessionHasErrors(['search']);

        $response = $this->get('/tenders/exports/xlsx');
        $response->assertOk();
        $file = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($file)->getActiveSheet();
        $values = $sheet->toArray();
        $flat = implode(' ', array_merge(...$values));
        self::assertStringContainsString('توريد', $flat);
        self::assertStringContainsString('مرصودة', $flat);
    }

    public function test_workshop_export_localizes_status_billing_and_technician_name(): void
    {
        $admin = $this->makeAdmin();
        $branchId = $this->makeBranch();
        $this->actingAs($admin);

        $workshopId = app(WorkshopActions::class)->saveWorkshop($admin->id, null, 0, [
            'code' => 'WS-AUD-'.Str::upper(Str::random(4)),
            'name' => 'ورشة تصدير المراجعة',
            'specialty' => 'قواطع',
            'branch_id' => $branchId,
            'supervisor_id' => $admin->id,
            'warehouse_id' => null,
            'capacity' => 5,
            'schedule' => [['day' => 0, 'start' => '09:00', 'end' => '17:00']],
            'active' => true,
        ]);
        $wsVersion = (int) DB::table('workshops')->where('id', $workshopId)->value('version');
        app(WorkshopActions::class)->member($admin->id, $workshopId, $wsVersion, $admin->id, true);

        $customer = Customer::factory()->create(['status' => 'active']);
        $intakeId = app(WorkshopActions::class)->saveIntake($admin->id, null, 0, (string) Str::uuid(), [
            'branch_id' => $branchId,
            'customer_id' => $customer->id,
            'equipment_description' => 'معدة اختبار التصدير',
            'serial_number' => 'SN-AUD-'.Str::random(6),
            'accessories' => 'كابل تشغيل',
            'reported_fault' => 'عطل اختباري للتصدير',
            'arrival_condition' => 'حالة وصول جيدة جدًا',
            'location' => 'مخزن استلام الورش',
            'customer_owned' => true,
        ]);
        $iv = (int) DB::table('workshop_intakes')->where('id', $intakeId)->value('version');
        app(WorkshopActions::class)->receive($admin->id, $intakeId, $iv, (string) Str::uuid(), now('Africa/Cairo')->toIso8601String(), 'إقرار استلام للاختبار');
        $iv2 = (int) DB::table('workshop_intakes')->where('id', $intakeId)->value('version');
        $jobId = app(WorkshopActions::class)->createJob($admin->id, $intakeId, $iv2, (string) Str::uuid(), $workshopId, 'normal', 'billable');
        $jv = (int) DB::table('workshop_jobs')->where('id', $jobId)->value('version');
        app(WorkshopActions::class)->assign($admin->id, $jobId, $jv, $workshopId, $admin->id, 'تعيين فني للاختبار');

        $response = $this->get('/workshops/exports/xlsx');
        $response->assertOk();
        $file = $response->baseResponse->getFile()->getPathname();
        $values = IOFactory::load($file)->getActiveSheet()->toArray();
        $flat = implode(' ', array_merge(...$values));
        self::assertStringContainsString($admin->name, $flat);
        self::assertStringContainsString('قيد الفحص والتشخيص', $flat);
        self::assertStringContainsString('مدفوع', $flat);
    }

    public function test_temporary_outs_page_resets_pagination_on_filter_change(): void
    {
        $admin = $this->makeAdmin();
        $this->makeBranch();
        $this->actingAs($admin);

        Livewire::test(TemporaryOutsPage::class)
            ->set('paginators.page', 3)
            ->set('search', 'اختبار')
            ->assertSet('paginators.page', 1)
            ->set('paginators.page', 2)
            ->set('kindFilter', 'rental')
            ->assertSet('paginators.page', 1)
            ->set('paginators.page', 2)
            ->set('statusFilter', 'open')
            ->assertSet('paginators.page', 1)
            ->set('paginators.page', 2)
            ->set('overdueOnly', true)
            ->assertSet('paginators.page', 1);
    }

    public function test_product_form_suggested_sku_and_name_handle_non_numeric_ids(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        Livewire::test(ProductFormPage::class)
            ->set('form.category_id', 'not-an-id')
            ->set('form.brand_id', 'invalid')
            ->call('generateSuggestedSku')
            ->call('composeSuggestedName')
            ->assertOk();
    }

    public function test_unsaved_tender_page_returns_422_instead_of_type_error(): void
    {
        $admin = $this->makeAdmin();
        $this->makeBranch();
        $this->actingAs($admin);

        Livewire::test(TenderPage::class)
            ->call('saveAttachment')
            ->assertHasErrors(['operation']);

        Livewire::test(TenderPage::class)
            ->call('importBoq')
            ->assertHasErrors(['operation']);
    }

    public function test_roles_page_renders_validation_summary_on_invalid_role(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        Livewire::test(RolesPage::class)
            ->call('startCreatingRole')
            ->set('roleName', 'مدير النظام')
            ->call('createRole')
            ->assertHasErrors(['roleName'])
            ->assertSee('data-erp-validation', false);
    }
}
