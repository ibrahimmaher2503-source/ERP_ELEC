<?php

namespace Tests\Feature;

use App\Application\ActivateFinancialPosting;
use App\Models\User;
use App\Modules\Accounting\Application\Contracts\AccountingApi;
use App\Modules\Accounting\Application\FinancialActivation;
use App\Modules\Accounting\Application\OpeningBalances;
use App\Modules\Accounting\Domain\AccountingAccount;
use App\Modules\FieldMaintenance\Presentation\MaintenanceRequestPage;
use App\Modules\Inventory\Application\InventoryCorrections;
use App\Modules\Inventory\Application\InventoryDocuments;
use App\Modules\Inventory\Domain\Warehouse;
use App\Modules\Inventory\Presentation\InventoryDocumentPage;
use App\Modules\Inventory\Presentation\InventoryDocumentsPage;
use App\Modules\Inventory\Presentation\InventoryOperationsPage;
use App\Modules\Organization\Application\PermissionAccess;
use App\Modules\Organization\Domain\Branch;
use App\Modules\Organization\Domain\Company;
use App\Modules\Organization\Presentation\UserAccessSection;
use App\Modules\Organization\Presentation\UserDetailsPage;
use App\Modules\Parties\Domain\Customer;
use App\Modules\Products\Domain\Product;
use App\Modules\Products\Domain\Unit;
use App\Modules\Projects\Application\ProjectActions;
use App\Modules\Projects\Application\TenderActions;
use App\Modules\Sales\Application\DraftTaxPreview;
use App\Modules\Sales\Application\QuotationReadiness;
use App\Modules\Sales\Domain\Quotation;
use App\Modules\Sales\Domain\SalesOrder;
use App\Modules\Sales\Presentation\QuotationsPage;
use App\Modules\Sales\Presentation\SalesOrderDetailsPage;
use App\Modules\Sales\Presentation\SalesOrdersPage;
use App\Modules\ServiceContracts\Application\ServiceContractTerms;
use App\Modules\System\Infrastructure\Spreadsheets\WorkbookCodec;
use App\Modules\WorkshopRepairs\Application\WorkshopActions;
use App\Modules\WorkshopRepairs\Application\WorkshopExecution;
use App\Modules\WorkshopRepairs\Application\WorkshopFinance;
use App\Modules\WorkshopRepairs\Presentation\JobPage;
use App\Modules\WorkshopRepairs\Presentation\WorkshopDisplay;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Tests\TestCase;

