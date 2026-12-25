<x-ui.panel>
    <div class="workshop-section-heading"><div><h2>الفحص والتشخيص</h2><p>التشخيص وخطة الاختبار يسجلهما الفني المعين على الورشة.</p></div></div>
    <dl class="grid gap-5 md:grid-cols-2"><div><dt>العطل المبلغ عند الاستلام</dt><dd>{{ $intake->reported_fault }}</dd></div><div><dt>الحالة عند الوصول</dt><dd>{{ $intake->arrival_condition }}</dd></div><div><dt>التشخيص المسجل</dt><dd>{{ $w->diagnosis ?: 'لم يسجل تشخيص بعد.' }}</dd></div><div><dt>الأعمال المطلوبة</dt><dd>{{ $w->planned_work ?: 'لم تسجل خطة إصلاح بعد.' }}</dd></div><div><dt>المدة المقدرة (بالأيام)</dt><dd>{{ \App\Modules\WorkshopRepairs\Presentation\WorkshopDisplay::formatDays($w->estimated_days ?? ($w->estimated_minutes !== null && (int) $w->estimated_minutes > 0 ? round(((int) $w->estimated_minutes) / 1440, 2) : null)) }}</dd></div></dl>
    <div class="mt-5 border-t pt-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="text-sm font-semibold text-slate-800">البدائل المؤقتة المرتبطة بأمر الإصلاح</h3>
                <p class="text-xs text-slate-500">عهدة خارج المبيعات والمديونية — تُرجع للمخزون عند إغلاق الإصلاح.</p>
            </div>
            @if($access->allows(auth()->id(), $w->branch_id, 'custody') && $w->customer_id)
                <flux:button size="sm" icon="arrow-path" :href="route('workshops.temporary-outs', ['kind' => 'replacement', 'job' => $w->id])" wire:navigate>إصدار بديل مؤقت للعميل</flux:button>
            @endif
        </div>
        @if(!empty($jobTemporaryOuts))
            <div class="mt-3 space-y-2 text-sm">
                @foreach($jobTemporaryOuts as $to)
                    <div wire:key="job-to-{{ $to['id'] }}" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-2">
                        <span><strong><bdi>{{ $to['number'] }}</bdi></strong> · {{ $to['product_name'] }}@if($to['breaking_capacity']) ({{ $to['breaking_capacity'] }})@endif @if($to['serial_number']) · سيريال: <bdi>{{ $to['serial_number'] }}</bdi>@endif</span>
                        <span class="orders-badge" data-size="sm" data-tone="{{ $to['status'] === 'returned' ? 'success' : ($to['is_overdue'] ? 'danger' : 'warning') }}">{{ \App\Modules\WorkshopRepairs\Application\TemporaryOutQuery::STATUS_LABELS[$to['status']] ?? $to['status'] }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-ui.panel>
@if($access->allows(auth()->id(),$w->branch_id,'assign')&&!in_array($w->status,['verified','delivered','returned_unrepaired']))
<x-ui.panel><form wire:submit="assign" class="space-y-4">
    <div class="workshop-section-heading"><div><h2>إسناد الفني</h2><p>تظهر العضويات النشطة المؤهلة للتنفيذ في الورشة الحالية فقط. نقل المعدة لورشة أخرى له سجل عهدة مستقل.</p></div></div>
    <flux:select label="الفني المكلف" wire:model="technicianId"><option value="">اختر الفني</option>@foreach($technicians as $u)<option value="{{ $u['id'] }}">{{ $u['name'] }}</option>@endforeach</flux:select>
    @if(!$technicians)<p class="workshop-hint">لا يوجد فني نشط مؤهل في هذه الورشة. أضف عضوية الفني من إعداد الورش وراجع صلاحية التنفيذ ونطاق الفرع.</p><flux:button :href="route('workshops.settings')" wire:navigate>إعداد أعضاء الورشة</flux:button>@endif
    <flux:input label="سبب الإسناد" wire:model="assignReason" wire:key="workshop-assign-reason"/><flux:error name="assignReason" /><flux:button type="submit" variant="primary" wire:loading.attr="disabled">حفظ الإسناد</flux:button>
</form></x-ui.panel>
@endif
@if($w->status==='inspection'&&$w->technician_id===auth()->id()&&$access->allows(auth()->id(),$w->branch_id,'execute'))
<x-ui.panel><form wire:submit="diagnose" class="space-y-5">
    <h2 class="text-lg font-semibold">سجّل نتيجة الفحص</h2>
    <flux:input label="تصنيف العطل" wire:model="diagnosis.fault_classification"/>
    <div class="grid gap-4 md:grid-cols-2"><flux:textarea label="التشخيص" wire:model="diagnosis.diagnosis"/><flux:textarea label="خطة الإصلاح" wire:model="diagnosis.planned_work"/></div>
    <div class="grid gap-4 sm:grid-cols-2"><div><flux:input type="number" step="0.5" min="0.5" label="المدة المقدرة (بالأيام)" placeholder="مثال: 1 أو 2 أو 0.5" wire:model.live.debounce.300ms="diagnosis.estimated_days"/>@if(is_numeric($diagnosis['estimated_days'] ?? '') && (float) $diagnosis['estimated_days'] > 0)<p class="mt-1 text-xs text-slate-500">المعادل: {{ \App\Modules\WorkshopRepairs\Presentation\WorkshopDisplay::formatDays($diagnosis['estimated_days']) }}</p>@endif</div><flux:input type="datetime-local" label="الإنجاز المتوقع بالقاهرة" wire:model="diagnosis.estimated_completion"/></div>
    <div class="border-t pt-5"><h3 class="mb-3 font-semibold">خطة الاختبارات</h3><p class="mb-4 text-sm text-slate-500">حدد اختبارًا إلزاميًا على الأقل للتحقق الفني. أدخل الاختبارات المناسبة للمعدة.</p><div class="space-y-4">@foreach($diagnosis['required_tests'] as $n=>$t)<div class="grid items-end gap-3 sm:grid-cols-[1fr_auto]" wire:key="repair-test-plan-{{ $n }}"><flux:input :label="'اسم الاختبار '.($n+1)" wire:model="diagnosis.required_tests.{{ $n }}.name"/><flux:checkbox label="اختبار إلزامي" wire:model="diagnosis.required_tests.{{ $n }}.required"/></div>@endforeach</div></div>
    <div class="flex flex-wrap gap-3"><flux:button type="button" wire:click="addTest" icon="plus">إضافة اختبار</flux:button><flux:button type="submit" variant="primary" wire:loading.attr="disabled">حفظ التشخيص وخطة الفحص</flux:button></div>
</form></x-ui.panel>
@elseif($w->status==='inspection')
    <p class="workshop-hint">{{ $w->technician_id ? 'تسجيل التشخيص متاح للفني المعيّن فقط. الحساب الحالي يستطيع متابعة الحالة وفق صلاحياته.' : 'يلزم إسناد الفني أولًا حتى يتمكن من تسجيل التشخيص.' }}</p>
@endif
@include('workshops.custody-transfer')
