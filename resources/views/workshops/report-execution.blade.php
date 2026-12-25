<x-ui.panel>
    <flux:heading>الاستهلاك والعمل الفعلي والمقبوض والمسترد والبدائل</flux:heading>
    <div class="mt-3 overflow-x-auto"><table class="w-full text-start text-sm">
        <thead class="bg-blue-50"><tr>@foreach(['أمر الإصلاح','المدة الفعلية / المخططة (بالأيام)','البديل المؤقت','استهلاك القطع حسب الصنف','مرات استلام المعدة','التكلفة المدعومة','المقبوض','المسترد'] as $label)<th class="p-3 text-start">{{ $label }}</th>@endforeach</tr></thead>
        <tbody>@foreach($rows as $job)
            @php
                $actual = app(\App\Modules\WorkshopRepairs\Application\WorkshopReports::class)->execution(auth()->id(), $job->id);
                $jobLedger = $access->billingHandoff(auth()->id(), $job->branch_id) ? app(\App\Modules\WorkshopRepairs\Application\WorkshopFinance::class)->ledger(auth()->id(), $job->id) : ['available' => false, 'totals' => null];
                $jobCosts = $access->allows(auth()->id(),$job->branch_id,'cost_view') ? app(\App\Modules\WorkshopRepairs\Application\WorkshopFinance::class)->costs(auth()->id(),$job->id) : null;
                $jobReplacements = \Illuminate\Support\Facades\DB::table('workshop_temporary_outs')->where('job_id', $job->id)->where('kind', 'replacement')->get(['number', 'product_name', 'status']);
                $plannedDays = $job->estimated_days ?? ($job->estimated_minutes !== null && (int) $job->estimated_minutes > 0 ? round(((int) $job->estimated_minutes) / 1440, 2) : null);
            @endphp
            <tr class="border-b">
                <td class="p-3">{{ $job->number }}</td>
                <td class="p-3">{{ \App\Modules\WorkshopRepairs\Presentation\WorkshopDisplay::formatMinutes((int) $actual['minutes']) }} / {{ \App\Modules\WorkshopRepairs\Presentation\WorkshopDisplay::formatDays($plannedDays) }}</td>
                <td class="p-3 text-xs">@forelse($jobReplacements as $rep)<div><bdi>{{ $rep->number }}</bdi> · {{ $rep->product_name }} ({{ \App\Modules\WorkshopRepairs\Application\TemporaryOutQuery::STATUS_LABELS[$rep->status] ?? $rep->status }})</div>@empty — @endforelse</td>
                <td class="p-3">{{ $actual['parts'] ?: 'لا يوجد استهلاك مسجل' }}</td>
                <td class="p-3">{{ $actual['repeat_intakes'] ?? 'هوية غير محددة' }}</td>
                <td class="p-3">@if($jobCosts){{ $jobCosts['supported_total'] }} EGP @if(!$jobCosts['complete'])<span class="block text-xs text-amber-800">(غير مكتملة — بلا معدل فني)</span>@endif @else غير مصرح @endif</td>
                <td class="p-3 tabular-nums">@if($jobLedger['available']){{ $jobLedger['totals']['total_collected'] }} EGP @else — @endif</td>
                <td class="p-3 tabular-nums">@if($jobLedger['available']){{ $jobLedger['totals']['total_refunded'] }} EGP @else — @endif</td>
            </tr>
        @endforeach</tbody>
    </table></div>
</x-ui.panel>

@php
    $rentalQuery = app(\App\Modules\WorkshopRepairs\Application\TemporaryOutQuery::class);
    $rentalSummary = $rentalQuery->summary(auth()->id());
    $rentalRows = $rentalQuery->list(auth()->id(), ['kind' => 'rental'])->limit(50)->get()->map(fn ($r) => $rentalQuery->enrich($r));
@endphp
<x-ui.panel class="mt-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <flux:heading>تقرير إيرادات الإيجار التشغيلي (منفصل عن المبيعات)</flux:heading>
            <p class="text-xs text-slate-500">لا تُرحّل هذه الأرقام على حساب المبيعات (4101). الترحيل المالي ينتظر قرار المحاسب بشأن حساب إيراد الإيجار وضريبته.</p>
        </div>
        <span class="orders-badge" data-tone="info">إجمالي الإيجار التقديري: {{ $rentalSummary['rental_revenue_estimate'] }} ج.م</span>
    </div>
    <div class="mt-3 overflow-x-auto"><table class="w-full text-start text-sm">
        <thead class="bg-emerald-50"><tr><th class="p-3 text-start">الرقم</th><th class="p-3 text-start">العميل</th><th class="p-3 text-start">المعدة</th><th class="p-3 text-start">الخروج</th><th class="p-3 text-start">الرجوع المتوقع</th><th class="p-3 text-start">الحالة</th><th class="p-3 text-start">القيمة التقديرية</th></tr></thead>
        <tbody>@forelse($rentalRows as $rr)<tr class="border-b"><td class="p-3"><bdi>{{ $rr->number }}</bdi></td><td class="p-3">{{ $rr->customer_name }}</td><td class="p-3">{{ $rr->product_name }}@if($rr->breaking_capacity) ({{ $rr->breaking_capacity }})@endif</td><td class="p-3">{{ $rr->issued_on }}</td><td class="p-3">{{ $rr->expected_return_on }}</td><td class="p-3">{{ \App\Modules\WorkshopRepairs\Application\TemporaryOutQuery::STATUS_LABELS[$rr->status] ?? $rr->status }}</td><td class="p-3 tabular-nums font-semibold">{{ $rr->rental_estimate ?? '0.00' }} ج.م</td></tr>@empty<tr><td colspan="7" class="p-4 text-center text-sm text-slate-500">لا توجد حركات إيجار معدات مسجلة بعد.</td></tr>@endforelse</tbody>
    </table></div>
</x-ui.panel>
