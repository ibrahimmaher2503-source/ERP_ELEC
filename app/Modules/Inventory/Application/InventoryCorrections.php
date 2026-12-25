<?php

namespace App\Modules\Inventory\Application;

use App\Modules\Inventory\Domain\InventoryChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class InventoryCorrections
{
    public function reverse(int $actor, array $data): array
    {
        return DB::transaction(function () use ($actor, $data) {
            InventoryActions::lock();
            $d = Validator::make($data, ['movement_id' => 'required|integer|min:1', 'quantity' => 'required|string', 'reason' => 'required|string|max:2000|not_regex:/\x00/', 'idempotency_key' => 'required|uuid', 'serials' => 'sometimes|array'])->validate();
            $m = DB::table('inventory_movements')->where('id', $d['movement_id'])->lockForUpdate()->first();
            abort_unless($m, 404);
            app(InventoryAccess::class)->authorize($actor, 'correction_execute', $m->warehouse_id);
            $quantity = app(InventoryLedger::class)->quantity($d['quantity']);
            $serials = $d['serials'] ?? [];
            sort($serials);
            $hash = hash('sha256', json_encode([$m->id, $quantity, $d['reason'], $serials], JSON_THROW_ON_ERROR));
            $old = DB::table('inventory_corrections')->where('idempotency_key', $d['idempotency_key'])->first();
            if ($old) {
                if ($old->payload_hash !== $hash) {
                    InventoryActions::fail('تعارض في مفتاح التصحيح.');
                }

                return (array) $old;
            }
            if ($m->reversal_id !== null) {
                InventoryActions::fail('صحّح المصدر الأصلي؛ سلاسل العكس غير مسموحة.');
            }
            $reversed = (string) DB::table('inventory_corrections')->where('movement_id', $m->id)->where('status', 'posted')->sum('quantity');
            $absolute = bccomp($m->quantity, '0', 8) > 0 ? $m->quantity : bcsub('0', $m->quantity, 8);
            if (bccomp(bcadd($reversed, $quantity, 8), $absolute, 8) > 0) {
                InventoryActions::fail('كمية التصحيح تتجاوز الكمية القابلة للعكس المتبقية.');
            }
            $doc = $m->document_id ? DB::table('inventory_documents')->find($m->document_id) : null;
            $internal = $m->source_module === 'Inventory' && $doc && in_array($doc->kind, ['issue', 'adjustment'], true) && $doc->status === 'posted' && in_array($m->operation, ['issue_post', 'adjustment_post', 'replacement_issue', 'rental_issue'], true);
            $movementId = null;
            if ($internal) {
                if (! DB::table('inventory_warehouses')->where('id', $m->warehouse_id)->value('active')) {
                    InventoryActions::fail('المستودع غير نشط.');
                }
                if (DB::table('inventory_movements')->where('warehouse_id', $m->warehouse_id)->where('product_id', $m->product_id)->where('id', '>', $m->id)->whereNull('reversal_id')->exists()) {
                    InventoryActions::fail('توجد حركات مخزون لاحقة تعتمد على هذا المصدر. راجع المصدر اللاحق قبل التصحيح.');
                }
                $key = 'correction:'.$d['idempotency_key'];
                $movementId = app(ValuedCorrections::class)->post($actor, $m, $quantity, $key, $serials);
            }
            $id = DB::table('inventory_corrections')->insertGetId(['movement_id' => $m->id, 'correcting_movement_id' => $movementId, 'quantity' => $quantity, 'reason' => $d['reason'], 'idempotency_key' => $d['idempotency_key'], 'serials' => json_encode($serials, JSON_THROW_ON_ERROR), 'payload_hash' => $hash, 'status' => $internal ? 'posted' : 'pending_financial', 'actor_id' => $actor, 'occurred_at' => now()]);
            $out = (array) DB::table('inventory_corrections')->find($id);
            event(new InventoryChanged($actor, 'inventory_correction', $id, $internal ? 'posted' : 'pending_financial', null, $out));

            return $out;
        });
    }

    /** Return equipment/quantity previously issued as a temporary replacement or rental. */
    public function returnLoan(int $actor, array $data): array
    {
        return DB::transaction(function () use ($actor, $data) {
            InventoryActions::lock();
            $d = Validator::make($data, [
                'movement_id' => 'required|integer|min:1',
                'quantity' => 'required|string',
                'reason' => 'required|string|max:2000|not_regex:/\x00/',
                'idempotency_key' => 'required|uuid',
                'serials' => 'sometimes|array',
            ])->validate();
            $m = DB::table('inventory_movements')->where('id', $d['movement_id'])->lockForUpdate()->first();
            abort_unless($m, 404);
            app(InventoryAccess::class)->authorize($actor, 'correction_execute', $m->warehouse_id);
            if (! in_array($m->operation, ['replacement_issue', 'rental_issue'], true) || $m->reversal_id !== null || bccomp($m->quantity, '0', 8) >= 0) {
                InventoryActions::fail('إرجاع البديل أو الإيجار مخصص لحركات صرف بديل أو إيجار مرحّلة فقط.');
            }
            $doc = $m->document_id ? DB::table('inventory_documents')->find($m->document_id) : null;
            if (! $doc || $doc->kind !== 'issue' || $doc->status !== 'posted') {
                InventoryActions::fail('مستند صرف البديل أو الإيجار غير مرحّل.');
            }
            $quantity = app(InventoryLedger::class)->quantity($d['quantity']);
            $serials = $d['serials'] ?? [];
            sort($serials);
            $hash = hash('sha256', json_encode([$m->id, $quantity, $d['reason'], $serials], JSON_THROW_ON_ERROR));
            $old = DB::table('inventory_corrections')->where('idempotency_key', $d['idempotency_key'])->first();
            if ($old) {
                if ($old->payload_hash !== $hash) {
                    InventoryActions::fail('تعارض في مفتاح إرجاع البديل أو الإيجار.');
                }

                return (array) $old;
            }
            $returned = (string) DB::table('inventory_corrections')->where('movement_id', $m->id)->where('status', 'posted')->sum('quantity');
            $absolute = bcsub('0', $m->quantity, 8);
            if (bccomp(bcadd($returned, $quantity, 8), $absolute, 8) > 0) {
                InventoryActions::fail('كمية الإرجاع تتجاوز الكمية المتبقية لدى المستلم.');
            }
            if (! DB::table('inventory_warehouses')->where('id', $m->warehouse_id)->value('active')) {
                InventoryActions::fail('المستودع غير نشط.');
            }
            $returnOperation = $m->operation === 'replacement_issue' ? 'replacement_return' : 'rental_return';
            $key = 'loan-return:'.$d['idempotency_key'];
            $movementId = app(ValuedCorrections::class)->post($actor, $m, $quantity, $key, $serials, $returnOperation);
            $id = DB::table('inventory_corrections')->insertGetId([
                'movement_id' => $m->id,
                'correcting_movement_id' => $movementId,
                'quantity' => $quantity,
                'reason' => $d['reason'],
                'idempotency_key' => $d['idempotency_key'],
                'serials' => json_encode($serials, JSON_THROW_ON_ERROR),
                'payload_hash' => $hash,
                'status' => 'posted',
                'actor_id' => $actor,
                'occurred_at' => now(),
            ]);
            $out = (array) DB::table('inventory_corrections')->find($id);
            event(new InventoryChanged($actor, 'inventory_correction', $id, $returnOperation, null, $out));

            return $out;
        });
    }
}
