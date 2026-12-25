<?php

namespace App\Modules\WorkshopRepairs\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class TemporaryOutQuery
{
    public const KIND_LABELS = [
        'replacement' => 'بديل لمعدة تالفة',
        'rental' => 'إيجار معدة',
    ];

    public const STATUS_LABELS = [
        'out' => 'خارج مع العميل',
        'returned' => 'رجع للمخزون',
        'sold' => 'اتباع للعميل',
    ];

    public const CONDITION_LABELS = [
        'good' => 'سليم',
        'used' => 'مستعمل',
        'damaged' => 'تالف',
    ];

    public function list(int $actor, array $filters = [])
    {
        $branches = array_column(app(WorkshopAccess::class)->branches($actor), 'id');
        if ($branches === []) {
            return DB::table('workshop_temporary_outs')->whereRaw('FALSE')->orderByDesc('id');
        }

        $q = DB::table('workshop_temporary_outs')->whereIn('branch_id', $branches);

        if (! empty($filters['branch_id'])) {
            $branchId = (int) $filters['branch_id'];
            if (in_array($branchId, $branches, true)) {
                $q->where('branch_id', $branchId);
            }
        }
        if (! empty($filters['kind']) && isset(self::KIND_LABELS[$filters['kind']])) {
            $q->where('kind', $filters['kind']);
        }
        if (! empty($filters['status']) && isset(self::STATUS_LABELS[$filters['status']])) {
            $q->where('status', $filters['status']);
        }
        if (! empty($filters['overdue_only'])) {
            $today = now('Africa/Cairo')->toDateString();
            $q->where('status', 'out')->where('expected_return_on', '<', $today);
        }
        if (! empty($filters['search'])) {
            $term = '%'.trim((string) $filters['search']).'%';
            $q->where(fn ($sub) => $sub
                ->where('number', 'ilike', $term)
                ->orWhere('customer_name', 'ilike', $term)
                ->orWhere('product_name', 'ilike', $term)
                ->orWhere('product_sku', 'ilike', $term)
                ->orWhere('serial_number', 'ilike', $term)
                ->orWhere('breaking_capacity', 'ilike', $term));
        }

        return $q->orderByDesc('id');
    }

    public function enrich(object $row): object
    {
        $today = CarbonImmutable::now('Africa/Cairo')->startOfDay();
        $expected = CarbonImmutable::parse($row->expected_return_on, 'Africa/Cairo')->startOfDay();
        $isOverdue = $row->status === 'out' && $expected->lt($today);
        $overdueDays = $isOverdue ? (int) $expected->diffInDays($today) : 0;

        $rentalEstimate = null;
        if ($row->kind === 'rental' && $row->rental_unit_rate !== null) {
            $end = $row->returned_on
                ? CarbonImmutable::parse($row->returned_on, 'Africa/Cairo')->startOfDay()
                : $today;
            $start = CarbonImmutable::parse($row->issued_on, 'Africa/Cairo')->startOfDay();
            $actualDays = max(1, (int) $start->diffInDays($end) + 1);
            if ($row->rental_rate_mode === 'monthly') {
                $months = (string) ($row->rental_duration_value ?: max(1, (int) ceil($actualDays / 30)));
                $rentalEstimate = bcmul((string) $row->rental_unit_rate, $months, 2);
            } else {
                $days = (string) ($row->rental_duration_value ?: $actualDays);
                $rentalEstimate = bcmul((string) $row->rental_unit_rate, $days, 2);
            }
        }

        $row->is_overdue = $isOverdue;
        $row->overdue_days = $overdueDays;
        $row->rental_estimate = $rentalEstimate;

        return $row;
    }

    public function summary(int $actor): array
    {
        $branches = array_column(app(WorkshopAccess::class)->branches($actor), 'id');
        if ($branches === []) {
            return ['replacements_out' => 0, 'rentals_out' => 0, 'overdue' => 0, 'rental_revenue_estimate' => '0.00'];
        }
        $today = now('Africa/Cairo')->toDateString();
        $rows = DB::table('workshop_temporary_outs')->whereIn('branch_id', $branches)->get();

        $rentalEstimate = '0.00';
        $replacementsOut = 0;
        $rentalsOut = 0;
        $overdue = 0;
        foreach ($rows as $r) {
            $enriched = $this->enrich($r);
            if ($r->status === 'out' && $r->kind === 'replacement') {
                $replacementsOut++;
            }
            if ($r->status === 'out' && $r->kind === 'rental') {
                $rentalsOut++;
            }
            if ($enriched->is_overdue) {
                $overdue++;
            }
            if ($r->kind === 'rental' && $enriched->rental_estimate !== null) {
                $rentalEstimate = bcadd($rentalEstimate, $enriched->rental_estimate, 2);
            }
        }

        return [
            'replacements_out' => $replacementsOut,
            'rentals_out' => $rentalsOut,
            'overdue' => $overdue,
            'rental_revenue_estimate' => $rentalEstimate,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function forCustomer(int $actor, int $customerId): array
    {
        $branches = array_column(app(WorkshopAccess::class)->branches($actor), 'id');
        if ($branches === []) {
            return [];
        }

        return DB::table('workshop_temporary_outs')
            ->whereIn('branch_id', $branches)
            ->where('customer_id', $customerId)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($row) => (array) $this->enrich($row))
            ->all();
    }

    /** @return list<array<string,mixed>> */
    public function forJob(int $actor, int $jobId): array
    {
        $job = DB::table('workshop_jobs')->find($jobId);
        if (! $job) {
            return [];
        }
        app(WorkshopAccess::class)->authorize($actor, (int) $job->branch_id);

        return DB::table('workshop_temporary_outs')
            ->where('job_id', $jobId)
            ->orderByDesc('id')
            ->get()
            ->map(fn ($row) => (array) $this->enrich($row))
            ->all();
    }
}
