<div data-erp-archetype="report" class="space-y-5">
    <x-page.heading title="الحضور والانصراف" description="المتابعة اليومية، النطاق الجغرافي للفروع، الاستثناءات، وكشوف الوقت">
        <x-slot:actions>
            @if($tab === 'overview' && !empty($globalPermissions['export']))
                <flux:button icon="arrow-down-tray" :href="route('attendance.daily-export', ['date' => $overviewDate, 'branch_id' => $overviewBranch ?: null, 'status' => $overviewStatus, 'search' => $overviewSearch ?: null])">تصدير التقرير اليومي</flux:button>
            @endif
        </x-slot:actions>
    </x-page.heading>

    @if(session('status'))<flux:callout variant="success" role="status">{{ session('status') }}</flux:callout>@endif
    <x-ui.validation-summary />

    <div role="tablist" aria-label="أقسام الحضور والانصراف" class="erp-tabs flex flex-wrap gap-1 border-b border-slate-200 px-2">
        @foreach([
            'overview' => 'المتابعة اليومية والتقارير',
            'timesheet' => 'كشف الموظف والورديات',
            'geofencing' => 'النطاق الجغرافي وتعيين الفروع',
            'security' => 'الاستثناءات والأمان والأجهزة',
        ] as $key => $label)
            <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="setTab('{{ $key }}')" @class(['border-b-2 px-4 py-2 text-sm font-semibold', 'border-blue-600 text-blue-700' => $tab === $key, 'border-transparent text-slate-500 hover:text-slate-800' => $tab !== $key])>{{ $label }}</button>
        @endforeach
    </div>

    @if($tab === 'overview' && $overview)
        <div class="erp-kpi-summary grid grid-cols-2 gap-3 lg:grid-cols-6">
            <x-erp.stat-card label="الموظفون النشطون" :value="$overview['counts']['total_employees']" icon="users" tone="blue" />
            <x-erp.stat-card label="الحاضرون" :value="$overview['counts']['present']" icon="check-circle" tone="emerald" />
            <x-erp.stat-card label="المتأخرون" :value="$overview['counts']['late']" icon="clock" tone="orange" />
            <x-erp.stat-card label="الغائبون" :value="$overview['counts']['absent']" icon="x-circle" tone="red" />
            <x-erp.stat-card label="انصراف مفقود" :value="$overview['counts']['missing_checkout']" icon="exclamation-triangle" tone="orange" />
            <x-erp.stat-card label="محاولات مشبوهة معلقة" :value="$overview['counts']['pending_suspicious']" icon="shield-exclamation" tone="red" />
        </div>

        <x-ui.panel>
            <x-ui.filters id="attendance-overview-filters" target="overviewSearch,overviewBranch,overviewDate,overviewStatus" :reset="['overviewSearch' => '', 'overviewBranch' => '', 'overviewStatus' => 'all', 'overviewDate' => now('Africa/Cairo')->toDateString()]">
                <x-slot:search>
                    <flux:input type="search" label="البحث عن موظف" placeholder="اسم الموظف أو الكود..." wire:model.live.debounce.300ms="overviewSearch" icon="magnifying-glass" />
                </x-slot:search>
                <div class="grid gap-3 sm:grid-cols-3">
                    <flux:select label="الفرع" wire:model.live="overviewBranch">
                        <option value="">كل الفروع المتاحة</option>
                        @foreach($branches as $b)<option value="{{ $b['id'] }}">{{ $b['name'] }}</option>@endforeach
                    </flux:select>
                    <flux:input type="date" label="التاريخ (توقيت القاهرة)" wire:model.live="overviewDate" />
                    <flux:select label="الحالة" wire:model.live="overviewStatus">
                        <option value="all">كل الحالات</option>
                        <option value="present">حاضر</option>
                        <option value="late">متأخر</option>
                        <option value="absent">غائب</option>
                        <option value="missing_checkout">انصراف مفقود</option>
                        <option value="leave">إجازة</option>
                        <option value="not_started">لم تبدأ الوردية / غير مسجل</option>
                    </flux:select>
                </div>
            </x-ui.filters>

            <div class="mt-4" wire:loading.class="opacity-60">
                <x-ui.responsive-table label="سجل الحضور اليومي عبر الفروع">
                    <table class="w-full min-w-[820px] text-start text-sm">
                        <thead class="bg-slate-50 text-slate-500">
                            <tr>
                                <th class="p-3 text-start">الموظف</th>
                                <th class="p-3 text-start">الفرع الأساسي</th>
                                <th class="p-3 text-start">الوردية</th>
                                <th class="p-3 text-start">الحضور</th>
                                <th class="p-3 text-start">الانصراف</th>
                                <th class="p-3 text-start">موقع البصمة</th>
                                <th class="p-3 text-start">العمل والتأخير</th>
                                <th class="p-3 text-start">الحالة</th>
                                <th class="p-3 text-start">الكشف</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @php
                                $cairo = static fn (?string $iso): string => $iso ? \Carbon\CarbonImmutable::parse($iso)->setTimezone('Africa/Cairo')->format('H:i') : '—';
                                $badgeMap = [
                                    'present' => ['حاضر', 'bg-emerald-50 text-emerald-700'],
                                    'late' => ['متأخر', 'bg-amber-50 text-amber-700'],
                                    'absent' => ['غائب', 'bg-red-50 text-red-700'],
                                    'missing_checkout' => ['انصراف مفقود', 'bg-orange-50 text-orange-700'],
                                    'leave' => ['إجازة', 'bg-blue-50 text-blue-700'],
                                    'not_started' => ['غير مسجل', 'bg-slate-100 text-slate-600'],
                                ];
                            @endphp
                            @forelse($overview['rows'] as $row)
                                @php([$statusLabel, $statusTone] = $badgeMap[$row['status']] ?? ['—', 'bg-slate-100 text-slate-600'])
                                <tr wire:key="overview-emp-{{ $row['employee_id'] }}">
                                    <td class="p-3" data-label="الموظف">
                                        <div class="font-semibold">{{ $row['employee_name'] }}</div>
                                        <div class="text-xs text-slate-500"><bdi>{{ $row['employee_code'] }}</bdi> @if($row['job_title']) · {{ $row['job_title'] }}@endif</div>
                                    </td>
                                    <td class="p-3" data-label="الفرع">{{ $row['branch_name'] }}</td>
                                    <td class="p-3" data-label="الوردية">{{ $row['shift_name'] ?: '—' }}</td>
                                    <td class="p-3" data-label="الحضور"><bdi>{{ $cairo($row['check_in']) }}</bdi></td>
                                    <td class="p-3" data-label="الانصراف"><bdi>{{ $cairo($row['check_out']) }}</bdi></td>
                                    <td class="p-3" data-label="موقع البصمة">
                                        @if($row['check_in_branch'])
                                            <span>{{ $row['check_in_branch'] }}</span>
                                            @if($row['distance_meters'] !== null)<p class="text-xs text-slate-500">{{ number_format($row['distance_meters'], 1) }} م</p>@endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="p-3" data-label="العمل والتأخير">{{ $row['worked_minutes'] }} د عمل · {{ $row['late_minutes'] }} د تأخير</td>
                                    <td class="p-3" data-label="الحالة">
                                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $statusTone }}">{{ $statusLabel }}</span>
                                        @if($row['suspicious'])<span class="mt-1 inline-block rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700">مؤشر أمني</span>@endif
                                    </td>
                                    <td class="p-3" data-label="الكشف">
                                        <flux:button size="sm" variant="ghost" wire:click="inspectEmployee({{ $row['employee_id'] }}, {{ $row['branch_id'] }})">فتح الكشف</flux:button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="p-6"><x-ui.empty-state title="لا توجد سجلات مطابقة" description="عدّل الفلاتر أو اختر تاريخًا آخر." /></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </x-ui.responsive-table>
            </div>
        </x-ui.panel>
    @endif

    @if($tab === 'timesheet')
        <x-ui.panel><div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <flux:select label="الفرع" wire:model.live="branch"><option value="">اختر الفرع</option>@foreach($branches as $b)<option value="{{ $b['id'] }}">{{ $b['name'] }}</option>@endforeach</flux:select>

            <div class="space-y-1"><flux:select label="الموظف" :disabled="!$branch" wire:model.live="employee" search-model="employeeSearch"><option value="">اختر الموظف</option>@foreach($employees as $e)<option value="{{ $e['id'] }}">{{ $e['code'] }} · {{ $e['name'] }}{{ $e['active']?'':' · غير نشط' }}</option>@endforeach</flux:select>@unless($branch)<p class="text-xs text-slate-500">اختر الفرع أولًا</p>@endunless</div>
            <flux:input type="month" label="شهر بداية الوردية" wire:model.live="month" />
        </div><p class="mt-3 text-xs text-slate-500">تُعرض الأوقات بتوقيت القاهرة. تتبع الوردية الليلية شهر تاريخ بدايتها.</p></x-ui.panel>

        @if($sheet)
        <x-ui.panel><div class="mb-4 flex flex-wrap items-center justify-between gap-3"><div><flux:heading size="lg">{{ $sheet['employee_name'] }} · {{ $sheet['month'] }}</flux:heading><flux:text>{{ $sheet['locked']?'كشف مقفل ومحفوظ':'كشف قيد المراجعة' }}</flux:text></div>
            @if($sheet['locked'] && $permissions['export'])<flux:button :href="route('attendance.export',['employee'=>$employee,'month'=>$month])" icon="arrow-down-tray">تصدير الكشف</flux:button>@endif
        </div>
        <div class="mb-4 flex flex-wrap gap-4 text-sm"><span>وقت العمل: <bdi>{{ $sheet['totals']['worked_minutes'] }}</bdi> دقيقة</span><span>التأخير: <bdi>{{ $sheet['totals']['late_minutes'] }}</bdi> دقيقة</span><span>الإضافي المعتمد: <bdi>{{ $sheet['totals']['approved_overtime_minutes'] }}</bdi> دقيقة</span></div>
        <div wire:loading.class="opacity-60"><x-ui.responsive-table label="وقائع الشهر"><table class="w-full text-start text-sm"><thead><tr><th class="p-3 text-start">تاريخ الوردية</th><th class="p-3 text-start">الحضور</th><th class="p-3 text-start">الانصراف</th><th class="p-3 text-start">الوقت والراحة</th><th class="p-3 text-start">الاستثناءات</th></tr></thead><tbody>
        @forelse($sheet['days'] as $day)<tr class="border-t" wire:key="attendance-day-{{ $day['schedule_id'] }}"><td class="p-3" data-label="تاريخ الوردية"><bdi>{{ $day['work_date'] }}</bdi></td><td class="p-3" data-label="الحضور"><bdi>{{ $day['check_in'] ? \Carbon\CarbonImmutable::parse($day['check_in'])->setTimezone('Africa/Cairo')->format('m-d H:i') : '—' }}</bdi></td><td class="p-3" data-label="الانصراف"><bdi>{{ $day['check_out'] ? \Carbon\CarbonImmutable::parse($day['check_out'])->setTimezone('Africa/Cairo')->format('m-d H:i') : '—' }}</bdi></td><td class="p-3" data-label="الوقت والراحة">{{ $day['worked_minutes'] }} دقيقة عمل · {{ $day['break_minutes'] }} راحة</td><td class="p-3" data-label="الاستثناءات">@if($day['leave'])إجازة معتمدة @elseif($day['absent'])غياب @elseif($day['missing_punch'])واقعة ناقصة @else{{ $day['late_minutes'] }} تأخير · {{ $day['early_minutes'] }} انصراف مبكر@endif</td></tr>
        @empty<tr><td colspan="5" class="p-6"><x-ui.empty-state title="لا توجد ورديات لهذا الشهر" description="اختر شهراً آخر أو أضف جدولة بصلاحية مناسبة." /></td></tr>@endforelse
        </tbody></table></x-ui.responsive-table></div>
        @if(!$sheet['locked'] && $permissions['timesheet_lock'])<form wire:submit="lockSheet" class="mt-5 flex flex-wrap items-end gap-3"><flux:input label="سبب إقفال الشهر" wire:model="lockReason" required /><flux:button type="submit" variant="primary" wire:confirm="سيُحفظ الكشف دون السماح بتعديل وقائع شهره. هل تريد الإقفال؟">إقفال الشهر</flux:button></form>@endif
        </x-ui.panel>
        @else<x-ui.panel><x-ui.empty-state title="اختر الموظف وشهر الحضور" description="تعرض النتائج ضمن صلاحيات الفرع المتاحة لك." /></x-ui.panel>@endif

        @if($permissions['shift_manage'])<x-ui.panel><flux:heading size="lg">الورديات</flux:heading><div class="my-3 flex flex-wrap gap-2">@foreach($shifts as $s)<flux:button size="sm" wire:click="editShift({{ $s->id }})">{{ $s->name }} · {{ substr($s->start_time,0,5) }}–{{ substr($s->end_time,0,5) }}</flux:button>@endforeach</div>
            <form wire:submit="saveShift" class="space-y-3"><div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><x-erp.code-input prefix="SH" label="كود الوردية" wire:model="shift.code" :disabled="(bool)$shiftId" required maxlength="50" /><flux:input label="اسم الوردية" wire:model="shift.name" required minlength="2" maxlength="200"/><flux:input type="time" label="البداية" wire:model="shift.start_time" required /><flux:input type="time" label="النهاية" wire:model="shift.end_time" required /><flux:input type="number" min="0" label="الراحة المخططة بالدقائق" wire:model="shift.break_minutes" required max="1439"/><flux:input type="number" min="0" label="السماح بالتأخير بالدقائق" wire:model="shift.grace_minutes" required max="1439"/></div><flux:button type="submit" variant="primary">{{ $shiftId?'حفظ تعديل الوردية':'إضافة الوردية' }}</flux:button></form>
        </x-ui.panel>@endif

        @if($employee && $permissions['schedule_manage'])<x-ui.panel><form wire:submit="saveSchedule" class="space-y-3"><flux:heading size="lg">جدولة الموظف</flux:heading><div class="grid gap-3 sm:grid-cols-2"><flux:select label="الوردية" wire:model="schedule.shift_id" required><option value="">اختر الوردية</option>@foreach($shifts as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</flux:select><flux:input type="date" label="تاريخ بداية الوردية" wire:model="schedule.date" required /></div><flux:button type="submit" variant="primary">حفظ الجدولة</flux:button></form></x-ui.panel>@endif

        @if($employee && $permissions['punch_manage'])<x-ui.panel><form wire:submit="recordPunch" class="space-y-3"><flux:heading size="lg">تسجيل واقعة حضور</flux:heading><div class="grid gap-3 sm:grid-cols-2"><flux:input type="datetime-local" label="الوقت الفعلي بتوقيت القاهرة" wire:model="punch.time" required /><flux:select label="نوع الواقعة" wire:model="punch.kind" required><option value="">اختر النوع</option>@foreach(['in'=>'حضور','out'=>'انصراف','break_start'=>'بداية راحة','break_end'=>'نهاية راحة'] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</flux:select></div><flux:button type="submit" variant="primary">تسجيل الواقعة</flux:button></form>
            <form wire:submit="import" class="mt-6 space-y-3 border-t pt-4"><flux:heading>استيراد ملف الحضور</flux:heading><flux:text>قالب CSV: employee_id,occurred_at,kind,source_key. الوقت بصيغة ISO مع المنطقة الزمنية، ومفتاح UUID ثابت لكل واقعة؛ حد الملف ١٠٠٠ واقعة.</flux:text><flux:input type="file" label="ملف وقائع الحضور" wire:model="file" accept=".csv,text/csv" required /><flux:button type="submit" wire:loading.attr="disabled">استيراد الملف</flux:button></form>
        </x-ui.panel>@endif

        @if($sheet && !$sheet['locked'] && $permissions['adjustment_request'])<x-ui.panel><form wire:submit="requestAdjustment" class="space-y-3"><flux:heading size="lg">طلب مراجعة استثناء</flux:heading><div class="grid gap-3 sm:grid-cols-2"><flux:select label="الوردية" wire:model="adjustment.schedule_id" required><option value="">اختر اليوم</option>@foreach($sheet['days'] as $day)<option value="{{ $day['schedule_id'] }}">{{ $day['work_date'] }}</option>@endforeach</flux:select><flux:select label="نوع الطلب" wire:model.live="adjustment.kind" required><option value="">اختر النوع</option><option value="correction">تصحيح حضور</option><option value="leave">إجازة</option><option value="overtime">وقت إضافي</option></flux:select>
        @if($adjustment['kind']==='correction')<flux:input type="datetime-local" label="وقت الحضور الصحيح" wire:model="adjustment.check_in" required /><flux:input type="datetime-local" label="وقت الانصراف الصحيح" wire:model="adjustment.check_out" required /><flux:input type="number" min="0" label="الراحة الفعلية بالدقائق" wire:model="adjustment.break_minutes" required />@elseif($adjustment['kind']==='overtime')<flux:input type="number" min="1" label="الدقائق الإضافية المطلوب اعتمادها" wire:model="adjustment.minutes" required />@endif
        </div><flux:textarea label="السبب والمرجع" wire:model="adjustment.reason" required /><flux:button type="submit" variant="primary">إرسال للمراجعة</flux:button></form></x-ui.panel>@endif

        @php($canSelfApproveAttendance = app(\App\Modules\Organization\Application\Contracts\OrganizationApi::class)->allowsSelfApproval(auth()->id(), 'operations_other'))
        @if($requests->isNotEmpty())<x-ui.panel><flux:heading size="lg">سجل طلبات المراجعة</flux:heading>@if($permissions['adjustment_approve'])<flux:input class="my-3" label="سبب قرار المراجعة" wire:model="reviewReason" />@endif
            @foreach($requests as $r)<div wire:key="attendance-adjustment-{{ $r->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b py-3"><div><strong>{{ ['correction'=>'تصحيح حضور','leave'=>'إجازة','overtime'=>'وقت إضافي'][$r->kind] ?? $r->kind }}</strong><p class="text-sm text-slate-600">{{ json_decode((string) ($r->data ?? '{}'), true)['reason'] ?? '' }}</p><p class="text-xs text-slate-500">{{ ['pending'=>'قيد المراجعة','approved'=>'معتمد','rejected'=>'مرفوض'][$r->status] ?? $r->status }}</p></div>@if($r->status==='pending' && ($r->created_by!==auth()->id() || $canSelfApproveAttendance) && $permissions['adjustment_approve'])<div class="flex gap-2"><flux:button size="sm" variant="primary" wire:click="decide({{ $r->id }},{{ $r->version }},true)">{{ $r->created_by===auth()->id() ? 'اعتماد (ذاتي موثّق)' : 'اعتماد' }}</flux:button><flux:button size="sm" wire:click="decide({{ $r->id }},{{ $r->version }},false)">رفض</flux:button></div>@endif</div>@endforeach
        </x-ui.panel>@endif
    @endif

    @if($tab === 'geofencing')
        <x-ui.panel>
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <flux:heading size="lg">إعدادات النطاق الجغرافي للفروع (GPS Geofencing)</flux:heading>
                    <p class="mt-0.5 text-xs text-slate-500">اختر فرعًا لفتح محرر الخريطة التفاعلي وسحب الدبوس وضبط نصف قطر النطاق الجغرافي أو إدخال الإحداثيات يدويًا.</p>
                </div>
                @if(\Illuminate\Support\Facades\Route::has('organization.branches'))
                    <flux:button size="sm" icon="building-office-2" :href="route('organization.branches')" wire:navigate>إدارة الفروع: إضافة / تعديل / تفعيل</flux:button>
                @endif
            </div>

            @if(!empty($geofenceForm['branch_id']) && in_array((int)$geofenceForm['branch_id'], $globalPermissions['geofence_manage'], true))
                @php($editingBranchRow = $geofenceRows->firstWhere('branch_id', (int)$geofenceForm['branch_id']))
                <form id="geofence-editor-panel" wire:key="geofence-editor-{{ $geofenceForm['branch_id'] }}" wire:submit="saveGeofence" class="mb-6 space-y-5 rounded-xl border-2 border-blue-200 bg-blue-50/30 p-4 sm:p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <flux:heading>تحرير موقع الـ GPS والنطاق الجغرافي: {{ $editingBranchRow['branch_name'] ?? ('الفرع #'.$geofenceForm['branch_id']) }}</flux:heading>
                            <p class="mt-0.5 text-xs text-slate-600">اسحب الدبوس أو اضغط على الخريطة أو ابحث عن العنوان لتحديث الإحداثيات بدقة</p>
                        </div>
                        <flux:button type="button" size="sm" wire:click="closeGeofenceEditor">إغلاق المحرر</flux:button>
                    </div>

                    <div
                        wire:ignore
                        data-erp-geofence-map
                        data-initial-lat="{{ $geofenceForm['latitude'] !== '' ? $geofenceForm['latitude'] : '30.0444200' }}"
                        data-initial-lng="{{ $geofenceForm['longitude'] !== '' ? $geofenceForm['longitude'] : '31.2357100' }}"
                        data-initial-radius="{{ $geofenceForm['radius_meters'] !== '' ? $geofenceForm['radius_meters'] : '150' }}"
                        class="erp-geofence-map space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-4"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <div class="min-w-[240px] flex-1">
                                <input
                                    id="geofence-address-search"
                                    type="search"
                                    placeholder="ابحث عن عنوان أو حي أو معلم (مثال: مدينة نصر، القاهرة)..."
                                    class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 placeholder:text-slate-400 focus:border-blue-500 focus:outline-none"
                                />
                            </div>
                            <button id="geofence-address-search-btn" type="button" class="rounded-lg bg-slate-800 px-3.5 py-2 text-xs font-semibold text-white hover:bg-slate-900">بحث عن عنوان</button>
                            <button data-use-my-location type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-100">موقعي الحالي</button>
                            <button data-fit-geofence type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-100">توسيط النطاق</button>
                        </div>

                        <p data-search-status class="text-xs text-slate-600"></p>
                        <div data-search-results class="space-y-1.5"></div>

                        <div data-map-tile-warning class="hidden rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            تعذر تحميل خريطة الشوارع؛ لا يزال بإمكانك تحريك الدبوس أو إدخال الإحداثيات يدويًا أدناه.
                        </div>

                        <div data-map-canvas class="h-[380px] w-full overflow-hidden rounded-lg border border-slate-300"></div>

                        <div class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-xs">
                            <div class="flex min-w-[240px] flex-1 items-center gap-3">
                                <label for="geofence-radius-slider" class="whitespace-nowrap font-semibold text-slate-700">نصف القطر المرئي:</label>
                                <input id="geofence-radius-slider" type="range" min="10" max="2000" step="10" value="{{ $geofenceForm['radius_meters'] ?: 150 }}" class="w-full accent-blue-600" />
                                <span data-radius-badge class="whitespace-nowrap rounded-full bg-blue-50 px-2.5 py-0.5 font-semibold text-blue-700">{{ $geofenceForm['radius_meters'] ?: 150 }} م</span>
                            </div>
                            <div class="text-slate-500">
                                الإحداثيات النشطة: <bdi data-coords-preview class="font-mono font-semibold text-slate-800">{{ $geofenceForm['latitude'] ?: '30.0444200' }}, {{ $geofenceForm['longitude'] ?: '31.2357100' }}</bdi>
                            </div>
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <flux:input id="geofence-location-name-input" label="اسم الموقع (اختياري)" wire:model="geofenceForm.location_name" maxlength="200" />
                        <flux:input id="geofence-lat-input" type="number" step="0.0000001" label="خط العرض (Latitude)" wire:model="geofenceForm.latitude" required />
                        <flux:input id="geofence-lng-input" type="number" step="0.0000001" label="خط الطول (Longitude)" wire:model="geofenceForm.longitude" required />
                        <flux:input id="geofence-radius-input" type="number" min="10" max="10000" label="نصف القطر المسموح (متر)" wire:model="geofenceForm.radius_meters" required />
                        <flux:input type="number" step="0.1" min="1" max="500" label="أقصى خطأ مقبول للـ GPS (متر)" wire:model="geofenceForm.max_accuracy_meters" required />
                        <flux:select label="الوردية الافتراضية للحضور الذاتي" wire:model="geofenceForm.default_shift_id">
                            <option value="">بدون وردية افتراضية</option>
                            @foreach($geofenceShifts as $s)<option value="{{ $s->id }}">{{ $s->name }} ({{ substr($s->start_time,0,5) }}–{{ substr($s->end_time,0,5) }})</option>@endforeach
                        </flux:select>
                    </div>
                    <div class="flex flex-wrap gap-5">
                        <flux:checkbox label="رفض المواقع الوهمية (Mock Location)" wire:model="geofenceForm.block_mock_location" />
                        <flux:checkbox label="رفض الأجهزة المخترقة (Root/Jailbreak)" wire:model="geofenceForm.block_compromised_device" />
                        <flux:checkbox label="النطاق نشط" wire:model="geofenceForm.active" />
                    </div>
                    <div class="flex gap-2">
                        <flux:button type="submit" variant="primary">حفظ النطاق الجغرافي</flux:button>
                        <flux:button type="button" wire:click="closeGeofenceEditor">إغلاق</flux:button>
                    </div>
                </form>
            @endif

            <x-ui.responsive-table label="نطاقات الفروع الجغرافية">
                <table class="w-full min-w-[760px] text-start text-sm">
                    <thead class="bg-slate-50 text-slate-500">
                        <tr>
                            <th class="p-3 text-start">الفرع</th>
                            <th class="p-3 text-start">الموقع المسمى</th>
                            <th class="p-3 text-start">الإحداثيات</th>
                            <th class="p-3 text-start">نصف القطر / الدقة</th>
                            <th class="p-3 text-start">الوردية الافتراضية</th>
                            <th class="p-3 text-start">الحالة</th>
                            <th class="p-3 text-start">إجراء</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($geofenceRows as $item)
                            @php($f = $item['geofence'])
                            @php($isSelected = (int)($geofenceForm['branch_id'] ?? 0) === $item['branch_id'])
                            <tr wire:key="fence-row-{{ $item['branch_id'] }}" @class(['bg-blue-50/70' => $isSelected])>
                                <td class="p-3" data-label="الفرع">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-semibold">{{ $item['branch_name'] }}</span>
                                        <span class="rounded px-1.5 py-0.5 text-[11px] {{ $item['branch_active'] ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">{{ $item['branch_active'] ? 'فرع نشط' : 'فرع معطّل' }}</span>
                                        @if($isSelected)<span class="rounded bg-blue-100 px-1.5 py-0.5 text-[11px] font-semibold text-blue-700">مفتوح الآن</span>@endif
                                    </div>
                                    <div class="text-xs text-slate-500"><bdi>{{ $item['branch_code'] }}</bdi></div>
                                </td>
                                <td class="p-3" data-label="الموقع">{{ $f?->location_name ?: '—' }}</td>
                                <td class="p-3" data-label="الإحداثيات">@if($f)<bdi>{{ $f->latitude }}, {{ $f->longitude }}</bdi>@else غير مهيأ @endif</td>
                                <td class="p-3" data-label="نصف القطر">@if($f){{ $f->radius_meters }} م · دقة ≤ {{ $f->max_accuracy_meters }} م @else — @endif</td>
                                <td class="p-3" data-label="الوردية الافتراضية">{{ $item['default_shift_name'] ?: '—' }}</td>
                                <td class="p-3" data-label="الحالة">
                                    @if($f)<x-erp.status-badge :active="$f->active" />@else<span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">غير مفعّل</span>@endif
                                </td>
                                <td class="p-3" data-label="إجراء">
                                    @if(in_array($item['branch_id'], $globalPermissions['geofence_manage'], true))
                                        @if($isSelected)
                                            <flux:button size="sm" variant="primary" wire:click="editGeofence({{ $item['branch_id'] }})">{{ $f ? 'تعديل النطاق والخريطة' : 'تهيئة النطاق والخريطة' }}</flux:button>
                                        @else
                                            <flux:button size="sm" wire:click="editGeofence({{ $item['branch_id'] }})">{{ $f ? 'تعديل النطاق والخريطة' : 'تهيئة النطاق والخريطة' }}</flux:button>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-ui.responsive-table>
        </x-ui.panel>

        <x-ui.panel>
            <flux:heading size="lg" class="mb-3">إسناد الفروع الإضافية للموظفين</flux:heading>
            @if($globalPermissions['branch_assign'] !== [])
                <form wire:submit="saveBranchAssignment" class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <flux:select label="الموظف" wire:model="assignForm.employee_id" required>
                        <option value="">اختر الموظف</option>
                        @foreach($assignableEmployees as $emp)<option value="{{ $emp['id'] }}">{{ $emp['code'] }} · {{ $emp['name'] }}</option>@endforeach
                    </flux:select>
                    <flux:select label="الفرع المصرح به" wire:model="assignForm.branch_id" required>
                        <option value="">اختر الفرع</option>
                        @foreach($branches as $b)
                            @if(in_array($b['id'], $globalPermissions['branch_assign'], true))
                                <option value="{{ $b['id'] }}">{{ $b['name'] }}</option>
                            @endif
                        @endforeach
                    </flux:select>
                    <flux:input label="ملاحظة (اختياري)" wire:model="assignForm.notes" maxlength="500" />
                    <div class="flex items-end gap-3">
                        <flux:checkbox label="نشط" wire:model="assignForm.active" />
                        <flux:button type="submit" variant="primary">حفظ الإسناد</flux:button>
                    </div>
                </form>
            @endif

            <x-ui.responsive-table label="تعيينات الفروع للموظفين">
                <table class="w-full min-w-[680px] text-start text-sm">
                    <thead class="bg-slate-50 text-slate-500">
                        <tr>
                            <th class="p-3 text-start">الموظف</th>
                            <th class="p-3 text-start">الفرع الأساسي</th>
                            <th class="p-3 text-start">الفرع المصرح به</th>
                            <th class="p-3 text-start">ملاحظات</th>
                            <th class="p-3 text-start">الحالة</th>
                            <th class="p-3 text-start">إجراء</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($branchAssignments as $a)
                            <tr wire:key="assign-{{ $a['id'] }}">
                                <td class="p-3" data-label="الموظف">{{ $a['employee_name'] }} <span class="text-xs text-slate-500"><bdi>{{ $a['employee_code'] }}</bdi></span></td>
                                <td class="p-3" data-label="الفرع الأساسي">{{ $a['primary_branch_name'] }}</td>
                                <td class="p-3" data-label="الفرع المصرح">{{ $a['branch_name'] }}</td>
                                <td class="p-3" data-label="ملاحظات">{{ $a['notes'] ?: '—' }}</td>
                                <td class="p-3" data-label="الحالة"><x-erp.status-badge :active="$a['active']" /></td>
                                <td class="p-3" data-label="إجراء">
                                    @if(in_array($a['branch_id'], $globalPermissions['branch_assign'], true))
                                        <div class="flex flex-wrap gap-2">
                                            <flux:button size="sm" wire:click="toggleAssignment({{ $a['id'] }}, {{ $a['active'] ? 'false' : 'true' }})">{{ $a['active'] ? 'تعطيل' : 'تفعيل' }}</flux:button>
                                            <flux:button size="sm" variant="danger" wire:click="removeAssignment({{ $a['id'] }})">إزالة</flux:button>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-6"><x-ui.empty-state title="لا توجد تعيينات فروع إضافية" description="كل موظف مصرح له تلقائيًا بفرعه الأساسي ويمكن إضافة فروع إضافية هنا." /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </x-ui.responsive-table>
        </x-ui.panel>
    @endif

    @if($tab === 'security')
        @php($canSelfApproveAttendance = app(\App\Modules\Organization\Application\Contracts\OrganizationApi::class)->allowsSelfApproval(auth()->id(), 'operations_other'))

        <x-ui.panel>
            <flux:heading size="lg" class="mb-3">طلبات الاستثناء والتصحيح المعلقة ({{ $pendingAdjustments->count() }})</flux:heading>
            <div class="space-y-3">
                @forelse($pendingAdjustments as $adj)
                    <div wire:key="pending-adj-{{ $adj['id'] }}" class="rounded-lg border border-slate-200 p-4">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <div class="font-semibold">{{ $adj['employee_name'] }} (<bdi>{{ $adj['employee_code'] }}</bdi>) · {{ $adj['branch_name'] }}</div>
                                <div class="mt-1 text-xs text-slate-500">تاريخ الوردية: <bdi>{{ $adj['work_date'] }}</bdi> · النوع: {{ ['correction'=>'تصحيح حضور','leave'=>'إجازة','overtime'=>'وقت إضافي'][$adj['kind'] ?? ''] ?? ($adj['kind'] ?? '') }} · مقدم الطلب: {{ $actorNames[$adj['created_by']] ?? '#'.$adj['created_by'] }}</div>
                                <p class="mt-2 text-sm text-slate-700">{{ $adj['data']['reason'] ?? '' }}</p>
                                @if($adj['kind'] === 'correction')
                                    <p class="mt-1 text-xs text-slate-500">المقترح: دخول <bdi>{{ \Carbon\CarbonImmutable::parse($adj['data']['check_in'])->setTimezone('Africa/Cairo')->format('Y-m-d H:i') }}</bdi> — خروج <bdi>{{ \Carbon\CarbonImmutable::parse($adj['data']['check_out'])->setTimezone('Africa/Cairo')->format('Y-m-d H:i') }}</bdi> (راحة {{ $adj['data']['break_minutes'] }} د)</p>
                                @elseif($adj['kind'] === 'overtime')
                                    <p class="mt-1 text-xs text-slate-500">المدة المطلوبة: {{ $adj['data']['minutes'] }} دقيقة</p>
                                @endif
                            </div>
                            @if(($adj['created_by'] !== auth()->id() || $canSelfApproveAttendance) && in_array($adj['branch_id'], $globalPermissions['adjustment_approve'], true))
                                <div class="flex flex-wrap items-end gap-2">
                                    <flux:input label="سبب القرار" wire:model="pendingReviewReason.{{ $adj['id'] }}" placeholder="اكتب سبب الاعتماد أو الرفض..." />
                                    <flux:button size="sm" variant="primary" wire:click="decide({{ $adj['id'] }}, {{ $adj['version'] }}, true)">اعتماد</flux:button>
                                    <flux:button size="sm" wire:click="decide({{ $adj['id'] }}, {{ $adj['version'] }}, false)">رفض</flux:button>
                                </div>
                            @endif
                        </div>
                    </div>
                @empty
                    <x-ui.empty-state title="لا توجد طلبات استثناء معلقة" description="تم حسم جميع طلبات التصحيح والإجازات والأوفرتايم الحالية." />
                @endforelse
            </div>
        </x-ui.panel>

        <x-ui.panel>
            <flux:heading size="lg" class="mb-3">محاولات الحضور المشبوهة والمرفوضة</flux:heading>
            <div class="space-y-3">
                @forelse($suspiciousEvents as $ev)
                    <div wire:key="sec-ev-{{ $ev->id }}" class="rounded-lg border border-slate-200 p-4 text-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <span class="font-semibold">{{ $ev->event_type }}</span>
                                <span class="mx-1 rounded-full px-2 py-0.5 text-xs font-semibold {{ $ev->suspicious ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-800' }}">{{ $ev->error_code ?: $ev->status }}</span>
                                <span class="text-xs text-slate-500"><bdi>{{ \Carbon\CarbonImmutable::parse($ev->occurred_at)->setTimezone('Africa/Cairo')->format('Y-m-d H:i:s') }}</bdi></span>
                            </div>
                            @if($ev->distance_meters !== null)
                                <span class="text-xs text-slate-600">المسافة: {{ $ev->distance_meters }} م (الحد {{ $ev->allowed_radius_meters ?? '—' }} م) · الدقة: {{ $ev->accuracy_meters ?? '—' }} م</span>
                            @endif
                        </div>
                        @php($reasons = json_decode((string)$ev->suspicion_reasons, true) ?: [])
                        @if($reasons !== [])
                            <p class="mt-1 text-xs text-red-700">مؤشرات الأمان: {{ implode('، ', $reasons) }}</p>
                        @endif
                        @if($ev->review_id)
                            <p class="mt-2 rounded bg-slate-50 p-2 text-xs text-slate-700">تمت المراجعة ({{ $ev->resolution }}) بواسطة {{ $actorNames[$ev->reviewed_by] ?? '#'.$ev->reviewed_by }}: {{ $ev->review_notes }}</p>
                        @elseif(in_array((int)$ev->branch_id, $globalPermissions['security_review'], true))
                            <div class="mt-3 grid gap-2 sm:grid-cols-3">
                                <flux:select wire:model="eventReviewResolution.{{ $ev->id }}" label="القرار">
                                    <option value="acknowledged">اعتماد الملاحظة</option>
                                    <option value="escalated">تصعيد أمني</option>
                                    <option value="false_positive">إنذار غير مقصود</option>
                                </flux:select>
                                <flux:input wire:model="eventReviewNotes.{{ $ev->id }}" label="ملاحظة المراجعة" placeholder="سبب القرار (5 أحرف فأكثر)..." />
                                <div class="flex items-end"><flux:button size="sm" variant="primary" wire:click="reviewSuspiciousEvent({{ $ev->id }})">حفظ المراجعة</flux:button></div>
                            </div>
                        @endif
                    </div>
                @empty
                    <x-ui.empty-state title="لا توجد محاولات مشبوهة أو مرفوضة" description="سجل الأمان نظيف حاليًا ضمن الفروع المتاحة." />
                @endforelse
            </div>
        </x-ui.panel>

        <x-ui.panel>
            <flux:heading size="lg" class="mb-3">أجهزة الموظفين المسجلة</flux:heading>
            <x-ui.responsive-table label="الأجهزة المسجلة">
                <table class="w-full min-w-[760px] text-start text-sm">
                    <thead class="bg-slate-50 text-slate-500">
                        <tr>
                            <th class="p-3 text-start">الموظف</th>
                            <th class="p-3 text-start">الجهاز والمنصة</th>
                            <th class="p-3 text-start">التوثيق</th>
                            <th class="p-3 text-start">آخر ظهور</th>
                            <th class="p-3 text-start">الحالة</th>
                            <th class="p-3 text-start">إجراء</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($mobileDevices as $dev)
                            <tr wire:key="device-{{ $dev['id'] }}">
                                <td class="p-3" data-label="الموظف">{{ $dev['employee_name'] }} <span class="text-xs text-slate-500"><bdi>{{ $dev['employee_code'] }}</bdi></span></td>
                                <td class="p-3" data-label="الجهاز">{{ $dev['device_name'] }} · {{ strtoupper($dev['platform']) }} {{ $dev['os_version'] }}</td>
                                <td class="p-3" data-label="التوثيق">{{ $dev['attestation_provider'] }} ({{ $dev['attestation_status'] }}) @if(!$dev['is_trusted']) · <span class="text-red-700">غير موثوق</span>@endif</td>
                                <td class="p-3" data-label="آخر ظهور"><bdi>{{ \Carbon\CarbonImmutable::parse($dev['last_seen_at'])->setTimezone('Africa/Cairo')->format('Y-m-d H:i') }}</bdi></td>
                                <td class="p-3" data-label="الحالة"><x-erp.status-badge :active="$dev['status'] === 'active'" /></td>
                                <td class="p-3" data-label="إجراء">
                                    @if($dev['status'] === 'active' && in_array($dev['branch_id'], $globalPermissions['security_review'], true))
                                        <div class="flex items-center gap-2">
                                            <flux:input wire:model="deviceRevokeReason.{{ $dev['id'] }}" placeholder="سبب الإلغاء..." class="!w-40" />
                                            <flux:button size="sm" wire:click="revokeMobileDevice({{ $dev['id'] }})" wire:confirm="سيتم إلغاء اعتماد الجهاز وإيقاف جلساته فورًا. متابعة؟">إلغاء الجهاز</flux:button>
                                        </div>
                                    @elseif($dev['revoke_reason'])
                                        <span class="text-xs text-slate-500">{{ $dev['revoke_reason'] }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-6"><x-ui.empty-state title="لا توجد أجهزة مسجلة" description="تُسجل الأجهزة تلقائيًا عند تسجيل دخول الموظفين من تطبيق الهاتف." /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </x-ui.responsive-table>
        </x-ui.panel>
    @endif
</div>
