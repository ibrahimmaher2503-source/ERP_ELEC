<?php

namespace App\Modules\WorkshopRepairs\Application;

use App\Modules\Accounting\Domain\FinancialDecimal;
use App\Modules\Parties\Application\Contracts\CustomersApi;
use App\Modules\Parties\Application\Contracts\GetCustomerRequest;
use App\Modules\Products\Application\Contracts\GetProductRequest;
use App\Modules\Products\Application\Contracts\ProductsApi;
use App\Modules\Sales\Application\Contracts\SalesOrdersApi;
use App\Modules\System\Application\Contracts\OfficialDocuments;
use App\Modules\System\Application\RecordAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class TemporaryOutActions
{
    public function create(int $actor, array $input): int
    {
        $data = Validator::make($input, [
            'branch_id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', Rule::in(['replacement', 'rental'])],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'intake_id' => ['nullable', 'integer', 'min:1'],
            'job_id' => ['nullable', 'integer', 'min:1'],
            'original_ampere' => ['nullable', 'string', 'max:80'],
            'ampere_mismatch_acknowledged' => ['sometimes', 'boolean'],
            'product_id' => ['required', 'integer', 'min:1'],
            'breaking_capacity' => ['nullable', 'string', 'max:60'],
            'quantity' => ['required', 'string'],
            'serial_number' => ['nullable', 'string', 'max:200'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'issued_on' => ['required', 'date_format:Y-m-d'],
            'expected_return_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'rental_rate_mode' => ['nullable', Rule::in(['daily', 'monthly'])],
            'rental_unit_rate' => ['nullable', 'string'],
            'rental_duration_value' => ['nullable', 'string'],
            'deposit_amount' => ['nullable', 'string'],
            'deposit_refundable' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        $branchId = (int) $data['branch_id'];
        app(WorkshopAccess::class)->authorize($actor, $branchId, 'custody');

        $quantity = FinancialDecimal::value($data['quantity'], 8);
        if (bccomp($quantity, '0', 8) <= 0) {
            throw ValidationException::withMessages(['quantity' => 'الكمية يجب أن تكون أكبر من صفر.']);
        }

        return DB::transaction(function () use ($actor, $data, $branchId, $quantity): int {
            $kind = (string) $data['kind'];
            $job = null;
            $intake = null;
            $customerId = empty($data['customer_id']) ? null : (int) $data['customer_id'];

            if (! empty($data['job_id'])) {
                $job = DB::table('workshop_jobs')->find((int) $data['job_id']);
                abort_unless($job && (int) $job->branch_id === $branchId, 422, 'أمر الإصلاح غير موجود أو لا يتبع هذا الفرع.');
                $intake = DB::table('workshop_intakes')->find($job->intake_id);
                $customerId = $customerId ?: ($job->customer_id ? (int) $job->customer_id : null);
            } elseif (! empty($data['intake_id'])) {
                $intake = DB::table('workshop_intakes')->find((int) $data['intake_id']);
                abort_unless($intake && (int) $intake->branch_id === $branchId, 422, 'ملف الاستلام غير موجود أو لا يتبع هذا الفرع.');
                $customerId = $customerId ?: ($intake->customer_id ? (int) $intake->customer_id : null);
            }

            if ($customerId === null) {
                throw ValidationException::withMessages(['customer_id' => 'اختر العميل المستلم للخروج المؤقت.']);
            }
            $customer = app(CustomersApi::class)->getCustomer(new GetCustomerRequest($actor, $customerId));

            $productsApi = app(ProductsApi::class);
            $product = $productsApi->getProduct(new GetProductRequest($actor, (int) $data['product_id']))->product;
            if (! $product['active'] || $product['kind'] === 'service') {
                throw ValidationException::withMessages(['product_id' => 'اختر صنفًا ماديًا نشطًا من الكتالوج.']);
            }

            $breakingCapacity = $productsApi->validateBreakingCapacity($product, $data['breaking_capacity'] ?? null, 'breaking_capacity');

            $serialNumber = trim((string) ($data['serial_number'] ?? '')) ?: null;
            if ($product['tracking'] === 'serial' && $serialNumber === null) {
                throw ValidationException::withMessages(['serial_number' => 'الرقم المسلسل إلزامي للأصناف المتتبعة بالسيريال.']);
            }

            $specs = $productsApi->extractGuidedSpec($product);
            $replacementAmpere = trim((string) ($specs['spec_ampere'] ?? '')) ?: null;
            $originalAmpere = trim((string) ($data['original_ampere'] ?? '')) ?: null;

            if ($kind === 'replacement' && $originalAmpere === null && $intake?->product_id) {
                try {
                    $origProduct = $productsApi->getProduct(new GetProductRequest($actor, (int) $intake->product_id))->product;
                    $originalAmpere = trim((string) ($productsApi->extractGuidedSpec($origProduct)['spec_ampere'] ?? '')) ?: null;
                } catch (\Throwable) {
                }
            }

            $ampereMismatchAcknowledged = (bool) ($data['ampere_mismatch_acknowledged'] ?? false);
            if ($kind === 'replacement' && $originalAmpere !== null && $replacementAmpere !== null) {
                $normOrig = self::normalizeAmpere($originalAmpere);
                $normRep = self::normalizeAmpere($replacementAmpere);
                if ($normOrig !== '' && $normRep !== '' && $normOrig !== $normRep && ! $ampereMismatchAcknowledged) {
                    throw ValidationException::withMessages([
                        'ampere_mismatch_acknowledged' => "تنبيه: أمبير الصنف البديل ({$replacementAmpere}) يختلف عن أمبير القاطع الأصلي ({$originalAmpere}). فعّل خانة تأكيد اختلاف الأمبير للمتابعة.",
                    ]);
                }
            }

            $rentalRateMode = null;
            $rentalUnitRate = null;
            $rentalDurationValue = null;
            $depositAmount = null;
            $depositRefundable = true;

            if ($kind === 'rental') {
                if (empty($data['rental_rate_mode'])) {
                    throw ValidationException::withMessages(['rental_rate_mode' => 'حدد طريقة حساب الإيجار (يومي أو شهري).']);
                }
                if (($data['rental_unit_rate'] ?? '') === '') {
                    throw ValidationException::withMessages(['rental_unit_rate' => 'أدخل سعر الإيجار للوحدة (يومي أو شهري).']);
                }
                $rentalRateMode = (string) $data['rental_rate_mode'];
                $rentalUnitRate = FinancialDecimal::value((string) $data['rental_unit_rate'], 2);
                if (bccomp($rentalUnitRate, '0', 2) <= 0) {
                    throw ValidationException::withMessages(['rental_unit_rate' => 'سعر الإيجار يجب أن يكون أكبر من صفر.']);
                }
                if (($data['rental_duration_value'] ?? '') !== '' && $data['rental_duration_value'] !== null) {
                    $rentalDurationValue = FinancialDecimal::value((string) $data['rental_duration_value'], 2);
                }
                if (($data['deposit_amount'] ?? '') !== '' && $data['deposit_amount'] !== null) {
                    $depositAmount = FinancialDecimal::value((string) $data['deposit_amount'], 2);
                }
                $depositRefundable = (bool) ($data['deposit_refundable'] ?? true);
            }

            $number = app(OfficialDocuments::class)->nextOperationalReference('temporary_out', $data['issued_on']);

            $id = DB::table('workshop_temporary_outs')->insertGetId([
                'number' => $number,
                'branch_id' => $branchId,
                'kind' => $kind,
                'status' => 'out',
                'customer_id' => $customer->id,
                'customer_name' => $customer->name,
                'intake_id' => $intake?->id,
                'job_id' => $job?->id,
                'original_ampere' => $originalAmpere,
                'replacement_ampere' => $replacementAmpere,
                'ampere_mismatch_acknowledged' => $ampereMismatchAcknowledged,
                'product_id' => $product['id'],
                'product_sku' => $product['sku'],
                'product_name' => $product['name'],
                'breaking_capacity' => $breakingCapacity,
                'quantity' => $quantity,
                'serial_number' => $serialNumber,
                'warehouse_id' => empty($data['warehouse_id']) ? null : (int) $data['warehouse_id'],
                'issued_on' => $data['issued_on'],
                'expected_return_on' => $data['expected_return_on'],
                'rental_rate_mode' => $rentalRateMode,
                'rental_unit_rate' => $rentalUnitRate,
                'rental_duration_value' => $rentalDurationValue,
                'deposit_amount' => $depositAmount,
                'deposit_refundable' => $depositRefundable,
                'deposit_returned' => false,
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
                'version' => 1,
                'created_by' => $actor,
                'updated_by' => $actor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            app(RecordAudit::class)->execute($actor, 'temporary_out', $id, 'temporary_out.created', null, [
                'number' => $number,
                'kind' => $kind,
                'customer_id' => $customer->id,
                'job_id' => $job?->id,
                'product_id' => $product['id'],
                'breaking_capacity' => $breakingCapacity,
                'quantity' => $quantity,
                'serial_number' => $serialNumber,
                'financial_posting' => 'deferred_pending_accountant_decision',
            ], 'succeeded', 'WorkshopRepairs');

            return $id;
        }, 5);
    }

    public function markReturned(int $actor, int $id, int $version, array $input): void
    {
        $data = Validator::make($input, [
            'returned_on' => ['required', 'date_format:Y-m-d'],
            'return_condition' => ['required', Rule::in(['good', 'used', 'damaged'])],
            'deposit_returned' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        DB::transaction(function () use ($actor, $id, $version, $data): void {
            $row = DB::table('workshop_temporary_outs')->lockForUpdate()->find($id);
            abort_unless($row, 404);
            app(WorkshopAccess::class)->authorize($actor, (int) $row->branch_id, 'custody');
            abort_unless((int) $row->version === $version, 409, 'تغير السجل؛ أعد تحميل الصفحة قبل الحفظ.');
            abort_unless($row->status === 'out', 409, 'تم إغلاق هذا الخروج المؤقت بالفعل.');
            if ($data['returned_on'] < $row->issued_on) {
                throw ValidationException::withMessages(['returned_on' => 'تاريخ الإرجاع لا يمكن أن يسبق تاريخ الخروج.']);
            }

            $mergedNotes = trim((string) ($row->notes ?? ''));
            if (! empty(trim((string) ($data['notes'] ?? '')))) {
                $mergedNotes = trim($mergedNotes."\n[إرجاع {$data['returned_on']}] ".trim((string) $data['notes']));
            }

            DB::table('workshop_temporary_outs')->where('id', $id)->update([
                'status' => 'returned',
                'returned_on' => $data['returned_on'],
                'return_condition' => $data['return_condition'],
                'deposit_returned' => (bool) ($data['deposit_returned'] ?? false),
                'notes' => $mergedNotes ?: null,
                'version' => $version + 1,
                'updated_by' => $actor,
                'updated_at' => now(),
            ]);

            app(RecordAudit::class)->execute($actor, 'temporary_out', $id, 'temporary_out.returned', ['status' => 'out'], [
                'status' => 'returned',
                'returned_on' => $data['returned_on'],
                'return_condition' => $data['return_condition'],
                'deposit_returned' => (bool) ($data['deposit_returned'] ?? false),
            ], 'succeeded', 'WorkshopRepairs');
        }, 5);
    }

    public function convertReplacementToSale(int $actor, int $id, int $version, string $creationKey): int
    {
        Validator::make(compact('creationKey'), ['creationKey' => 'required|uuid'])->validate();

        return DB::transaction(function () use ($actor, $id, $version, $creationKey): int {
            $row = DB::table('workshop_temporary_outs')->lockForUpdate()->find($id);
            abort_unless($row, 404);
            app(WorkshopAccess::class)->authorize($actor, (int) $row->branch_id, 'custody');
            abort_unless((int) $row->version === $version, 409, 'تغير السجل؛ أعد تحميل الصفحة.');
            abort_unless($row->kind === 'replacement', 422, 'تحويل الخروج المؤقت إلى فاتورة/أمر بيع متاح لحالات البديل فقط.');
            abort_unless($row->status === 'out', 409, 'البديل مغلق أو سبق بيعه بالفعل.');

            $orderId = app(SalesOrdersApi::class)->createDraftFromTemporaryOut($actor, [
                'creation_key' => $creationKey,
                'branch_id' => (int) $row->branch_id,
                'customer_id' => (int) $row->customer_id,
                'product_id' => (int) $row->product_id,
                'quantity' => (string) $row->quantity,
                'breaking_capacity' => $row->breaking_capacity,
                'serial_number' => $row->serial_number,
                'reference' => $row->number,
            ]);

            DB::table('workshop_temporary_outs')->where('id', $id)->update([
                'status' => 'sold',
                'sold_order_id' => $orderId,
                'version' => $version + 1,
                'updated_by' => $actor,
                'updated_at' => now(),
            ]);

            app(RecordAudit::class)->execute($actor, 'temporary_out', $id, 'temporary_out.converted_to_sale', ['status' => 'out'], [
                'status' => 'sold',
                'sold_order_id' => $orderId,
            ], 'succeeded', 'WorkshopRepairs');

            return $orderId;
        }, 5);
    }

    public static function normalizeAmpere(string $value): string
    {
        if (preg_match('/(\d+(?:\.\d+)?)/', $value, $m)) {
            return rtrim(rtrim($m[1], '0'), '.') ?: '0';
        }

        return mb_strtolower(trim($value));
    }
}
