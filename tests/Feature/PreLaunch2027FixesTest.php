<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Organization\Application\PermissionAccess;
use App\Modules\Organization\Application\SyncAdministratorPermissions;
use App\Modules\Organization\Domain\Company;
use App\Modules\Organization\Presentation\UserAccessSection;
use App\Modules\Parties\Domain\Customer;
use App\Modules\Parties\Presentation\CatalogPage as CustomersCatalogPage;
use App\Modules\Parties\Presentation\SupplierCatalogPage;
use App\Modules\Products\Application\ProductActions;
use App\Modules\Products\Domain\Category;
use App\Modules\Products\Domain\Product;
use App\Modules\Products\Domain\Unit;
use App\Modules\Products\Presentation\CatalogPage;
use App\Modules\Sales\Application\QuotationActions;
use App\Modules\Sales\Application\SalesOrderActions;
use App\Modules\Sales\Application\SalesOrderQuery;
use App\Modules\WorkshopRepairs\Application\TemporaryOutActions;
use App\Modules\WorkshopRepairs\Application\TemporaryOutQuery;
use App\Modules\WorkshopRepairs\Application\WorkshopActions;
use App\Modules\WorkshopRepairs\Application\WorkshopDocuments;
use App\Modules\WorkshopRepairs\Presentation\JobPage;
use App\Modules\WorkshopRepairs\Presentation\WorkshopDisplay;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class PreLaunch2027FixesTest extends TestCase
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

    private function makeAdmin(bool $verified = true): User
    {
        $user = User::factory()->create([
            'active' => true,
            'email_verified_at' => $verified ? now() : null,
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
            'code' => 'PL-BR-'.Str::upper(Str::random(4)),
            'name' => 'فرع اختبار ما قبل التشغيل',
            'address' => 'القاهرة',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeUnit(): int
    {
        $unit = Unit::where('active', true)->first();
        if ($unit) {
            return (int) $unit->id;
        }

        return (int) Unit::create([
            'code' => 'PCS-'.Str::upper(Str::random(3)),
            'name' => 'قطعة',
            'dimension' => 'count',
            'active' => true,
        ])->id;
    }

    public function test_item_12_user_access_section_renders_for_verified_unverified_and_regular_users(): void
    {
        $viewer = $this->makeAdmin(true);
        $unverifiedAdmin = $this->makeAdmin(false);
        $regular = User::factory()->create(['active' => true, 'email_verified_at' => now()]);

        $this->actingAs($viewer);

        $scopeMap = app(PermissionAccess::class)->warehouseScopeMap($unverifiedAdmin->id, $viewer->id);
        self::assertIsArray($scopeMap);

        Livewire::test(UserAccessSection::class, ['user' => $unverifiedAdmin->id])
            ->assertOk();

        Livewire::test(UserAccessSection::class, ['user' => $regular->id])
            ->assertOk();
    }

    public function test_item_4_and_5_workshop_assign_reason_isolation_and_estimated_days(): void
    {
        $admin = $this->makeAdmin(true);
        $branchId = $this->makeBranch();
        DB::table('user_branch_scopes')->insertOrIgnore(['user_id' => $admin->id, 'branch_id' => $branchId]);

        $this->actingAs($admin);

        $workshopId = app(WorkshopActions::class)->saveWorkshop($admin->id, null, 0, [
            'code' => 'WS-'.Str::upper(Str::random(4)),
            'name' => 'ورشة اختبار 2027',
            'specialty' => 'قواطع كهربائية',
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
            'equipment_description' => 'قاطع اختبار رئيسي ثلاثي الأقطاب',
            'serial_number' => 'SN-PL-'.Str::random(6),
            'accessories' => 'لا توجد ملحقات إضافية',
            'reported_fault' => 'عطل اختبار فحص وتشخيص',
            'arrival_condition' => 'حالة وصول سليمة ظاهريًا',
            'customer_owned' => true,
            'location' => 'مخزن الاستلام',
        ]);
        app(WorkshopActions::class)->receive($admin->id, $intakeId, 1, (string) Str::uuid(), now('Africa/Cairo')->subHour()->toIso8601String(), 'تم استلام العهدة للتجربة');
        $jobId = app(WorkshopActions::class)->createJob($admin->id, $intakeId, 2, (string) Str::uuid(), $workshopId, 'normal', 'billable');

        // Short reason (< 5 chars) fails under assignReason
        Livewire::test(JobPage::class, ['job' => $jobId])
            ->set('technicianId', (string) $admin->id)
            ->set('assignReason', 'قصير')
            ->call('assign')
            ->assertHasErrors(['assignReason']);

        // Five spaces also fail after trim
        Livewire::test(JobPage::class, ['job' => $jobId])
            ->set('technicianId', (string) $admin->id)
            ->set('assignReason', '     ')
            ->call('assign')
            ->assertHasErrors(['assignReason']);

        // Valid Arabic reason succeeds even when transferReason is empty
        Livewire::test(JobPage::class, ['job' => $jobId])
            ->set('technicianId', (string) $admin->id)
            ->set('assignReason', 'إسناد فني للتشخيص الفوري')
            ->set('transferReason', '')
            ->call('assign')
            ->assertHasNoErrors();

        // Valid English reason succeeds
        Livewire::test(JobPage::class, ['job' => $jobId])
            ->set('technicianId', (string) $admin->id)
            ->set('assignReason', 'Assigned for testing')
            ->call('assign')
            ->assertHasNoErrors();

        // Item 5: Diagnosis saves estimated_days and shows no minutes label
        Livewire::test(JobPage::class, ['job' => $jobId])
            ->assertDontSee('الدقائق المقدرة')
            ->assertSee('المدة المقدرة (بالأيام)')
            ->set('diagnosis.fault_classification', 'عطل ميكانيكي')
            ->set('diagnosis.diagnosis', 'تشخيص واضح ومفصل للقاطع')
            ->set('diagnosis.planned_work', 'استبدال السوسته ومعايرة الفصل')
            ->set('diagnosis.estimated_days', '1.5')
            ->set('diagnosis.required_tests', [['name' => 'اختبار عزل', 'required' => true]])
            ->call('diagnose')
            ->assertHasNoErrors();

        $job = DB::table('workshop_jobs')->find($jobId);
        self::assertSame('1.50', (string) $job->estimated_days);
        self::assertSame(2160, (int) $job->estimated_minutes);
        self::assertSame('1.5 يوم', WorkshopDisplay::formatDays('1.5'));
        self::assertSame('يومان', WorkshopDisplay::formatDays('2'));
        self::assertSame('يوم واحد', WorkshopDisplay::formatDays('1'));
    }

    public function test_item_9_legacy_workshop_pdf_snapshot_serves_localized_arabic_pdf_without_mutating_db(): void
    {
        $admin = $this->makeAdmin(true);
        $branchId = $this->makeBranch();
        $this->actingAs($admin);

        $snapshot = [
            'company' => ['legal_name' => 'شركة تكنيكال باور', 'address' => 'القاهرة', 'tax_registration' => '123-456-789', 'logo_data_uri' => null],
            'number' => 'WR-2026-999999',
            'date' => '2026-12-01',
            'revision' => 1,
            'content' => [
                'title' => 'تقرير إصلاح واختبار معدة',
                'fields' => ['الحالة' => 'waiting_approval', 'نوع الفوترة' => 'billable'],
                'columns' => ['الفحص', 'النتيجة', 'الملاحظات'],
                'rows' => [['اختبار عزل', 'passed', 'سليم']],
                'totals' => [],
            ],
        ];

        $localized = WorkshopDisplay::localizeDocumentSnapshot($snapshot);
        self::assertSame('بانتظار الاعتماد', $localized['content']['fields']['الحالة']);
        self::assertSame('قابل للفوترة', $localized['content']['fields']['نوع الفوترة']);
        self::assertSame('ناجح', $localized['content']['rows'][0][1]);

        $docId = (string) Str::uuid();
        $dummyBytes = '%PDF-1.4 dummy legacy '.str_repeat('0123456789', 20);
        $sha = hash('sha256', $dummyBytes);
        DB::table('system_official_documents')->insert([
            'id' => $docId,
            'company_id' => 1,
            'document_type' => 'workshop_report',
            'source_id' => '999999',
            'revision' => 1,
            'document_date' => '2026-12-01',
            'official_number' => 'WR-2026-999999',
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'pdf_base64' => base64_encode($dummyBytes),
            'sha256' => $sha,
            'issued_by' => $admin->id,
            'issued_at' => now(),
        ]);

        $workshopId = DB::table('workshops')->insertGetId([
            'code' => 'WS-PDF-'.Str::upper(Str::random(3)),
            'name' => 'ورشة PDF',
            'specialty' => 'فحص',
            'branch_id' => $branchId,
            'supervisor_id' => $admin->id,
            'capacity' => 2,
            'schedule' => json_encode([['day' => 0, 'start' => '09:00', 'end' => '17:00']]),
            'active' => true,
            'created_by' => $admin->id,
        ]);
        $customer = Customer::factory()->create(['status' => 'active']);
        $intakeId = DB::table('workshop_intakes')->insertGetId([
            'creation_key' => (string) Str::uuid(),
            'creation_payload_hash' => hash('sha256', 'pdf'),
            'number' => 'WI-PDF-'.Str::random(5),
            'branch_id' => $branchId,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'equipment_description' => 'قاطع اختبار',
            'accessories' => 'لا شيء',
            'reported_fault' => 'عطل اختبار',
            'arrival_condition' => 'جيد',
            'customer_owned' => true,
            'location' => 'الورشة',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);
        $jobId = DB::table('workshop_jobs')->insertGetId([
            'creation_key' => (string) Str::uuid(),
            'creation_payload_hash' => hash('sha256', 'pdf'),
            'number' => 'WJ-PDF-'.Str::random(5),
            'intake_id' => $intakeId,
            'branch_id' => $branchId,
            'customer_name' => 'عميل اختبار',
            'workshop_id' => $workshopId,
            'priority' => 'normal',
            'billing_mode' => 'billable',
            'status' => 'verified',
            'created_by' => $admin->id,
        ]);
        DB::table('workshop_verifications')->insert([
            'job_id' => $jobId,
            'verified_by' => $admin->id,
            'final_condition' => 'سليم',
            'remaining_faults' => 'لا يوجد',
            'document_id' => $docId,
        ]);

        $resp = app(WorkshopDocuments::class)->report($admin->id, $jobId);
        self::assertSame(200, $resp->getStatusCode());
        self::assertSame('application/pdf', $resp->headers->get('Content-Type'));
        self::assertGreaterThan(strlen($dummyBytes), strlen($resp->getContent()));
        self::assertSame($sha, DB::table('system_official_documents')->where('id', $docId)->value('sha256'));
    }

    public function test_item_1_breaking_capacity_ka_strictly_validated_and_searchable(): void
    {
        $admin = $this->makeAdmin(true);
        $branchId = $this->makeBranch();
        $unitId = $this->makeUnit();
        $customer = Customer::factory()->create(['status' => 'active']);
        $this->actingAs($admin);

        $breaker = app(ProductActions::class)->save($admin->id, [
            'sku' => 'KA-TEST-'.Str::upper(Str::random(4)),
            'name' => 'قاطع اختبار سعة قطع 100A',
            'kind' => 'bulk',
            'tracking' => 'quantity',
            'base_unit_id' => $unitId,
            'breaking_capacities' => ['36', '50 kA', '65ka'],
            'active' => true,
        ]);
        self::assertSame(['36 kA', '50 kA', '65 kA'], $breaker->breaking_capacities);

        // Blank kA rejected when product defines options
        $caughtBlank = false;
        try {
            app(QuotationActions::class)->save($admin->id, [
                'customer_id' => $customer->id,
                'quotation_date' => now('Africa/Cairo')->toDateString(),
                'discount_mode' => 'percent',
                'discount_value' => '0',
                'tax_treatment' => 'vat_14',
                'lines' => [['product_id' => $breaker->id, 'unit_id' => $unitId, 'quantity' => '1', 'requested_price' => '1000', 'discount_mode' => 'percent', 'discount_value' => '0', 'breaking_capacity' => '']],
            ]);
        } catch (ValidationException) {
            $caughtBlank = true;
        }
        self::assertTrue($caughtBlank);

        // Unlisted free-text kA rejected
        $caughtUnlisted = false;
        try {
            app(QuotationActions::class)->save($admin->id, [
                'customer_id' => $customer->id,
                'quotation_date' => now('Africa/Cairo')->toDateString(),
                'discount_mode' => 'percent',
                'discount_value' => '0',
                'tax_treatment' => 'vat_14',
                'lines' => [['product_id' => $breaker->id, 'unit_id' => $unitId, 'quantity' => '1', 'requested_price' => '1000', 'discount_mode' => 'percent', 'discount_value' => '0', 'breaking_capacity' => '999 kA']],
            ]);
        } catch (ValidationException) {
            $caughtUnlisted = true;
        }
        self::assertTrue($caughtUnlisted);

        // Valid kA succeeds on Quotation and Sales Order and is searchable by kA
        $quote = app(QuotationActions::class)->save($admin->id, [
            'customer_id' => $customer->id,
            'quotation_date' => now('Africa/Cairo')->toDateString(),
            'discount_mode' => 'percent',
            'discount_value' => '0',
            'tax_treatment' => 'vat_14',
            'lines' => [['product_id' => $breaker->id, 'unit_id' => $unitId, 'quantity' => '2', 'requested_price' => '1000', 'discount_mode' => 'percent', 'discount_value' => '0', 'breaking_capacity' => '50 kA']],
        ]);
        self::assertSame('50 kA', $quote->lines->first()->breaking_capacity);

        $order = app(SalesOrderActions::class)->save($admin->id, [
            'creation_key' => (string) Str::uuid(),
            'branch_id' => $branchId,
            'customer_id' => $customer->id,
            'order_date' => now('Africa/Cairo')->toDateString(),
            'discount_mode' => 'percent',
            'discount_value' => '0',
            'tax_treatment' => 'vat_14',
            'lines' => [['product_id' => $breaker->id, 'unit_id' => $unitId, 'quantity' => '1', 'requested_price' => '1000', 'discount_mode' => 'percent', 'discount_value' => '0', 'breaking_capacity' => '36 kA']],
        ]);
        self::assertSame('36 kA', $order->lines->first()->breaking_capacity);

        $found = app(SalesOrderQuery::class)->query($admin->id, ['breaking_capacity' => '36 kA'])->pluck('id')->all();
        self::assertContains($order->id, $found);
    }

    public function test_item_2_temporary_out_replacement_rental_and_convert_to_sale(): void
    {
        $admin = $this->makeAdmin(true);
        $branchId = $this->makeBranch();
        $unitId = $this->makeUnit();
        $customer = Customer::factory()->create(['status' => 'active']);
        $this->actingAs($admin);

        $product = app(ProductActions::class)->save($admin->id, [
            'sku' => 'TO-REP-'.Str::upper(Str::random(4)),
            'name' => 'قاطع ABB 630A بديل',
            'kind' => 'serialized_equipment',
            'tracking' => 'serial',
            'base_unit_id' => $unitId,
            'breaking_capacities' => ['50 kA'],
            'active' => true,
        ], null, null, [], [['name' => 'التيار المقنن', 'value' => '400 A', 'unit_id' => null]]);

        // Ampere mismatch (630 A vs 400 A) requires acknowledgment
        $caughtMismatch = false;
        try {
            app(TemporaryOutActions::class)->create($admin->id, [
                'branch_id' => $branchId,
                'kind' => 'replacement',
                'customer_id' => $customer->id,
                'original_ampere' => '630 A',
                'ampere_mismatch_acknowledged' => false,
                'product_id' => $product->id,
                'breaking_capacity' => '50 kA',
                'quantity' => '1',
                'serial_number' => 'SN-TO-1',
                'issued_on' => now('Africa/Cairo')->subDays(10)->toDateString(),
                'expected_return_on' => now('Africa/Cairo')->subDays(2)->toDateString(),
            ]);
        } catch (ValidationException) {
            $caughtMismatch = true;
        }
        self::assertTrue($caughtMismatch);

        // With acknowledgment, creates overdue replacement
        $repId = app(TemporaryOutActions::class)->create($admin->id, [
            'branch_id' => $branchId,
            'kind' => 'replacement',
            'customer_id' => $customer->id,
            'original_ampere' => '630 A',
            'ampere_mismatch_acknowledged' => true,
            'product_id' => $product->id,
            'breaking_capacity' => '50 kA',
            'quantity' => '1',
            'serial_number' => 'SN-TO-1',
            'issued_on' => now('Africa/Cairo')->subDays(10)->toDateString(),
            'expected_return_on' => now('Africa/Cairo')->subDays(2)->toDateString(),
        ]);

        // Convert replacement to Sales Order draft
        $orderId = app(TemporaryOutActions::class)->convertReplacementToSale($admin->id, $repId, 1, (string) Str::uuid());
        self::assertSame('sold', DB::table('workshop_temporary_outs')->where('id', $repId)->value('status'));
        self::assertSame($orderId, (int) DB::table('workshop_temporary_outs')->where('id', $repId)->value('sold_order_id'));

        // Create rental & check separate summary + return
        $rentalId = app(TemporaryOutActions::class)->create($admin->id, [
            'branch_id' => $branchId,
            'kind' => 'rental',
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'breaking_capacity' => '50 kA',
            'quantity' => '1',
            'serial_number' => 'SN-TO-RENT',
            'issued_on' => now('Africa/Cairo')->subDays(5)->toDateString(),
            'expected_return_on' => now('Africa/Cairo')->subDay()->toDateString(),
            'rental_rate_mode' => 'daily',
            'rental_unit_rate' => '250.00',
            'rental_duration_value' => '5',
            'deposit_amount' => '1000.00',
            'deposit_refundable' => true,
        ]);

        $summary = app(TemporaryOutQuery::class)->summary($admin->id);
        self::assertGreaterThanOrEqual(1, $summary['overdue']);
        self::assertGreaterThanOrEqual(0, bccomp($summary['rental_revenue_estimate'], '1250.00', 2));

        app(TemporaryOutActions::class)->markReturned($admin->id, $rentalId, 1, [
            'returned_on' => now('Africa/Cairo')->toDateString(),
            'return_condition' => 'good',
            'deposit_returned' => true,
        ]);
        self::assertSame('returned', DB::table('workshop_temporary_outs')->where('id', $rentalId)->value('status'));

        $custList = app(TemporaryOutQuery::class)->forCustomer($admin->id, $customer->id);
        self::assertCount(2, $custList);
    }

    public function test_item_3_product_deletion_admin_only_blocks_referenced_and_audits_deletes(): void
    {
        $admin = $this->makeAdmin(true);
        $nonAdmin = User::factory()->create(['active' => true, 'email_verified_at' => now()]);
        $unitId = $this->makeUnit();
        $cat = Category::firstOrCreate(['code' => 'CAT-DEL-TEST'], ['name' => 'تصنيف حذف اختبار', 'active' => true]);

        $this->actingAs($admin);
        $sku = 'DEL-FREE-'.Str::upper(Str::random(4));
        $free = app(ProductActions::class)->save($admin->id, [
            'sku' => $sku,
            'name' => 'صنف تجريبي بدون تاريخ',
            'kind' => 'bulk',
            'tracking' => 'quantity',
            'category_id' => $cat->id,
            'base_unit_id' => $unitId,
            'active' => true,
        ]);

        // Non-admin blocked even if attempting delete directly
        $nonAdminBlocked = false;
        try {
            app(ProductActions::class)->delete($nonAdmin->id, $free->id, $free->version);
        } catch (\Throwable) {
            $nonAdminBlocked = true;
        }
        self::assertTrue($nonAdminBlocked);

        // Admin can delete unused product and SKU is freed + audit logged
        app(ProductActions::class)->delete($admin->id, $free->id, $free->version);
        self::assertNull(Product::find($free->id));
        self::assertTrue(
            DB::table('audit_entries')
                ->where('source_module', 'Products')
                ->where('source_id', $free->id)
                ->where('action', 'deleted')
                ->exists()
        );

        // Referenced product blocked with exact Arabic reason
        $used = app(ProductActions::class)->save($admin->id, [
            'sku' => 'DEL-USED-'.Str::upper(Str::random(4)),
            'name' => 'صنف مرتبط بعرض سعر',
            'kind' => 'bulk',
            'tracking' => 'quantity',
            'base_unit_id' => $unitId,
            'active' => true,
        ]);
        $customer = Customer::factory()->create(['status' => 'active']);
        app(QuotationActions::class)->save($admin->id, [
            'customer_id' => $customer->id,
            'quotation_date' => now('Africa/Cairo')->toDateString(),
            'discount_mode' => 'percent',
            'discount_value' => '0',
            'tax_treatment' => 'vat_14',
            'lines' => [['product_id' => $used->id, 'unit_id' => $unitId, 'quantity' => '1', 'requested_price' => '100', 'discount_mode' => 'percent', 'discount_value' => '0']],
        ]);

        $reasonMsg = '';
        try {
            app(ProductActions::class)->delete($admin->id, $used->id, $used->version);
        } catch (ValidationException $e) {
            $reasonMsg = implode(' ', $e->validator->errors()->all());
        }
        self::assertStringContainsString('عروض أسعار أو أوامر بيع', $reasonMsg);
    }

    public function test_item_8_customers_suppliers_and_products_exports_produce_valid_xlsx(): void
    {
        $admin = $this->makeAdmin(true);
        $this->actingAs($admin);

        foreach ([CustomersCatalogPage::class, SupplierCatalogPage::class, CatalogPage::class] as $componentClass) {
            $resp = Livewire::test($componentClass)->call('startExport', 'all');
            $content = $resp->effects['download']['content'] ?? null;
            self::assertNotNull($content, "Missing download content for {$componentClass}");
            $decoded = base64_decode($content, true);
            $tmp = tempnam(sys_get_temp_dir(), 'xlsx_chk_');
            file_put_contents($tmp, $decoded);
            $spreadsheet = IOFactory::load($tmp);
            self::assertGreaterThanOrEqual(1, $spreadsheet->getSheetCount());
            @unlink($tmp);
        }
    }
}
