<?php

namespace App\Modules\WorkshopRepairs\Presentation;

use App\Modules\Accounting\Application\Contracts\AccountingApi;
use App\Modules\Accounting\Domain\FinancialDecimal;
use App\Modules\Inventory\Application\Contracts\InventoryApi;
use App\Modules\Organization\Application\Contracts\AuthorizeRequest;
use App\Modules\Organization\Application\Contracts\ContractException;
use App\Modules\Organization\Application\Contracts\OrganizationApi;
use App\Modules\Products\Application\Contracts\GetProductRequest;
use App\Modules\Products\Application\Contracts\ListMastersRequest;
use App\Modules\Products\Application\Contracts\ProductsApi;
use App\Modules\ReceivablesPayables\Application\Contracts\ReceivablesPayablesApi;
use App\Modules\Treasury\Application\Contracts\TreasuryApi;
use App\Modules\WorkshopRepairs\Application\RepairOffers;
use App\Modules\WorkshopRepairs\Application\TemporaryOutQuery;
use App\Modules\WorkshopRepairs\Application\WorkshopAccess;
use App\Modules\WorkshopRepairs\Application\WorkshopActions;
use App\Modules\WorkshopRepairs\Application\WorkshopCustody;
use App\Modules\WorkshopRepairs\Application\WorkshopEstimates;
use App\Modules\WorkshopRepairs\Application\WorkshopExecution;
use App\Modules\WorkshopRepairs\Application\WorkshopFinance;
use App\Modules\WorkshopRepairs\Application\WorkshopParts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class JobPage extends Component
{
    #[Locked]
    public int $jobId;

    #[Locked]
    public int $version = 0;

    #[Locked]
    public string $recordKey;

    #[Locked]
    public string $reserveKey;

    #[Locked]
    public string $issueKey;

    #[Locked]
    public string $returnKey;

    public string $partSerials = '';

    #[Locked]
    public string $invoiceKey;

    #[Locked]
    public string $deliveryKey;

    #[Url]
    public string $tab = 'details';

    public string $assignReason = '';

    public string $transferReason = '';

    public string $stateReason = '';

    public string $unrepairableReason = '';

    public string $returnPartReason = '';

    public string $alternativeReason = '';

    public string $expenseReason = '';

    public string $workshopId = '';

    public string $destinationWorkshopId = '';

    public string $technicianId = '';

    public string $estimateId = '';

    public string $internalApprovalEvidence = '';

    public string $customerDecisionEvidence = '';

    public string $nonbillableEvidence = '';

    public string $contractEvidence = '';

    public string $nonbillableKind = 'goodwill';

    public string $warrantySource = '';

    public string $transferId = '';

    public string $transferCondition = '';

    public string $alternativeProduct = '';

    #[Locked]
    public string $transferKey;

    public bool $accepted = true;

    public string $productSearch = '';

    public string $requirementId = '';

    public string $partOperation = 'reserve';

    public string $reservationId = '';

    public string $issueId = '';

    public string $recordId = '';

    public string $quantity = '';

    public string $finalCondition = '';

    public string $remainingFaults = '';

    public string $invoiceDate = '';

    public string $dueDate = '';

    #[Locked]
    public string $collectionKey;

    #[Locked]
    public ?int $collectionMovementId = null;

    #[Locked]
    public string $depositKey;

    #[Locked]
    public string $applyKey;

    #[Locked]
    public string $refundKey;

    public array $collection = ['account_id' => '', 'amount' => '', 'date' => '', 'reference' => ''];

    public array $deposit = ['account_id' => '', 'amount' => '', 'date' => '', 'reference' => ''];

    public array $applyAdvance = ['advance_id' => '', 'amount' => '', 'date' => ''];

    public array $refundAdvance = ['advance_id' => '', 'account_id' => '', 'amount' => '', 'date' => '', 'reference' => ''];

    public array $cancellationForm = ['reason' => '', 'customer_agreement' => '', 'fee_amount' => '0.00', 'product_id' => '', 'date' => '', 'tax_treatment' => 'exempt_0', 'tax_exempt_reason' => 'رسوم تشخيص وإلغاء متفق عليها بدون ضريبة'];

    public string $expenseJournal = '';

    public string $laborEntryId = '';

    public string $rateId = '';

    public array $diagnosis = ['fault_classification' => '', 'diagnosis' => '', 'planned_work' => '', 'estimated_days' => '', 'estimated_completion' => '', 'required_tests' => [['name' => '', 'required' => true]]];

    public array $estimate = ['product_id' => '', 'date' => '', 'valid_until' => '', 'warranty_days' => '0', 'warranty_conditions' => '', 'parts_amount' => '', 'labor_amount' => '', 'other_amount' => '', 'parts_selling' => '', 'labor_selling' => '', 'other_selling' => '', 'discount_amount' => '0.00', 'billable_amount' => '', 'pricing_reference' => '', 'tax_treatment' => 'vat_14', 'tax_exempt_reason' => ''];

    public array $record = ['started_at' => '', 'ended_at' => '', 'work_performed' => '', 'observations' => '', 'work_type' => 'repair'];

    public array $test = ['name' => '', 'outcome' => 'passed', 'results' => ''];

    public array $part = ['product_id' => '', 'warehouse_id' => '', 'quantity' => ''];

    public array $customerPart = ['source_id' => '', 'description' => '', 'quantity' => '', 'condition' => '', 'disposition' => 'received', 'reference' => ''];

    public function saveCustomerPart(): void
    {
        $this->resetFeedback();
        $input = $this->customerPart;
        $input['source_id'] = $input['source_id'] ?: null;
        app(WorkshopParts::class)->customerPart(auth()->id(), $this->jobId, $this->version, $input);
        $this->refreshVersion();
    }

    public array $delivery = ['recipient' => '', 'accessories' => '', 'final_condition' => '', 'acknowledgment' => '', 'delivered_at' => '', 'unrepaired' => false];

    public array $rate = ['technician_id' => '', 'hourly_cost' => '', 'effective_from' => '', 'effective_to' => '', 'reference' => ''];

    public function mount(int $job): void
    {
        $this->jobId = $job;
        $w = DB::table('workshop_jobs')->find($job);
        abort_unless($w, 404);
        app(WorkshopAccess::class)->authorize(auth()->id(), $w->branch_id);
        $this->version = $w->version;
        $this->transferId = (string) ($w->pending_transfer_id ?? '');
        $this->workshopId = (string) $w->workshop_id;
        $this->technicianId = (string) ($w->technician_id ?? '');
        $this->estimateId = (string) (DB::table('workshop_estimates')->where('job_id', $job)->orderByDesc('revision')->value('id') ?? '');
        $this->nonbillableKind = $w->billing_mode === 'warranty' ? 'warranty' : ($w->customer_id ? 'goodwill' : 'internal');
        foreach (array_keys($this->diagnosis) as $key) {
            if ($key === 'required_tests') {
                $this->diagnosis[$key] = json_decode($w->required_tests, true) ?: [['name' => '', 'required' => true]];
            } elseif ($key === 'estimated_days') {
                $rawDays = $w->estimated_days ?? ($w->estimated_minutes !== null && (int) $w->estimated_minutes > 0 ? round(((int) $w->estimated_minutes) / 1440, 2) : null);
                $this->diagnosis[$key] = $rawDays !== null ? (rtrim(rtrim(number_format((float) $rawDays, 2, '.', ''), '0'), '.') ?: '') : '';
            } else {
                $this->diagnosis[$key] = $w->$key ?? '';
            }
        }
        if ($w->estimated_completion) {
            $this->diagnosis['estimated_completion'] = CarbonImmutable::parse($w->estimated_completion)->setTimezone('Africa/Cairo')->format('Y-m-d\TH:i');
        }
        foreach (['recordKey', 'reserveKey', 'issueKey', 'returnKey', 'invoiceKey', 'deliveryKey', 'transferKey', 'collectionKey', 'depositKey', 'applyKey', 'refundKey'] as $key) {
            $this->$key = (string) Str::uuid();
        }
        $today = now('Africa/Cairo')->toDateString();
        $this->deposit['date'] = $today;
        $this->applyAdvance['date'] = $today;
        $this->refundAdvance['date'] = $today;
        $this->cancellationForm['date'] = $today;
        $this->collection['date'] = $today;
    }

    private function resetFeedback(): void
    {
        $this->resetValidation();
    }

    private function refreshVersion(string $notice = 'تم حفظ العملية.'): void
    {
        $this->resetValidation();
        $this->version = DB::table('workshop_jobs')->where('id', $this->jobId)->value('version');
        session()->flash('workshop_notice', $notice);
    }

    private function local(string $time): string
    {
        abort_unless(trim($time) !== '', 422, 'أدخل التاريخ والوقت.');

        return CarbonImmutable::parse($time, 'Africa/Cairo')->toIso8601String();
    }

    public function addTest(): void
    {
        $this->diagnosis['required_tests'][] = ['name' => '', 'required' => true];
    }

    public function assign(): void
    {
        $this->resetFeedback();
        try {
            app(WorkshopActions::class)->assign(auth()->id(), $this->jobId, $this->version, (int) $this->workshopId, (int) $this->technicianId, trim($this->assignReason));
        } catch (ValidationException $e) {
            throw $this->remapValidationKey($e, 'reason', 'assignReason');
        }
        $this->assignReason = '';
        $this->refreshVersion('تم إسناد الفني وحفظ العملية بنجاح.');
    }

    public function updatedDiagnosisEstimatedDays($value): void
    {
        if (is_numeric($value) && (float) $value > 0 && empty($this->diagnosis['estimated_completion'])) {
            $this->diagnosis['estimated_completion'] = now('Africa/Cairo')->addMinutes((int) round((float) $value * 1440))->format('Y-m-d\TH:i');
        }
    }

    public function diagnose(): void
    {
        $this->resetFeedback();
        $d = $this->diagnosis;
        $d['estimated_days'] = ($d['estimated_days'] ?? '') !== '' ? $d['estimated_days'] : null;
        $d['estimated_completion'] = $d['estimated_completion'] ? $this->local($d['estimated_completion']) : null;
        app(WorkshopActions::class)->diagnose(auth()->id(), $this->jobId, $this->version, $d);
        $this->refreshVersion();
    }

    public function proposeEstimate(): void
    {
        $this->resetFeedback();
        $this->estimate['billable_amount'] = $this->sellingNet() ?? '';
        $this->estimateId = (string) app(WorkshopEstimates::class)->propose(auth()->id(), $this->jobId, $this->version, $this->estimate);
        $this->internalApprovalEvidence = '';
        $this->customerDecisionEvidence = '';
        $this->refreshVersion();
    }

    private function sellingNet(): ?string
    {
        foreach (['parts_selling', 'labor_selling', 'other_selling', 'discount_amount'] as $key) {
            if (! preg_match('/^\d{1,16}(\.\d{1,2})?$/D', (string) $this->estimate[$key])) {
                return null;
            }
        }

        return bcsub(bcadd(bcadd($this->estimate['parts_selling'], $this->estimate['labor_selling'], 2), $this->estimate['other_selling'], 2), $this->estimate['discount_amount'], 2);
    }

    public function updatedEstimateId(): void
    {
        $this->internalApprovalEvidence = '';
        $this->customerDecisionEvidence = '';
    }

    public function decideEstimate(): void
    {
        $this->resetFeedback();
        app(RepairOffers::class)->approve(auth()->id(), $this->jobId, $this->version, (int) $this->estimateId, $this->internalApprovalEvidence);
        $this->internalApprovalEvidence = '';
        $this->customerDecisionEvidence = '';
        $this->refreshVersion('تم اعتماد السعر داخليًا بنجاح.');
    }

    public function issueQuote(): void
    {
        $this->resetFeedback();
        app(RepairOffers::class)->issue(auth()->id(), $this->jobId, $this->version, (int) $this->estimateId);
        $this->internalApprovalEvidence = '';
        $this->customerDecisionEvidence = '';
        $this->refreshVersion('تم إصدار عرض الإصلاح بنجاح.');
    }

    public function acceptQuote(): void
    {
        $this->resetFeedback();
        app(RepairOffers::class)->accept(auth()->id(), $this->jobId, $this->version, (int) $this->estimateId, $this->accepted, $this->customerDecisionEvidence);
        $this->customerDecisionEvidence = '';
        $this->refreshVersion('تم توثيق قرار العميل بنجاح.');
    }

    public function authorizeNonbillable(): void
    {
        $this->resetFeedback();
        app(RepairOffers::class)->nonbillable(auth()->id(), $this->jobId, $this->version, $this->nonbillableKind, $this->warrantySource ? (int) $this->warrantySource : null, $this->nonbillableEvidence);
        $this->nonbillableEvidence = '';
        $this->refreshVersion();
    }

    public function authorizeContract(): void
    {
        $this->resetFeedback();
        app(RepairOffers::class)->contract(auth()->id(), $this->jobId, $this->version, $this->contractEvidence);
        $this->contractEvidence = '';
        $this->refreshVersion();
    }

    public function updatedRequirementId(): void
    {
        $this->reset('reservationId', 'issueId', 'quantity', 'partSerials');
    }

    public function selectRequirement(int $requirement): void
    {
        $w = DB::table('workshop_jobs')->find($this->jobId);
        abort_unless($w, 404);
        app(WorkshopAccess::class)->authorize(auth()->id(), $w->branch_id);
        abort_unless(DB::table('workshop_part_requirements')->where('job_id', $w->id)->where('id', $requirement)->exists(), 404);
        $this->requirementId = (string) $requirement;
        $this->updatedRequirementId();
    }

    private function remapValidationKey(ValidationException $e, string $from, string $to): ValidationException
    {
        $errors = [];
        foreach ($e->errors() as $key => $messages) {
            $errors[$key === $from ? $to : $key] = $messages;
        }

        return ValidationException::withMessages($errors);
    }

    public function dispatchTransfer(): void
    {
        $this->resetFeedback();
        try {
            $this->transferId = (string) app(WorkshopCustody::class)->dispatch(auth()->id(), $this->jobId, $this->version, (int) $this->destinationWorkshopId, $this->transferKey, $this->transferCondition, trim($this->transferReason));
        } catch (ValidationException $e) {
            throw $this->remapValidationKey($e, 'reason', 'transferReason');
        }
        $this->transferReason = '';
        $this->transferKey = (string) Str::uuid();
        $this->refreshVersion();
    }

    public function receiveTransfer(): void
    {
        $this->resetFeedback();
        app(WorkshopCustody::class)->receive(auth()->id(), $this->jobId, $this->version, (int) $this->transferId, $this->transferKey, $this->transferCondition);
        $this->transferKey = (string) Str::uuid();
        $this->refreshVersion();
    }

    public function state(string $action): void
    {
        $this->resetFeedback();
        try {
            app(WorkshopExecution::class)->state(auth()->id(), $this->jobId, $this->version, $action, trim($this->stateReason));
        } catch (ValidationException $e) {
            throw $this->remapValidationKey($e, 'reason', 'stateReason');
        }
        $this->stateReason = '';
        $this->refreshVersion();
    }

    public function recordWork(): void
    {
        $this->resetFeedback();
        $d = $this->record;
        $d['started_at'] = $this->local($d['started_at']);
        $d['ended_at'] = $this->local($d['ended_at']);
        $this->recordId = (string) app(WorkshopExecution::class)->record(auth()->id(), $this->jobId, $this->version, $this->recordKey, $d);
        $this->recordKey = (string) Str::uuid();
        $this->refreshVersion();
    }

    public function recordTest(): void
    {
        $this->resetFeedback();
        app(WorkshopExecution::class)->test(auth()->id(), $this->jobId, $this->version, $this->test);
        $this->refreshVersion();
    }

    public function verify(): void
    {
        $this->resetFeedback();
        app(WorkshopExecution::class)->verify(auth()->id(), $this->jobId, $this->version, $this->finalCondition, $this->remainingFaults);
        $this->refreshVersion();
    }

    public function unrepairable(): void
    {
        $this->resetFeedback();
        try {
            app(WorkshopExecution::class)->unrepairable(auth()->id(), $this->jobId, $this->version, trim($this->unrepairableReason));
        } catch (ValidationException $e) {
            throw $this->remapValidationKey($e, 'reason', 'unrepairableReason');
        }
        $this->unrepairableReason = '';
        $this->refreshVersion();
    }

    public function deliver(): void
    {
        $this->resetFeedback();
        $d = $this->delivery;
        $d['delivered_at'] = $this->local($d['delivered_at']);
        app(WorkshopExecution::class)->deliver(auth()->id(), $this->jobId, $this->version, $this->deliveryKey, $d);
        $this->refreshVersion();
    }

    public function requestPart(): void
    {
        $this->resetFeedback();
        $this->requirementId = (string) app(WorkshopParts::class)->requirement(auth()->id(), $this->jobId, $this->version, $this->part);
        $this->refreshVersion();
    }

    public function approveAlternative(): void
    {
        $this->resetFeedback();
        try {
            $this->requirementId = (string) app(WorkshopParts::class)->alternative(auth()->id(), $this->jobId, $this->version, (int) $this->requirementId, (int) $this->alternativeProduct, trim($this->alternativeReason));
        } catch (ValidationException $e) {
            throw $this->remapValidationKey($e, 'reason', 'alternativeReason');
        }
        $this->alternativeReason = '';
        $this->refreshVersion();
    }

    public function reservePart(): void
    {
        $this->resetFeedback();
        $r = app(WorkshopParts::class)->reserve(auth()->id(), $this->jobId, (int) $this->requirementId, $this->quantity, $this->reserveKey);
        $this->reservationId = (string) $r['id'];
        $this->reserveKey = (string) Str::uuid();
        $this->refreshVersion();
    }

    public function issuePart(): void
    {
        $this->resetFeedback();
        app(WorkshopParts::class)->issue(auth()->id(), $this->jobId, (int) $this->reservationId, $this->quantity, $this->issueKey);
        $this->issueKey = (string) Str::uuid();
        $this->refreshVersion();
    }

    public function releasePart(): void
    {
        $this->resetFeedback();
        app(WorkshopParts::class)->release(auth()->id(), $this->jobId, (int) $this->reservationId, (string) Str::uuid());
        $this->refreshVersion();
    }

    public function returnPart(): void
    {
        $this->resetFeedback();
        try {
            app(WorkshopParts::class)->returnUnused(auth()->id(), $this->jobId, (int) $this->issueId, $this->quantity, $this->returnKey, trim($this->returnPartReason), preg_split('/\R/u', $this->partSerials, -1, PREG_SPLIT_NO_EMPTY));
        } catch (ValidationException $e) {
            throw $this->remapValidationKey($e, 'reason', 'returnPartReason');
        }
        $this->returnPartReason = '';
        $this->returnKey = (string) Str::uuid();
        $this->refreshVersion();
    }

    public function usePart(): void
    {
        $this->resetFeedback();
        app(WorkshopParts::class)->usage(auth()->id(), $this->jobId, (int) $this->recordId, (int) $this->requirementId, $this->quantity, preg_split('/\R/u', $this->partSerials, -1, PREG_SPLIT_NO_EMPTY));
        $this->refreshVersion();
    }

    public function requestInvoice(): void
    {
        $this->resetFeedback();
        app(WorkshopFinance::class)->requestInvoice(auth()->id(), $this->jobId, $this->invoiceKey, $this->invoiceDate, $this->dueDate);
        $this->refreshVersion();
    }

    public function invoiceStep(int $version, string $step): void
    {
        $this->resetFeedback();
        $invoice = app(WorkshopFinance::class)->invoice(auth()->id(), $this->jobId);
        abort_unless($invoice, 409, 'أحل الإصلاح للفوترة أولاً.');
        $api = app(ReceivablesPayablesApi::class);
        match ($step) {
            'validate' => $api->validateCustomerInvoice(auth()->id(), $invoice['id'], $version),
            'post' => $api->postCustomerInvoice(auth()->id(), $invoice['id'], $version),
            default => abort(404),
        };
        session()->flash('workshop_notice', 'تم تحديث الفاتورة من الإجراء المالي المعتمد.');
    }

    public function collectInvoice(): void
    {
        $this->resetFeedback();
        $w = DB::table('workshop_jobs')->find($this->jobId);
        abort_unless($w, 404);
        $invoice = app(WorkshopFinance::class)->invoice(auth()->id(), $w->id);
        abort_unless($invoice && $invoice['balance_available'] && ! empty($invoice['open_item_id']), 409, 'التحصيل يحتاج فاتورة مرحلة وذمة متاحة.');
        $result = app(TreasuryApi::class)->executeCustomerCollection(auth()->id(), [
            'idempotency_key' => $this->collectionKey, 'branch_id' => $w->branch_id, 'customer_id' => $w->customer_id,
            'account_id' => $this->collection['account_id'], 'date' => $this->collection['date'],
            'amount' => $this->collection['amount'], 'reference' => $this->collection['reference'], 'allow_advance' => false,
        ], [['open_item_id' => $invoice['open_item_id'], 'amount' => $this->collection['amount']]]);
        $this->collectionMovementId = $result['movement_id'];
        $this->collectionKey = (string) Str::uuid();
        $this->reset('collection');
        $this->collection['date'] = now('Africa/Cairo')->toDateString();
        session()->flash('workshop_notice', 'تم تحصيل المبلغ وتخصيصه على فاتورة الإصلاح وحفظ سند القبض.');
    }

    public function recordDeposit(): void
    {
        $this->resetFeedback();
        app(WorkshopFinance::class)->collectDeposit(auth()->id(), $this->jobId, $this->depositKey, $this->deposit);
        $this->depositKey = (string) Str::uuid();
        $this->reset('deposit');
        $this->deposit['date'] = now('Africa/Cairo')->toDateString();
        session()->flash('workshop_notice', 'تم تسجيل العربون وربطه بأمر الإصلاح وإصدار سند القبض.');
    }

    public function applyDeposit(): void
    {
        $this->resetFeedback();
        app(WorkshopFinance::class)->applyDeposit(
            auth()->id(),
            $this->jobId,
            (int) $this->applyAdvance['advance_id'],
            $this->applyKey,
            (string) $this->applyAdvance['date'],
            (string) $this->applyAdvance['amount']
        );
        $this->applyKey = (string) Str::uuid();
        $this->reset('applyAdvance');
        $this->applyAdvance['date'] = now('Africa/Cairo')->toDateString();
        session()->flash('workshop_notice', 'تم تطبيق العربون على فاتورة الإصلاح وترحيل القيد.');
    }

    public function refundDeposit(): void
    {
        $this->resetFeedback();
        app(WorkshopFinance::class)->refundDeposit(
            auth()->id(),
            $this->jobId,
            (int) $this->refundAdvance['advance_id'],
            (int) $this->refundAdvance['account_id'],
            (string) $this->refundAdvance['amount'],
            (string) $this->refundAdvance['date'],
            $this->refundKey,
            (string) $this->refundAdvance['reference']
        );
        $this->refundKey = (string) Str::uuid();
        $this->reset('refundAdvance');
        $this->refundAdvance['date'] = now('Africa/Cairo')->toDateString();
        session()->flash('workshop_notice', 'تم رد المبلغ للعميل من الخزينة وربط الحركة بأمر الإصلاح.');
    }

    public function cancelAfterDiagnosis(): void
    {
        $this->resetFeedback();
        app(WorkshopExecution::class)->cancelAfterDiagnosis(auth()->id(), $this->jobId, $this->version, $this->cancellationForm);
        $this->refreshVersion();
    }

    public function recognizeLabor(): void
    {
        $this->resetFeedback();
        app(WorkshopFinance::class)->recognizeLabor(auth()->id(), $this->jobId, (int) $this->laborEntryId);
        $this->refreshVersion();
    }

    public function linkExpense(): void
    {
        $this->resetFeedback();
        try {
            app(WorkshopFinance::class)->linkExpense(auth()->id(), $this->jobId, (int) $this->expenseJournal, trim($this->expenseReason));
        } catch (ValidationException $e) {
            throw $this->remapValidationKey($e, 'reason', 'expenseReason');
        }
        $this->expenseReason = '';
        $this->refreshVersion();
    }

    public function proposeRate(): void
    {
        $this->resetFeedback();
        $w = DB::table('workshop_jobs')->find($this->jobId);
        $this->rateId = (string) app(WorkshopEstimates::class)->proposeRate(auth()->id(), $this->rate + ['branch_id' => $w->branch_id]);
        $this->refreshVersion();
    }

    public function approveRate(): void
    {
        $this->resetFeedback();
        app(WorkshopEstimates::class)->approveRate(auth()->id(), (int) $this->rateId);
        $this->refreshVersion();
    }

    public function exception($e, $stopPropagation): void
    {
        if ($e instanceof HttpException && in_array($e->getStatusCode(), [409, 422])) {
            $this->addError('operation', $e->getMessage() ?: 'تغير السجل أو العملية غير صالحة.');
            $stopPropagation();
        }
    }

    public function render()
    {
        $actor = auth()->id();
        $access = app(WorkshopAccess::class);
        $w = DB::table('workshop_jobs')->find($this->jobId);
        abort_unless($w, 404);
        $access->authorize($actor, $w->branch_id);
        abort_unless(in_array($this->tab, ['details', 'estimate', 'work', 'parts', 'costs', 'testing', 'delivery', 'billing', 'history']), 404);
        if ($this->tab === 'costs') {
            $access->authorize($actor, $w->branch_id, 'cost_view');
        }
        $requirements = DB::table('workshop_part_requirements')->where('job_id', $w->id)->get();
        $ids = $requirements->pluck('id');
        $stockControls = ['reserve' => false, 'issue' => false, 'return' => false];
        if ($this->tab === 'parts') {
            $selectedRequirement = $requirements->firstWhere('id', (int) $this->requirementId);
            foreach ($selectedRequirement ? [$selectedRequirement->warehouse_id] : [] as $warehouse) {
                foreach (['reserve' => 'reservation_manage', 'issue' => 'issue_post', 'return' => 'correction_execute'] as $control => $permission) {
                    try {
                        app(OrganizationApi::class)->authorize(new AuthorizeRequest($actor, 'M06.'.$permission, $w->branch_id, $warehouse));
                        if ($control !== 'reserve') {
                            app(OrganizationApi::class)->authorize(new AuthorizeRequest($actor, 'M11.journal_post', $w->branch_id));
                        }
                        $stockControls[$control] = true;
                    } catch (ContractException) {
                        // Workshop permissions do not grant stock or journal authority.
                    }
                }
            }
        }
        $canCosts = $access->allows($actor, $w->branch_id, 'cost_view');
        $canBillingHandoff = $access->billingHandoff($actor, $w->branch_id);
        $needsCatalog = ($this->tab === 'estimate' && (($canCosts && $access->allows($actor, $w->branch_id, 'estimate_manage')) || $access->allows($actor, $w->branch_id, 'customer_acceptance')))
            || ($this->tab === 'parts' && ($access->allows($actor, $w->branch_id, 'parts_request') || $access->allows($actor, $w->branch_id, 'parts_alternative_approve')));
        $catalogAvailable = false;
        if ($needsCatalog) {
            try {
                app(OrganizationApi::class)->authorize(new AuthorizeRequest($actor, 'M02.product_view'));
                $catalogAvailable = true;
            } catch (ContractException) {
                // A technician can read and consume the assigned job's recorded parts
                // without receiving global catalog or warehouse authority.
            }
        }
        $products = $catalogAvailable ? app(ProductsApi::class)->listMasters(new ListMastersRequest($actor, 'products', mb_substr($this->productSearch, 0, 200), true, 1, 100))->items : [];
        if ($catalogAvailable) {
            foreach (array_unique(array_filter([$this->part['product_id'], $this->estimate['product_id'], $this->alternativeProduct, $this->cancellationForm['product_id']])) as $id) {
                if (! collect($products)->contains('id', (int) $id)) {
                    $products[] = app(ProductsApi::class)->getProduct(new GetProductRequest($actor, (int) $id))->product;
                }
            }
        }
        $estimates = $access->allows($actor, $w->branch_id, 'quote_issue') || $access->allows($actor, $w->branch_id, 'customer_acceptance') || $canCosts || $access->allows($actor, $w->branch_id, 'estimate_manage') || $access->allows($actor, $w->branch_id, 'estimate_approve') ? DB::table('workshop_estimates')->where('job_id', $w->id)->get() : collect();

        $users = app(OrganizationApi::class)->projectAssignees($actor, $w->branch_id);
        $memberIds = DB::table('workshop_members')->where('workshop_id', $w->workshop_id)->where('active', true)->pluck('technician_id');
        $technicians = array_values(array_filter($users, fn ($user) => $memberIds->contains($user['id']) && $access->allows((int) $user['id'], $w->branch_id, 'execute')));
        $partLabels = [];
        $collectionAccounts = [];
        $canValidateInvoice = false;
        $canPostInvoice = false;
        if (in_array($this->tab, ['delivery', 'billing'])) {
            foreach (['canValidateInvoice' => 'M12.customer_invoice_manage', 'canPostInvoice' => 'M12.customer_invoice_post'] as $flag => $permission) {
                try {
                    app(OrganizationApi::class)->authorize(new AuthorizeRequest($actor, $permission, $w->branch_id));
                    $$flag = true;
                } catch (ContractException) {
                }
            }
            try {
                app(OrganizationApi::class)->authorize(new AuthorizeRequest($actor, 'M12.ar_view', $w->branch_id));
                $collectionAccounts = app(TreasuryApi::class)->collectionAccounts($actor, $w->branch_id);
            } catch (ContractException $e) {
                // Keep operational delivery available when financial authority is absent.
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 403) {
                    throw $e;
                }
            }
        }
        if ($this->tab === 'parts') {
            foreach ($requirements->pluck('product_id')->unique() as $productId) {
                try {
                    $product = app(ProductsApi::class)->inventoryProduct($actor, (int) $productId);
                    $partLabels[$productId] = $product['sku'].' · '.$product['name'];
                } catch (ContractException) {
                    // Recorded source references remain readable without granting global catalog access.
                }
            }
        }

        $offerNet = $this->sellingNet();
        $offerTaxTreatment = (string) ($this->estimate['tax_treatment'] ?? 'vat_14');
        $offerTaxPreview = $offerNet === null ? null : match ($offerTaxTreatment) {
            'exempt_0' => '0.00',
            'vat_14' => FinancialDecimal::round(bcmul($offerNet, '0.14', 10)),
            default => null,
        };
        $offerTotalPreview = $offerNet !== null && $offerTaxPreview !== null ? bcadd($offerNet, $offerTaxPreview, 2) : null;
        $canSelfApprove = app(OrganizationApi::class)->allowsSelfApproval($actor, 'workshops');

        $cancellation = DB::table('workshop_cancellations')->where('job_id', $w->id)->first();
        $invoice = (in_array($w->status, ['verified', 'delivered']) || ($cancellation && bccomp((string) $cancellation->fee_amount, '0', 2) > 0)) && $canBillingHandoff
            ? app(WorkshopFinance::class)->invoice($actor, $w->id)
            : null;
        $financialLedger = ['available' => false, 'advances' => [], 'collections' => [], 'totals' => null];
        $canApplyAdvance = false;
        $canRefundAdvance = false;
        $refundAccounts = [];
        $customerAdvanceMapped = false;
        $financialActivation = ['activated' => false, 'go_live_date' => null, 'customer_advance_mapped' => false];
        $canViewAccountingSetup = false;
        if (in_array($this->tab, ['delivery', 'billing'], true)) {
            $financialActivation = app(AccountingApi::class)->activationStatus();
            try {
                app(OrganizationApi::class)->authorize(new AuthorizeRequest($actor, 'M11.setup_view'));
                $canViewAccountingSetup = true;
            } catch (ContractException) {
            }
        }
        $customerAdvanceMapped = (bool) $financialActivation['customer_advance_mapped'];
        if ($this->tab === 'billing') {
            $financialLedger = $canBillingHandoff ? app(WorkshopFinance::class)->ledger($actor, $w->id) : $financialLedger;
            foreach (['canApplyAdvance' => 'M12.advance_apply', 'canRefundAdvance' => 'M13.advance_refund'] as $flag => $permission) {
                try {
                    app(OrganizationApi::class)->authorize(new AuthorizeRequest($actor, $permission, $w->branch_id));
                    $$flag = true;
                } catch (ContractException) {
                }
            }
            if ($canRefundAdvance) {
                try {
                    $refundAccounts = app(TreasuryApi::class)->advanceRefundAccounts($actor, $w->branch_id);
                } catch (\Throwable) {
                    $refundAccounts = [];
                }
            }
        }

        return view('workshops.job', compact('w', 'access', 'requirements', 'estimates', 'canCosts', 'canBillingHandoff', 'catalogAvailable', 'stockControls', 'users', 'technicians', 'partLabels', 'collectionAccounts', 'canValidateInvoice', 'canPostInvoice', 'offerNet', 'offerTaxPreview', 'offerTotalPreview', 'canSelfApprove', 'cancellation', 'financialLedger', 'canApplyAdvance', 'canRefundAdvance', 'refundAccounts', 'customerAdvanceMapped', 'financialActivation', 'canViewAccountingSetup') + ['jobTemporaryOuts' => app(TemporaryOutQuery::class)->forJob($actor, $w->id), 'quotes' => DB::table('workshop_quotes')->where('job_id', $w->id)->get(), 'quoteApprovals' => DB::table('workshop_quote_approvals')->whereIn('estimate_id', $estimates->pluck('id'))->get(), 'deliveries' => DB::table('workshop_deliveries')->where('job_id', $w->id)->get(), 'availability' => $this->tab === 'parts' && ! empty($this->part['product_id']) && ! empty($this->part['warehouse_id']) ? app(InventoryApi::class)->getAvailability($actor, (int) $this->part['warehouse_id'], (int) $this->part['product_id']) : null, 'intake' => DB::table('workshop_intakes')->find($w->intake_id), 'workshops' => $access->query($actor, 'workshops')->where('branch_id', $w->branch_id)->where('active', true)->get(), 'products' => $products, 'warehouses' => $this->tab === 'parts' ? app(InventoryApi::class)->reservationWarehouses($actor, $w->branch_id) : [], 'records' => DB::table('workshop_work_records')->where('job_id', $w->id)->get(), 'laborEntries' => $canCosts ? DB::table('workshop_labor_entries')->where('job_id', $w->id)->get() : collect(), 'customerParts' => DB::table('workshop_customer_parts')->where('job_id', $w->id)->get(), 'rates' => $canCosts ? DB::table('workshop_rates')->where('branch_id', $w->branch_id)->get() : collect(), 'tests' => DB::table('workshop_tests')->where('job_id', $w->id)->get(), 'reservations' => DB::table('workshop_part_reservations')->whereIn('requirement_id', $ids)->get(), 'issues' => DB::table('workshop_part_issues')->whereIn('requirement_id', $ids)->get($canCosts ? ['*'] : ['id', 'requirement_id', 'reservation_id', 'quantity', 'movement_id', 'serials']), 'costs' => $this->tab === 'costs' ? app(WorkshopFinance::class)->costs($actor, $w->id) : null, 'profitability' => $this->tab === 'costs' ? app(WorkshopFinance::class)->profitability($actor, $w->id) : null, 'invoice' => $invoice, 'history' => DB::table('workshop_activities')->where('job_id', $w->id)->orderBy('id')->get(), 'verifications' => DB::table('workshop_verifications')->where('job_id', $w->id)->get()]);
    }
}