final class Qa161226FixesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        if (! DB::table('companies')->where('id', 1)->exists()) {
            Company::factory()->create(['setup_complete' => true, 'legal_name' => 'شركة تكنيكال باور للاختبار', 'address' => 'القاهرة']);
        } else {
            DB::table('companies')->where('id', 1)->update(['setup_complete' => true, 'legal_name' => 'شركة تكنيكال باور للاختبار', 'address' => 'القاهرة']);
        }
    }

    private function makeAdmin(?string $name = null, bool $verified = true): User
    {
        $adminRoleId = DB::table('roles')->where('code', 'Administrator')->value('id');
        self::assertNotNull($adminRoleId);
        $attrs = ['active' => true, 'email_verified_at' => $verified ? now() : null];
        if ($name !== null) {
            $attrs['name'] = $name;
        }
        $user = User::factory()->create($attrs);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $adminRoleId]);
        PermissionAccess::forgetRequestSnapshot();

        return $user;
    }

    private function activateFinancials(User $actor, User $approver, Branch $branch, Warehouse $warehouse, array $openingInventoryLines): void
    {
        $today = now('Africa/Cairo')->toDateString();
        $mappings = [];
        foreach (FinancialActivation::MAPPINGS as $purpose => [$label, $kind]) {
            $mappings[$purpose] = AccountingAccount::factory()->create([
                'code' => 'QA-'.strtoupper($purpose).'-'.strtoupper(Str::random(4)),
                'name' => 'QA '.$purpose,
                'kind' => $kind,
            ])->id;
        }
        $equity = AccountingAccount::factory()->create([
            'code' => 'QA-EQ-'.strtoupper(Str::random(4)),
            'name' => 'QA Equity',
            'kind' => 'equity',
        ])->id;
        DB::table('accounting_periods')->insert([
            'name' => 'QA Period '.Str::random(5),
            'starts_on' => now('Africa/Cairo')->startOfYear()->toDateString(),
            'ends_on' => now('Africa/Cairo')->endOfYear()->toDateString(),
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Clear any pre-existing inventory balances/movements in this transaction so FinancialStock::postOpening succeeds cleanly.
        DB::table('accounting_activation')->where('id', 1)->update(['activated_at' => null, 'activated_by' => null]);

        $financial = app(FinancialActivation::class);
        $version = (int) DB::table('accounting_activation')->where('id', 1)->value('version');
        $financial->save($actor->id, $version, ['go_live_date' => $today, 'mappings' => $mappings]);
        $version++;
        foreach (['sale', 'purchase'] as $type) {
            $rule = [
                'code' => 'QA-'.strtoupper($type).'-'.strtoupper(Str::random(4)),
                'name' => 'QA '.$type.' rule',
                'transaction_type' => $type,
                'product_id' => null,
                'rate' => '14',
                'starts_on' => $today,
                'ends_on' => null,
                'treatment' => 'percentage',
                'tax_scale' => 2,
                'legal_reference' => 'QA tax fixture',
            ];
            if ($type === 'purchase') {
                $rule['purchase_recoverable'] = true;
            }
            $financial->addTaxRule($actor->id, $version++, $rule);
        }
        $financial->validateTaxTreatment($actor->id, $version++, 'QA validated tax reference');

        $totalInventory = '0.00';
        foreach ($openingInventoryLines as $line) {
            $totalInventory = bcadd($totalInventory, $line['amount'], 2);
        }

        $glLines = [
            ['kind' => 'gl', 'reference' => 'QA-OPEN-INV', 'branch_id' => $branch->id, 'account_id' => $mappings['inventory'], 'debit' => $totalInventory, 'credit' => '0.00'],
            ['kind' => 'gl', 'reference' => 'QA-OPEN-EQ', 'branch_id' => $branch->id, 'account_id' => $equity, 'debit' => '0.00', 'credit' => $totalInventory],
        ];
        $opening = app(OpeningBalances::class);
        $batch = $opening->save($actor->id, $version, (string) Str::uuid(), array_merge($glLines, $openingInventoryLines), false, 'QA opening batch');
        $opening->advance($actor->id, $batch, 1, 'submit');
        $opening->advance($approver->id, $batch, 2, 'approve');
        app(ActivateFinancialPosting::class)->execute($approver->id, $batch, 3);
    }

    private function assertValidXlsx(string $path, string $label): void
    {
        self::assertFileExists($path, $label.' file missing');
        $reader = new Xlsx;
        $book = $reader->load($path);
        try {
            self::assertNotEmpty($book->getActiveSheet()->getCell('A1')->getValue(), $label.' missing header row');
        } finally {
            $book->disconnectWorksheets();
        }
        @unlink($path);
    }

    public function test_workbook_codec_exports_valid_xlsx_including_empty_rows(): void
    {
        $path = app(WorkbookCodec::class)->write('qa-empty', ['id' => 'المرجع', 'name' => 'الاسم'], []);
        $this->assertValidXlsx($path, 'qa-empty');
    }

    public function test_all_11_export_paths_return_valid_xlsx(): void
    {
        $user = $this->makeAdmin();
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        Warehouse::factory()->create(['branch_id' => $branch->id, 'active' => true]);
        $customer = Customer::factory()->create(['status' => 'active']);
        $order = SalesOrder::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'created_by' => $user->id,
        ]);

        $this->actingAs($user);

        // 8 direct download routes (Inventory + Purchasing)
        foreach ([
            '/inventory/export/balances',
            '/inventory/export/movements',
            '/inventory/export/movements?operation=replacement_issue',
            '/inventory/export/reservations',
            '/purchasing/export/requisitions',
            '/purchasing/export/rfqs',
            '/purchasing/export/offers',
            '/purchasing/export/orders',
            '/purchasing/export/receipts',
        ] as $url) {
            $response = $this->get($url);
            $response->assertOk();
            $this->assertValidXlsx($response->baseResponse->getFile()->getPathname(), $url);
        }

        // 3 Livewire Excel buttons in Sales
        $quotationsExport = Livewire::test(QuotationsPage::class)->call('export');
        $quotationsExport->assertFileDownloaded('quotations.xlsx');

        $ordersExport = Livewire::test(SalesOrdersPage::class)->call('export');
        $ordersExport->assertFileDownloaded('sales-orders.xlsx');

        $orderDetailsExport = Livewire::test(SalesOrderDetailsPage::class, ['order' => $order->id])->call('export');
        $orderDetailsExport->assertFileDownloaded('sales-order-'.$order->id.'.xlsx');
    }

    public function test_inventory_replacement_and_rental_issue_and_return_lifecycle(): void
    {
        $actor = $this->makeAdmin('QA Actor');
        $approver = $this->makeAdmin('QA Approver');
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id, 'active' => true]);
        $unit = Unit::factory()->create(['dimension' => 'count', 'active' => true]);

        $qtyProduct = Product::factory()->create([
            'kind' => 'bulk',
            'tracking' => 'quantity',
            'base_unit_id' => $unit->id,
            'active' => true,
        ]);
        $serialProduct = Product::factory()->create([
            'kind' => 'serialized_equipment',
            'tracking' => 'serial',
            'base_unit_id' => $unit->id,
            'active' => true,
        ]);

        // Only run opening activation if the test DB currently has no inventory movements yet.
        $hasExistingStock = DB::table('inventory_movements')->exists()
            || DB::table('inventory_balances')->where(fn ($q) => $q->where('on_hand', '<>', '0')->orWhere('reserved', '<>', '0')->orWhere('unavailable', '<>', '0'))->exists();

        if ($hasExistingStock) {
            self::markTestSkipped('Test DB already contains inventory movements; run against clean erp_elec_new_test to verify full opening + loan cycle.');
        }

        $this->activateFinancials($actor, $approver, $branch, $warehouse, [
            ['kind' => 'inventory', 'reference' => 'QA-LOAN-QTY', 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'product_id' => $qtyProduct->id, 'quantity' => '10.00000000', 'unit_cost' => '50.0000000000000000', 'amount' => '500.00'],
            ['kind' => 'inventory', 'reference' => 'QA-LOAN-SER', 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'product_id' => $serialProduct->id, 'quantity' => '2.00000000', 'unit_cost' => '100.0000000000000000', 'amount' => '200.00', 'serials' => ['QA-RENT-S1', 'QA-RENT-S2']],
        ]);

        $docs = app(InventoryDocuments::class);

        // 1. Create & post replacement issue (quantity-tracked)
        $replacement = $docs->save($actor->id, 'issue', [
            'creation_key' => (string) Str::uuid(),
            'warehouse_id' => $warehouse->id,
            'issue_purpose' => 'replacement',
            'reason' => 'صرف بديل مؤقت للعميل QA',
            'lines' => [['product_id' => $qtyProduct->id, 'quantity' => '4']],
        ]);
        self::assertSame('replacement', $replacement['issue_purpose']);
        $replacement = $docs->transition($actor->id, $replacement['id'], 'submit', $replacement['version']);
        $replacement = $docs->transition($approver->id, $replacement['id'], 'approve', $replacement['version']);
        $docs->transition($approver->id, $replacement['id'], 'post', $replacement['version']);

        $replacementMove = DB::table('inventory_movements')->where('document_id', $replacement['id'])->first();
        self::assertNotNull($replacementMove);
        self::assertSame('replacement_issue', $replacementMove->operation);
        self::assertSame('6.00000000', DB::table('inventory_balances')->where('warehouse_id', $warehouse->id)->where('product_id', $qtyProduct->id)->value('on_hand'));

        // 2. Subsequent standard issue on same product (proves returnLoan works even AFTER later movements!)
        $laterIssue = $docs->save($actor->id, 'issue', [
            'creation_key' => (string) Str::uuid(),
            'warehouse_id' => $warehouse->id,
            'issue_purpose' => 'standard',
            'reason' => 'صرف لاحق قبل إرجاع البديل',
            'lines' => [['product_id' => $qtyProduct->id, 'quantity' => '1']],
        ]);
        $laterIssue = $docs->transition($actor->id, $laterIssue['id'], 'submit', $laterIssue['version']);
        $laterIssue = $docs->transition($approver->id, $laterIssue['id'], 'approve', $laterIssue['version']);
        $docs->transition($approver->id, $laterIssue['id'], 'post', $laterIssue['version']);
        self::assertSame('5.00000000', DB::table('inventory_balances')->where('warehouse_id', $warehouse->id)->where('product_id', $qtyProduct->id)->value('on_hand'));

        // 3. Create & post rental issue (serial-tracked)
        $rental = $docs->save($actor->id, 'issue', [
            'creation_key' => (string) Str::uuid(),
            'warehouse_id' => $warehouse->id,
            'issue_purpose' => 'rental',
            'reason' => 'صرف إيجار معدة للعميل QA',
            'lines' => [['product_id' => $serialProduct->id, 'quantity' => '1', 'serials' => ['QA-RENT-S1']]],
        ]);
        self::assertSame('rental', $rental['issue_purpose']);
        $rental = $docs->transition($actor->id, $rental['id'], 'submit', $rental['version']);
        $rental = $docs->transition($approver->id, $rental['id'], 'approve', $rental['version']);
        $docs->transition($approver->id, $rental['id'], 'post', $rental['version']);

        $rentalMove = DB::table('inventory_movements')->where('document_id', $rental['id'])->first();
        self::assertSame('rental_issue', $rentalMove->operation);
        self::assertSame('issued', DB::table('inventory_serials')->where('product_id', $serialProduct->id)->where('normalized', 'QA-RENT-S1')->value('state'));

        // 4. Return partial replacement (after later movement) and full rental (serial)
        $returnedReplacement = app(InventoryCorrections::class)->returnLoan($approver->id, [
            'movement_id' => $replacementMove->id,
            'quantity' => '2',
            'reason' => 'إرجاع جزء من البديل المؤقت',
            'idempotency_key' => (string) Str::uuid(),
        ]);
        self::assertSame('posted', $returnedReplacement['status']);
        self::assertSame('replacement_return', DB::table('inventory_movements')->where('id', $returnedReplacement['correcting_movement_id'])->value('operation'));
        self::assertSame('7.00000000', DB::table('inventory_balances')->where('warehouse_id', $warehouse->id)->where('product_id', $qtyProduct->id)->value('on_hand'));

        $returnedRental = app(InventoryCorrections::class)->returnLoan($approver->id, [
            'movement_id' => $rentalMove->id,
            'quantity' => '1',
            'reason' => 'انتهاء مدة الإيجار وإرجاع المعدة',
            'idempotency_key' => (string) Str::uuid(),
            'serials' => ['QA-RENT-S1'],
        ]);
        self::assertSame('posted', $returnedRental['status']);
        self::assertSame('rental_return', DB::table('inventory_movements')->where('id', $returnedRental['correcting_movement_id'])->value('operation'));
        self::assertSame('available', DB::table('inventory_serials')->where('product_id', $serialProduct->id)->where('normalized', 'QA-RENT-S1')->value('state'));

        // Verify balanced GL journals for both return movements
        foreach ([$returnedReplacement['correcting_movement_id'], $returnedRental['correcting_movement_id']] as $moveId) {
            $journalId = DB::table('inventory_movement_journals')->where('movement_id', $moveId)->value('journal_id');
            self::assertNotNull($journalId);
            $totals = DB::table('accounting_journal_lines')->where('journal_id', $journalId)->selectRaw('sum(debit) dr, sum(credit) cr')->first();
            self::assertSame($totals->dr, $totals->cr);
        }

        // Verify Livewire UIs render the new options & badges cleanly
        $this->actingAs($actor);
        Livewire::withQueryParams(['purpose' => 'replacement'])
            ->test(InventoryDocumentPage::class, ['kind' => 'issue'])
            ->assertSet('form.issue_purpose', 'replacement')
            ->assertSee('صرف بديل مؤقت')
            ->assertSee('صرف إيجار معدة');

        Livewire::test(InventoryDocumentsPage::class, ['kind' => 'issue'])
            ->set('purpose', 'rental')
            ->assertSee('إيجار');

        Livewire::test(InventoryOperationsPage::class, ['screen' => 'corrections'])
            ->assertSee('إرجاع بديل / إيجار');
    }

    public function test_workshop_approval_decision_isolation_assign_errors_pdf_and_costs(): void
    {
        $admin = $this->makeAdmin('QA Workshop Admin');
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $customer = Customer::factory()->create(['status' => 'active']);
        $unit = Unit::factory()->create(['dimension' => 'count', 'active' => true]);
        $serviceProduct = Product::factory()->create(['kind' => 'service', 'tracking' => 'none', 'base_unit_id' => $unit->id, 'active' => true]);

        // Enable documented self-approval for workshops so the single actor matches QA-161226 conditions
        DB::table('organization_self_approval_policies')->updateOrInsert(
            ['target_type' => 'user', 'target_id' => $admin->id, 'scope' => 'workshops'],
            ['enabled' => true, 'version' => 1, 'updated_by' => $admin->id, 'updated_at' => now()]
        );

        $actions = app(WorkshopActions::class);
        $workshopId = $actions->saveWorkshop($admin->id, null, 0, [
            'code' => 'WS-QA-'.strtoupper(Str::random(4)),
            'name' => 'ورشة QA',
            'specialty' => 'اختبار القواطع',
            'branch_id' => $branch->id,
            'supervisor_id' => $admin->id,
            'warehouse_id' => null,
            'capacity' => 5,
            'schedule' => [['day' => 0, 'start' => '09:00', 'end' => '17:00']],
            'active' => true,
        ]);
        $actions->member($admin->id, $workshopId, 1, $admin->id, true);

        $intakeId = $actions->saveIntake($admin->id, null, 0, (string) Str::uuid(), [
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'equipment_description' => 'معدة اختبار QA-161226',
            'model' => 'M100',
            'serial_number' => 'SN-QA-'.strtoupper(Str::random(6)),
            'accessories' => 'لا يوجد',
            'reported_fault' => 'عطل تجريبي كامل',
            'arrival_condition' => 'حالة وصول سليمة ظاهريًا',
            'customer_owned' => true,
            'location' => 'منطقة الاستلام',
        ]);
        $actions->receive($admin->id, $intakeId, 1, (string) Str::uuid(), now('Africa/Cairo')->subHours(2)->toIso8601String(), 'تم استلام العهدة للاختبار');
        $jobId = $actions->createJob($admin->id, $intakeId, 2, (string) Str::uuid(), $workshopId, 'normal', 'billable');

        $this->actingAs($admin);

        // Page 6: Assign short reason fails -> valid reason succeeds and clears error + resets assignReason
        $assignTest = Livewire::test(JobPage::class, ['job' => $jobId, 'tab' => 'details'])
            ->set('technicianId', (string) $admin->id)
            ->set('assignReason', 'قصير')
            ->call('assign')
            ->assertHasErrors(['assignReason'])
            ->set('assignReason', 'اختبار إسناد الفني على أمر تجريبي فقط')
            ->call('assign')
            ->assertHasNoErrors()
            ->assertSet('assignReason', '');
        self::assertSame($admin->id, DB::table('workshop_jobs')->where('id', $jobId)->value('technician_id'));

        // Record diagnosis
        $version = (int) DB::table('workshop_jobs')->where('id', $jobId)->value('version');
        $actions->diagnose($admin->id, $jobId, $version, [
            'fault_classification' => 'كهربائي',
            'diagnosis' => 'تلف في وحدة التشغيل الداخلية',
            'planned_work' => 'إصلاح واستبدال المكونات واختبار التشغيل',
            'estimated_minutes' => 90,
            'estimated_completion' => null,
            'required_tests' => [['name' => 'اختبار عزل', 'required' => true]],
        ]);

        // Page 5 HIGH PRIORITY: Approval reference MUST NOT leak into customerDecisionEvidence
        $estimateComponent = Livewire::test(JobPage::class, ['job' => $jobId, 'tab' => 'estimate'])
            ->set('estimate.product_id', (string) $serviceProduct->id)
            ->set('estimate.date', now('Africa/Cairo')->toDateString())
            ->set('estimate.valid_until', now('Africa/Cairo')->addDays(7)->toDateString())
            ->set('estimate.warranty_days', '0')
            ->set('estimate.parts_amount', '100.00')
            ->set('estimate.labor_amount', '200.00')
            ->set('estimate.other_amount', '50.00')
            ->set('estimate.parts_selling', '200.00')
            ->set('estimate.labor_selling', '350.00')
            ->set('estimate.other_selling', '50.00')
            ->set('estimate.discount_amount', '100.00')
            ->set('estimate.pricing_reference', 'مرجع تسعير تجريبي QA')
            ->set('estimate.tax_treatment', 'vat_14')
            ->call('proposeEstimate')
            ->assertHasNoErrors();

        $internalRef = 'INTERNAL-APPROVAL-REF-XYZ';
        $estimateComponent
            ->set('internalApprovalEvidence', $internalRef)
            ->call('decideEstimate')
            ->assertHasNoErrors()
            ->assertSet('internalApprovalEvidence', '')
            ->assertSet('customerDecisionEvidence', '')
            ->call('issueQuote')
            ->assertHasNoErrors()
            ->assertSet('customerDecisionEvidence', '')
            ->assertDontSee($internalRef);

        // Empty customer decision evidence MUST be rejected
        $estimateComponent
            ->call('acceptQuote')
            ->assertHasErrors(['evidence']);

        // Independent customer decision evidence succeeds and stays distinct in DB
        $customerRef = 'CUSTOMER-EMAIL-APPROVAL-777';
        $estimateComponent
            ->set('customerDecisionEvidence', $customerRef)
            ->call('acceptQuote')
            ->assertHasNoErrors()
            ->assertSet('customerDecisionEvidence', '');

        $estimateId = (int) $estimateComponent->get('estimateId');
        self::assertSame($internalRef, DB::table('workshop_quote_approvals')->where('estimate_id', $estimateId)->value('reference'));
        self::assertSame($customerRef, DB::table('workshop_estimate_approvals')->where('estimate_id', $estimateId)->value('evidence'));

        // Page 6: Work record end-before-start error is pure Arabic
        $exec = app(WorkshopExecution::class);
        $exec->state($admin->id, $jobId, (int) DB::table('workshop_jobs')->where('id', $jobId)->value('version'), 'start', 'بدء الإصلاح للاختبار');
        try {
            $exec->record($admin->id, $jobId, (int) DB::table('workshop_jobs')->where('id', $jobId)->value('version'), (string) Str::uuid(), [
                'started_at' => now('Africa/Cairo')->subMinutes(30)->format('Y-m-d\TH:i'),
                'ended_at' => now('Africa/Cairo')->subMinutes(45)->format('Y-m-d\TH:i'),
                'work_performed' => 'عمل تجريبي',
                'observations' => 'ملاحظة',
                'work_type' => 'repair',
            ]);
            self::fail('Expected ValidationException for end before start.');
        } catch (ValidationException $e) {
            $msg = $e->errors()['ended_at'][0] ?? '';
            self::assertStringNotContainsString('ended at', $msg);
            self::assertStringNotContainsString('started at', $msg);
            self::assertStringContainsString('وقت النهاية', $msg);
            self::assertStringContainsString('وقت البداية', $msg);
        }

        // Valid work record without hourly rate -> profit must be NULL and cost_complete false
        $start = now('Africa/Cairo')->subMinutes(60)->startOfMinute();
        $end = now('Africa/Cairo')->subMinutes(5)->startOfMinute();
        $exec->record($admin->id, $jobId, (int) DB::table('workshop_jobs')->where('id', $jobId)->value('version'), (string) Str::uuid(), [
            'started_at' => $start->toIso8601String(),
            'ended_at' => $end->toIso8601String(),
            'work_performed' => 'فحص وتنظيف وتجربة',
            'observations' => 'سليم بعد الفحص',
            'work_type' => 'repair',
        ]);
        $profit = app(WorkshopFinance::class)->profitability($admin->id, $jobId);
        self::assertFalse($profit['cost_complete']);
        self::assertNull($profit['profit']);

        // Page 7: Failed then passed test -> PDF snapshot stores Arabic labels (ناجح / فاشل)
        $exec->state($admin->id, $jobId, (int) DB::table('workshop_jobs')->where('id', $jobId)->value('version'), 'testing', 'تحويل للاختبار');
        $exec->test($admin->id, $jobId, (int) DB::table('workshop_jobs')->where('id', $jobId)->value('version'), [
            'name' => 'اختبار عزل',
            'outcome' => 'failed',
            'results' => 'نتيجة فاشلة أولى للاختبار',
        ]);
        $exec->test($admin->id, $jobId, (int) DB::table('workshop_jobs')->where('id', $jobId)->value('version'), [
            'name' => 'اختبار عزل',
            'outcome' => 'passed',
            'results' => 'نتيجة ناجحة ثانية بعد المعالجة',
        ]);
        $exec->verify($admin->id, $jobId, (int) DB::table('workshop_jobs')->where('id', $jobId)->value('version'), 'حالة نهائية ممتازة', 'لا توجد أعطال');

        $verification = DB::table('workshop_verifications')->where('job_id', $jobId)->first();
        self::assertNotNull($verification);
        $docPayload = json_decode((string) DB::table('system_official_documents')->where('id', $verification->document_id)->value('snapshot'), true);
        self::assertIsArray($docPayload);
        $outcomes = array_column($docPayload['content']['rows'] ?? [], 1);
        self::assertContains('فاشل', $outcomes);
        self::assertContains('ناجح', $outcomes);
        self::assertNotContains('failed', $outcomes);
        self::assertNotContains('passed', $outcomes);

        // Page 7: Pre-click financial blocker appears when posting is closed
        if (! app(AccountingApi::class)->isActivated()) {
            Livewire::test(JobPage::class, ['job' => $jobId, 'tab' => 'billing'])
                ->assertSee('الترحيل المالي مغلق حاليًا')
                ->assertSee('غير متاح قبل التفعيل المالي');
        }

        // Display helper checks
        self::assertSame('غير محددة', WorkshopDisplay::formatMinutes(null));
        self::assertSame('0 دقيقة', WorkshopDisplay::formatMinutes(0));
        self::assertSame('45 دقيقة', WorkshopDisplay::formatMinutes(45));
        self::assertSame('1 ساعة (60 دقيقة)', WorkshopDisplay::formatMinutes(60));
        self::assertSame('2 ساعة و5 دقيقة (125 دقيقة)', WorkshopDisplay::formatMinutes(125));
    }

    public function test_draft_tax_preview_and_categorized_blockers_across_views(): void
    {
        $base = ['gross' => '2000.00', 'line_discounts' => '0.00', 'quotation_discount' => '0.00', 'net' => '2000.00', 'tax' => null, 'total' => null, 'official' => false];

        $vat = DraftTaxPreview::enrich($base, 'vat_14', '2026-12-16');
        self::assertSame('280.00', $vat['preview_tax']);
        self::assertSame('2280.00', $vat['preview_total']);
        self::assertTrue($vat['preview']);

        $exempt = DraftTaxPreview::enrich($base, 'exempt_0', '2026-12-16');
        self::assertSame('0.00', $exempt['preview_tax']);
        self::assertSame('2000.00', $exempt['preview_total']);

        $rule = DraftTaxPreview::enrich($base, 'rule', '2020-01-01');
        if (! app(AccountingApi::class)->saleTaxStatus('2020-01-01')['available']) {
            self::assertSame('rule_unavailable', $rule['tax_status']);
            self::assertNotEmpty($rule['tax_reason']);
        }

        $quote = new Quotation([
            'status' => 'draft',
            'tax_treatment' => 'exempt_0',
            'tax_exempt_reason' => '',
            'valid_until' => now('Africa/Cairo')->addDays(7)->toDateString(),
            'quotation_date' => now('Africa/Cairo')->toDateString(),
            'discount_mode' => 'percent',
            'discount_value' => '0',
        ]);
        $quote->setRelation('lines', collect());
        $groups = app(QuotationReadiness::class)->categorizedBlockers($quote);
        self::assertArrayHasKey('pricing', $groups);
        self::assertArrayHasKey('tax', $groups);
        self::assertArrayHasKey('general', $groups);
        self::assertNotEmpty($groups['tax']);

        $pdfView = file_get_contents(resource_path('views/sales/quotations/pdf.blade.php'));
        self::assertStringContainsString('categorizedBlockers', $pdfView);
        $approvalView = file_get_contents(resource_path('views/sales/orders/partials/approval-action.blade.php'));
        self::assertStringContainsString('rule_unavailable', $approvalView);
    }

    public function test_maintenance_request_displays_real_responsible_name_ezz(): void
    {
        $ezz = $this->makeAdmin('Ezz');
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $customer = Customer::factory()->create(['status' => 'active']);
        $requestId = DB::table('maintenance_requests')->insertGetId([
            'creation_key' => (string) Str::uuid(),
            'number' => 'QA-MR-'.strtoupper(Str::random(6)),
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'responsible_id' => $ezz->id,
            'description' => 'بلاغ اختبار QA لعرض اسم المسؤول الحقيقي',
            'priority' => 'normal',
            'reported_at' => now(),
            'status' => 'submitted',
            'created_by' => $ezz->id,
        ]);

        $this->actingAs($ezz);
        Livewire::test(MaintenanceRequestPage::class, ['request' => $requestId])
            ->assertSee('Ezz')
            ->assertDontSee('مسؤول سابق، مرجع');
    }

    public function test_user_details_and_access_section_handle_unverified_admin_and_pending_scopes(): void
    {
        $actor = $this->makeAdmin('QA Security Lead');
        $unverifiedAdmin = $this->makeAdmin('QA Unverified Admin', false);
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id, 'active' => true]);

        PermissionAccess::forgetRequestSnapshot();
        $access = app(PermissionAccess::class);
        self::assertSame([], $access->scopedBranches($unverifiedAdmin->id));
        self::assertSame([], $access->warehouseScopeMap($unverifiedAdmin->id));
        self::assertFalse($access->allows($unverifiedAdmin, 'M06.balance_view', $branch->id, $warehouse->id));

        $scopedRoleId = DB::table('roles')->insertGetId([
            'code' => 'QA_SCOPE_TEST_'.strtoupper(Str::random(4)),
            'name' => 'دور اختبار نطاق',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $scopedRoleId,
            'permission_code' => 'M06.balance_view',
        ]);
        $noScopeUser = User::factory()->create(['active' => true, 'email_verified_at' => now(), 'branch_id' => $branch->id]);
        DB::table('user_roles')->insert(['user_id' => $noScopeUser->id, 'role_id' => $scopedRoleId]);

        $this->actingAs($actor);
        Livewire::test(UserDetailsPage::class, ['user' => $unverifiedAdmin->id])
            ->assertSee('الأدوار ونطاقات الوصول')
            ->assertSee('الوصول الفعلي');

        Livewire::test(UserAccessSection::class, ['user' => $noScopeUser->id])
            ->assertSee('صلاحيات موجودة في الدور بانتظار نطاق فرع/مستودع');
    }

    public function test_treasury_label_projects_tenders_and_service_contracts_validation(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);
        $this->get('/treasury/accounts')->assertOk()->assertSee('حفظ الحساب');

        try {
            app(ProjectActions::class)->save($admin->id, null, 0, (string) Str::uuid(), [
                'code' => 'QA-PRJ-1',
                'name' => 'مشروع اختبار',
                'branch_id' => 1,
                'customer_id' => 1,
                'manager_id' => '',
                'start_date' => '2026-12-16',
                'end_date' => '2026-12-20',
            ]);
            self::fail('Expected ValidationException for missing manager_id.');
        } catch (ValidationException $e) {
            $msg = $e->errors()['manager_id'][0] ?? '';
            self::assertStringContainsString('مدير المشروع', $msg);
            self::assertStringNotContainsString('manager id', $msg);
        }

        try {
            app(TenderActions::class)->save($admin->id, null, 0, (string) Str::uuid(), [
                'external_reference' => 'QA-TND-1',
                'title' => 'مناقصة اختبار',
                'issuer' => 'جهة اختبار',
                'category' => 'supply',
                'branch_id' => 1,
                'responsible_id' => $admin->id,
                'published_on' => '2026-12-20',
                'deadlines' => ['final_at' => '2026-12-19T12:00:00+02:00'],
            ]);
            self::fail('Expected ValidationException when final_at is before published_on.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('deadlines.final_at', $e->errors());
            self::assertStringContainsString('تاريخ النشر', $e->errors()['deadlines.final_at'][0]);
        }

        try {
            app(TenderActions::class)->dates([
                'final_at' => '2026-12-20T12:00:00+02:00',
                'opening_at' => '2026-12-19T12:00:00+02:00',
            ]);
            self::fail('Expected ValidationException when opening_at is before final_at.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('deadlines.opening_at', $e->errors());
        }

        try {
            app(ServiceContractTerms::class)->validate($admin->id, [
                'branch_id' => 1,
                'customer_id' => 1,
                'responsible_employee_id' => 1,
                'title' => 'عقد اختبار',
                'starts_on' => '2026-12-20',
                'ends_on' => '2026-12-10',
            ]);
            self::fail('Expected ValidationException for reversed contract coverage dates.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('ends_on', $e->errors());
            self::assertStringContainsString('تاريخ النهاية', $e->errors()['ends_on'][0]);
        }
    }
}
