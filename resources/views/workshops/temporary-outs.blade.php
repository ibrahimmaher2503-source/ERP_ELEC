<div data-erp-archetype="list" class="space-y-5" dir="rtl">
    @use('App\Modules\WorkshopRepairs\Application\TemporaryOutQuery', 'TQ')

    <x-page.heading title="الخروج المؤقت (بديل / إيجار)" description="عهدة خارج المبيعات والمديونية لبدائل القواطع والمعدات المؤجرة مع تنبيهات التأخير." :breadcrumbs="['الورش والإصلاح', 'الخروج المؤقت']">
        <x-slot:actions>
            @if($canCustody)
                <flux:button variant="primary" icon="plus" wire:click="$set('createOpen', true)">تسجيل خروج مؤقت</flux:button>
            @endif
        </x-slot:actions>
    </x-page.heading>

    @if(session('status'))<flux:callout variant="success" role="status">{{ session('status') }}</flux:callout>@endif
    <flux:error name="operation" />

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-erp.stat-card label="بدائل بالخارج الآن" :value="$summary['replacements_out']" icon="arrow-path" tone="blue" />
        <x-erp.stat-card label="إيجارات بالخارج الآن" :value="$summary['rentals_out']" icon="clock" tone="emerald" />
        <x-erp.stat-card label="متأخرة عن موعد الرجوع" :value="$summary['overdue']" icon="exclamation-triangle" tone="orange" />
        <x-erp.stat-card label="إيراد إيجار تشغيلي (منفصل)" :value="$summary['rental_revenue_estimate'].' ج.م'" icon="banknotes" tone="blue" />
    </div>

    <flux:callout variant="warning" icon="information-circle">
        ملاحظة مالية: مسار البديل والعهدة تشغيلي بالكامل ولا يدخل في المبيعات أو مديونية العميل. ترحيل إيراد الإيجار وضريبته وتأمينه لا يُرحّل على حساب المبيعات (4101) — ينتظر قرار المحاسب بشأن حساب إيراد الإيجار ومعاملته الضريبية.
    </flux:callout>

    <x-ui.panel>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <flux:input wire:model.live.debounce.300ms="search" label="بحث" icon="magnifying-glass" placeholder="رقم TO / عميل / صنف / سيريال / kA" />
            <flux:select wire:model.live="kindFilter" label="النوع">
                <option value="">الكل</option>
                @foreach(TQ::KIND_LABELS as $k => $lbl)<option value="{{ $k }}">{{ $lbl }}</option>@endforeach
            </flux:select>
            <flux:select wire:model.live="statusFilter" label="الحالة">
                <option value="">الكل</option>
                @foreach(TQ::STATUS_LABELS as $k => $lbl)<option value="{{ $k }}">{{ $lbl }}</option>@endforeach
            </flux:select>
            <div class="flex items-end pb-2">
                <flux:checkbox wire:model.live="overdueOnly" label="المتأخرة فقط" />
            </div>
        </div>
    </x-ui.panel>

    <x-ui.panel class="!p-0 overflow-hidden">
        <x-ui.responsive-table label="سجل الخروج المؤقت">
            <table class="w-full min-w-[960px] text-start text-sm">
                <thead class="bg-slate-50 text-xs text-slate-600">
                    <tr>
                        <th class="p-3 text-start">الرقم</th>
                        <th class="p-3 text-start">النوع</th>
                        <th class="p-3 text-start">العميل</th>
                        <th class="p-3 text-start">الصنف والمواصفات</th>
                        <th class="p-3 text-start">الخروج / الرجوع المتوقع</th>
                        <th class="p-3 text-start">الحالة</th>
                        <th class="p-3 text-start">إيجار/تأمين</th>
                        <th class="p-3 text-start">الإجراءات</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($rows as $row)
                        <tr wire:key="temp-out-{{ $row->id }}" @class(['bg-amber-50/50' => $row->is_overdue])>
                            <td class="p-3 font-semibold"><bdi>{{ $row->number }}</bdi></td>
                            <td class="p-3">{{ TQ::KIND_LABELS[$row->kind] ?? $row->kind }}@if($row->job_id)<span class="block text-xs text-slate-500">أمر #{{ $row->job_id }}</span>@endif</td>
                            <td class="p-3">{{ $row->customer_name }}<span class="block text-[11px] text-slate-500">عهدة خارج المديونية</span></td>
                            <td class="p-3">
                                <strong>{{ $row->product_name }}</strong>
                                <span class="block text-xs text-slate-500"><bdi>{{ $row->product_sku }}</bdi> · كمية {{ rtrim(rtrim($row->quantity, '0'), '.') }}</span>
                                @if($row->breaking_capacity)<span class="orders-badge mt-1" data-size="sm" data-tone="info">سعة القطع: <bdi>{{ $row->breaking_capacity }}</bdi></span>@endif
                                @if($row->serial_number)<span class="block text-xs text-blue-800">سيريال: <bdi>{{ $row->serial_number }}</bdi></span>@endif
                                @if($row->original_ampere || $row->replacement_ampere)<span class="block text-[11px] text-slate-600">الأمبير: {{ $row->original_ampere ?: '—' }} ← {{ $row->replacement_ampere ?: '—' }}</span>@endif
                            </td>
                            <td class="p-3 text-xs tabular-nums">
                                <div>خروج: <bdi>{{ $row->issued_on }}</bdi></div>
                                <div>متوقع: <bdi>{{ $row->expected_return_on }}</bdi></div>
                                @if($row->returned_on)<div class="text-emerald-700">رجع: <bdi>{{ $row->returned_on }}</bdi> ({{ TQ::CONDITION_LABELS[$row->return_condition] ?? '' }})</div>@endif
                            </td>
                            <td class="p-3">
                                <span class="orders-badge" data-tone="{{ $row->status === 'returned' ? 'success' : ($row->status === 'sold' ? 'info' : ($row->is_overdue ? 'danger' : 'warning')) }}">
                                    {{ TQ::STATUS_LABELS[$row->status] ?? $row->status }}
                                </span>
                                @if($row->is_overdue)
                                    <span class="mt-1 block text-xs font-semibold text-red-700">متأخر {{ $row->overdue_days }} يوم</span>
                                @endif
                            </td>
                            <td class="p-3 text-xs tabular-nums">
                                @if($row->kind === 'rental')
                                    <div>{{ $row->rental_rate_mode === 'monthly' ? 'شهري' : 'يومي' }}: {{ $row->rental_unit_rate }} ج.م</div>
                                    <div class="font-semibold">تقديري: {{ $row->rental_estimate }} ج.م</div>
                                    @if($row->deposit_amount)<div>تأمين: {{ $row->deposit_amount }} ج.م {{ $row->deposit_returned ? '(مُسترد)' : '' }}</div>@endif
                                @else
                                    <span class="text-slate-400">بديل بدون بيع</span>
                                @endif
                            </td>
                            <td class="p-3">
                                @if($canCustody && $row->status === 'out')
                                    <div class="flex flex-wrap gap-1.5">
                                        <flux:button size="xs" variant="primary" wire:click="openReturn({{ $row->id }})">تسجيل الإرجاع</flux:button>
                                        @if($row->kind === 'replacement')
                                            <flux:button size="xs" variant="outline" wire:click="convertToSale({{ $row->id }}, {{ $row->version }})" wire:confirm="تحويل هذا البديل إلى مسودة أمر بيع وخصمه من العهدة؟">تحويل لأمر بيع</flux:button>
                                        @endif
                                    </div>
                                @elseif($row->sold_order_id)
                                    <flux:button size="xs" :href="route('sales-orders.show', $row->sold_order_id)" wire:navigate>أمر البيع #{{ $row->sold_order_id }}</flux:button>
                                @else
                                    <span class="text-xs text-slate-400">مغلق</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="p-8"><x-ui.empty-state title="لا توجد حركات خروج مؤقت" description="سجّل أول حركة بديل لقاطع تالف أو إيجار معدة من الزر أعلاه." icon="arrow-path" /></td></tr>
                    @endforelse
                </tbody>
            </table>
        </x-ui.responsive-table>
        <div class="p-4">{{ $rows->links() }}</div>
    </x-ui.panel>

    <flux:modal wire:model="createOpen" class="w-full max-w-3xl">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">تسجيل خروج مؤقت جديد</flux:heading>
            <x-ui.validation-summary />

            <div class="grid gap-3 sm:grid-cols-2">
                <flux:select label="الفرع *" wire:model="form.branch_id" required>
                    @foreach($branches as $b)<option value="{{ $b['id'] }}">{{ $b['name'] }}</option>@endforeach
                </flux:select>
                <flux:select label="نوع الخروج المؤقت *" wire:model.live="form.kind" required>
                    <option value="replacement">بديل لقاطع تالف (عهدة حتى انتهاء الإصلاح)</option>
                    <option value="rental">إيجار معدة (لمدة متفق عليها)</option>
                </flux:select>
            </div>

            @if($form['kind'] === 'replacement')
                <div class="grid gap-3 rounded-lg border border-blue-100 bg-blue-50/40 p-3 sm:grid-cols-2">
                    <flux:select label="ربط بأمر إصلاح (اختياري)" wire:model.live="form.job_id">
                        <option value="">بدون ربط مباشر بأمر</option>
                        @foreach($jobs as $j)<option value="{{ $j->id }}">{{ $j->number }} · {{ $j->customer_name }}</option>@endforeach
                    </flux:select>
                    <flux:input label="أمبير القاطع الأصلي التالف (للمطابقة)" wire:model.live="form.original_ampere" placeholder="مثال: 630 A" />
                </div>
            @endif

            <div class="grid gap-3 sm:grid-cols-2">
                <flux:select label="العميل *" wire:model="form.customer_id" search-model="customerSearch" required>
                    <option value="">اختر العميل</option>
                    @foreach($customers as $c)<option value="{{ $c->id }}">{{ $c->name }} ({{ $c->code }})</option>@endforeach
                </flux:select>
                <flux:select label="الصنف البديل / المعدة المؤجرة *" wire:model.live="form.product_id" search-model="productSearch" required>
                    <option value="">اختر الصنف</option>
                    @foreach($products as $p)<option value="{{ $p['id'] }}">{{ $p['sku'] }} · {{ $p['name'] }}</option>@endforeach
                </flux:select>
            </div>

            @if($form['kind'] === 'replacement' && $form['original_ampere'] !== '' && $selectedReplacementAmpere !== '' && \App\Modules\WorkshopRepairs\Application\TemporaryOutActions::normalizeAmpere($form['original_ampere']) !== \App\Modules\WorkshopRepairs\Application\TemporaryOutActions::normalizeAmpere($selectedReplacementAmpere))
                <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 space-y-2">
                    <p class="font-semibold">تنبيه اختلاف الأمبير: أمبير البديل ({{ $selectedReplacementAmpere }}) لا يطابق أمبير الأصل ({{ $form['original_ampere'] }}).</p>
                    <flux:checkbox wire:model="form.ampere_mismatch_acknowledged" label="أؤكد استمرار الخروج المؤقت رغم اختلاف الأمبير" />
                </div>
            @endif

            <div class="grid gap-3 sm:grid-cols-3">
                @if($selectedKaOptions !== [])
                    <flux:select label="سعة القطع (kA) *" wire:model.live="form.breaking_capacity" required>
                        <option value="">اختر سعة القطع</option>
                        @foreach($selectedKaOptions as $kaOpt)<option value="{{ $kaOpt }}">{{ $kaOpt }}</option>@endforeach
                    </flux:select>
                @endif
                <flux:input label="الكمية *" inputmode="decimal" wire:model="form.quantity" required />
                <flux:input label="الرقم المسلسل {{ ($selectedProduct['tracking'] ?? '') === 'serial' ? '*' : '(إن وجد)' }}" wire:model="form.serial_number" :required="($selectedProduct['tracking'] ?? '') === 'serial'" />
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
                <flux:input type="date" label="تاريخ الخروج *" wire:model="form.issued_on" required />
                <flux:input type="date" label="تاريخ الرجوع المتوقع *" wire:model="form.expected_return_on" required />
            </div>

            @if($form['kind'] === 'rental')
                <div class="grid gap-3 rounded-lg border border-emerald-100 bg-emerald-50/40 p-3 sm:grid-cols-2 lg:grid-cols-4">
                    <flux:select label="طريقة الحساب *" wire:model="form.rental_rate_mode" required>
                        <option value="daily">يومي</option>
                        <option value="monthly">شهري</option>
                    </flux:select>
                    <flux:input label="سعر الوحدة (ج.م) *" inputmode="decimal" wire:model="form.rental_unit_rate" required />
                    <flux:input label="عدد الأيام/الشهور" inputmode="decimal" wire:model="form.rental_duration_value" />
                    <flux:input label="قيمة التأمين (اختياري)" inputmode="decimal" wire:model="form.deposit_amount" />
                    <div class="sm:col-span-2 lg:col-span-4">
                        <flux:checkbox wire:model="form.deposit_refundable" label="التأمين مسترد للعميل عند إرجاع المعدة سليمة" />
                    </div>
                </div>
            @endif

            <flux:textarea rows="2" label="ملاحظات / الاتفاق مع العميل" wire:model="form.notes" />

            <div class="flex justify-end gap-2 border-t pt-3">
                <flux:button type="button" variant="ghost" wire:click="$set('createOpen', false)">إلغاء</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">حفظ الخروج المؤقت</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model="returnOpen" class="max-w-lg">
        <form wire:submit="saveReturn" class="space-y-4">
            <flux:heading size="lg">تسجيل إرجاع {{ $returnNumber }}</flux:heading>
            <x-ui.validation-summary />
            <flux:input type="date" label="تاريخ الإرجاع *" wire:model="returnForm.returned_on" required />
            <flux:select label="حالة المعدة عند الرجوع *" wire:model="returnForm.return_condition" required>
                <option value="good">سليمة</option>
                <option value="used">مستعملة</option>
                <option value="damaged">تالفة</option>
            </flux:select>
            <flux:checkbox wire:model="returnForm.deposit_returned" label="تم رد التأمين للعميل (إن وجد)" />
            <flux:textarea rows="2" label="ملاحظات الإرجاع" wire:model="returnForm.notes" />
            <div class="flex justify-end gap-2 border-t pt-3">
                <flux:button type="button" variant="ghost" wire:click="$set('returnOpen', false)">إلغاء</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">تأكيد الإرجاع وإغلاق العهدة</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
