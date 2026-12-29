<div data-erp-archetype="form" class="quotation-page space-y-4">
    <x-page.heading :title="$recordId ? 'تعديل عرض السعر' : 'إنشاء عرض سعر جديد'" description="إعداد العرض وحفظه كمسودة قبل المراجعة والإصدار" :breadcrumbs="['المبيعات','عروض الأسعار',$recordId?'تعديل المسودة':'إنشاء عرض جديد']">
  <x-slot:actions><flux:button :href="route('quotations.index')" wire:navigate icon="arrow-right">العودة إلى عروض الأسعار</flux:button><flux:button variant="primary" wire:click="save" wire:loading.attr="disabled" icon="bookmark-square">حفظ المسودة</flux:button></x-slot:actions>
 </x-page.heading>
 @include('sales.quotations.partials.feedback')
 <form wire:submit="save" class="space-y-4">
  <div class="grid gap-3 xl:grid-cols-3">
   <x-ui.panel class="quote-section"><h2>معلومات العرض</h2><div class="grid grid-cols-2 gap-3">
    <flux:input label="رقم العرض" value="يُخصص عند الإصدار الرسمي" disabled />
    <flux:input label="العملة" value="جنيه مصري (ج.م)" disabled />
    <flux:input type="date" label="تاريخ العرض" wire:model="form.quotation_date" required />
    <flux:input type="date" label="تاريخ انتهاء الصلاحية" wire:model="form.valid_until" />
   </div><p class="mt-3 text-xs text-slate-500">{{ $hasPolicy ? 'تطبق مدة الصلاحية الافتراضية من إعدادات الشركة عند إنشاء المسودة.' : 'مدة الصلاحية الافتراضية وحدودها لم تضبط بعد. لا توجد مدة مفترضة.' }}</p></x-ui.panel>
   <x-ui.panel class="quote-section"><h2>معلومات العميل</h2><div class="space-y-3">

    <flux:select wire:model="form.customer_id" label="العميل" required search-model="customerSearch"><option value="">اختر عميلًا نشطًا</option>@foreach($customers as $c)<option value="{{ $c['id'] }}">{{ $c['name'] }} ({{ $c['code'] }})</option>@endforeach</flux:select>
    <p class="text-xs text-slate-500">يعتمد العرض على هوية العميل المسجلة في دليل العملاء.</p>
   </div></x-ui.panel>
   <x-ui.panel class="quote-section"><h2>معلومات المشروع</h2><div class="space-y-3"><flux:input wire:model="form.project_name" label="اسم المشروع (اختياري)" placeholder="اسم المشروع يدويًا" maxlength="200" /><flux:input wire:model="form.rfq_reference" label="مرجع طلب عرض السعر RFQ" maxlength="100" /></div></x-ui.panel>
  </div>
  <x-ui.panel class="quote-section !p-3"><div class="mb-3 flex flex-wrap items-center justify-between gap-3"><h2 class="!mb-0 !border-0">بنود العرض</h2><div class="flex flex-wrap gap-2">@if($can('import'))<flux:button type="button" wire:click="$set('importOpen',true)" icon="arrow-up-tray" size="sm">استيراد بنود Excel</flux:button>@endif<flux:button type="button" wire:click="addLine" icon="plus" size="sm" variant="primary">إضافة بند جديد</flux:button></div></div>

   <div class="quote-readiness mb-3">يعرض السعر المعتمد للصنف والوحدة والتاريخ عند توفره وصلاحية عرضه. السعر المطلوب اقتراح يخضع للسياسة التجارية عند الإصدار.</div>
   <div role="region" tabindex="0" aria-label="جدول تفصيلي؛ يمكن التمرير أفقياً لعرض جميع الأعمدة" class="overflow-x-auto"><table class="quote-table quote-editor-table w-full min-w-[1350px]"><thead><tr><th>#</th><th>المنتج *</th><th>رمز الصنف</th><th>الوحدة *</th><th>الكمية *</th><th>السعر المقترح (ج.م)</th><th>السعر المطلوب (ج.م)</th><th>نوع الخصم</th><th>الخصم</th><th>صافي البند (ج.م)</th><th>الإجراءات</th></tr></thead><tbody>
   @foreach($lines as $i=>$line)
    @php
        $lineProd = ! empty($line['product_id']) ? collect($products)->firstWhere('id', (int) $line['product_id']) : null;
        $lineKaOptions = array_values(array_filter((array) ($lineProd['breaking_capacities'] ?? [])));
    @endphp
    <tr wire:key="line-{{ $i }}"><td>{{ $i+1 }}</td><td><flux:select wire:model.live="lines.{{ $i }}.product_id" aria-label="منتج البند {{ $i+1 }}" search-model="productSearch"><option value="">اختر صنفًا</option>@foreach($products as $p)<option value="{{ $p['id'] }}">{{ $p['sku'] }} · {{ $p['name'] }}</option>@endforeach</flux:select><flux:error name="lines.{{ $i }}.product_id" /></td><td><bdi>{{ $line['sku'] ?? '—' }}</bdi></td><td><flux:select wire:model.live="lines.{{ $i }}.unit_id" aria-label="وحدة البند {{ $i+1 }}"><option value="">الوحدة</option>@foreach($units as $u)<option value="{{ $u['id'] }}">{{ $u['name'] }} ({{ $u['code'] }})</option>@endforeach</flux:select></td><td><flux:input wire:model.live.debounce.500ms="lines.{{ $i }}.quantity" inputmode="decimal" aria-label="كمية البند {{ $i+1 }}" /></td><td class="text-slate-500"><bdi>{{ \App\Modules\Sales\Application\DraftAmounts::display($line['suggested_price'] ?? null) }}</bdi></td><td><flux:input wire:model.live.debounce.500ms="lines.{{ $i }}.requested_price" inputmode="decimal" aria-label="السعر المطلوب للبند {{ $i+1 }}" placeholder="غير محدد" /></td><td><flux:select wire:model.live="lines.{{ $i }}.discount_mode" aria-label="نوع خصم البند {{ $i+1 }}"><option value="percent">نسبة %</option><option value="fixed">مبلغ ج.م</option></flux:select></td><td><flux:input wire:model.live.debounce.500ms="lines.{{ $i }}.discount_value" inputmode="decimal" aria-label="خصم البند {{ $i+1 }}" /></td><td><bdi>{{ \App\Modules\Sales\Application\DraftAmounts::display($amounts['lines'][$i]['net']??null) }}</bdi></td><td><div class="flex gap-1"><flux:button type="button" size="xs" variant="ghost" icon="chevron-up" wire:click="moveLine({{ $i }},-1)" :disabled="$i===0" aria-label="تحريك لأعلى" /><flux:button type="button" size="xs" variant="ghost" icon="chevron-down" wire:click="moveLine({{ $i }},1)" :disabled="$i===count($lines)-1" aria-label="تحريك لأسفل" /><flux:button type="button" size="xs" variant="ghost" icon="trash" wire:click="removeLine({{ $i }})" aria-label="حذف البند" /></div></td></tr>
   <tr wire:key="line-detail-{{ $i }}" class="quote-line-extra"><td></td><td colspan="{{ $lineKaOptions !== [] ? 3 : 5 }}"><flux:input wire:model="lines.{{ $i }}.description" label="وصف البند في العرض" /></td>@if($lineKaOptions !== [])<td colspan="2"><flux:select wire:model.live="lines.{{ $i }}.breaking_capacity" label="سعة القطع (kA) *" required><option value="">اختر سعة القطع</option>@foreach($lineKaOptions as $kaOpt)<option value="{{ $kaOpt }}">{{ $kaOpt }}</option>@endforeach</flux:select><flux:error name="lines.{{ $i }}.breaking_capacity" /></td>@endif<td colspan="5"><flux:input wire:model="lines.{{ $i }}.override_reason" label="سبب السعر المطلوب / الاستثناء" /></td></tr>
   @endforeach</tbody></table></div>
   @if($amountErrors)<ul class="mt-3 text-sm text-red-700">@foreach($amountErrors as $message)<li>{{ $message }}</li>@endforeach</ul>@endif
  </x-ui.panel>
  <div class="grid gap-4 xl:grid-cols-2">
   <x-ui.panel class="quote-section"><h2>الشروط والملاحظات</h2><div class="space-y-3"><p class="text-xs text-amber-800">اختر قالبًا تجاريًا معتمدًا أو أدخل شروطًا استثنائية مع تسجيل السبب.</p><flux:select wire:model.live="form.payment_term_id" label="قالب الدفع المعتمد"><option value="">شروط استثنائية / غير محدد</option>@foreach($terms->where('kind','payment') as $term)<option value="{{ $term->id }}">{{ $term->name }} · {{ $term->revision }}</option>@endforeach</flux:select><flux:select wire:model.live="form.delivery_term_id" label="قالب التسليم المعتمد"><option value="">شروط استثنائية / غير محدد</option>@foreach($terms->where('kind','delivery') as $term)<option value="{{ $term->id }}">{{ $term->name }} · {{ $term->revision }}</option>@endforeach</flux:select><flux:textarea wire:model="form.payment_terms" :readonly="!empty($form['payment_term_id'])" label="شروط الدفع المقترحة" rows="2" /><flux:textarea wire:model="form.delivery_terms" :readonly="!empty($form['delivery_term_id'])" label="شروط التسليم المقترحة" rows="2" /><flux:textarea wire:model="form.notes" label="ملاحظات داخلية" rows="3" /><flux:textarea wire:model="form.exception_reason" label="أسباب الاستثناءات التجارية" rows="2" /></div></x-ui.panel>
   <x-ui.panel class="quote-section"><h2>ملخص عرض السعر</h2><div class="mb-4 grid grid-cols-2 gap-3"><flux:select wire:model.live="form.discount_mode" label="نوع خصم العرض"><option value="percent">نسبة %</option><option value="fixed">مبلغ ثابت ج.م</option></flux:select><flux:input wire:model.live.debounce.400ms="form.discount_value" label="قيمة خصم العرض" inputmode="decimal" /></div>
    <div class="mb-4 space-y-3 border-t border-slate-100 pt-3">
     <flux:select wire:model.live="form.tax_treatment" label="المعاملة الضريبية للعرض">
      @if(($form['tax_treatment'] ?? 'vat_14') === 'rule')<option value="rule">وفق القاعدة الضريبية للشركة</option>@endif
      <option value="vat_14">خاضع لضريبة 14%</option>
      <option value="exempt_0">بدون ضريبة (0%)</option>
     </flux:select>
     @if(($form['tax_treatment'] ?? 'vat_14') === 'exempt_0')
      <flux:textarea wire:model="form.tax_exempt_reason" label="سبب اختيار بدون ضريبة (إلزامي)" rows="2" placeholder="اكتب السبب الواضح لعدم احتساب الضريبة (5 أحرف على الأقل)…" required />
     @endif
    </div>
    @include('sales.quotations.partials.amounts')</x-ui.panel>
  </div>
  <div class="quote-savebar flex items-center justify-between gap-3"><span class="text-sm text-slate-500">لا يوجد حفظ تلقائي</span><flux:button type="submit" variant="primary" icon="bookmark-square" wire:loading.attr="disabled">حفظ المسودة</flux:button></div>
 </form>
 <flux:modal wire:model="importOpen" class="w-full max-w-4xl"><div class="space-y-4"><flux:heading size="lg">استيراد بنود عرض السعر</flux:heading><flux:text>حمّل القالب أولًا. الأعمدة: رمز الصنف، الكمية، كود الوحدة. لا تُستورد الأسعار أو الخصومات، ولا تُحفظ البنود حتى تحفظ المسودة.</flux:text><flux:button wire:click="downloadTemplate" icon="arrow-down-tray">تحميل قالب Excel</flux:button><flux:input type="file" wire:model="importFile" accept=".xlsx" label="الملف المكتمل (حتى 10 ميجابايت)" /><flux:error name="importFile" /><flux:button wire:click="previewImport" wire:loading.attr="disabled">معاينة البنود</flux:button>
 @if($importPreview)<div class="max-h-80 overflow-auto"><table class="quote-table w-full"><thead><tr><th>الصف</th><th>رمز الصنف</th><th>الكمية</th><th>الوحدة</th><th>النتيجة</th></tr></thead><tbody>@foreach($importPreview as $row)<tr><td>{{ $row['row'] }}</td><td>{{ $row['input']['sku'] }}</td><td>{{ $row['input']['quantity'] }}</td><td>{{ $row['input']['unit'] }}</td><td>{{ $row['error'] ?? 'صالح للإضافة للمسودة' }}</td></tr>@endforeach</tbody></table></div><flux:button wire:click="applyImport" variant="primary">إضافة البنود إلى المسودة غير المحفوظة</flux:button>@endif
 </div></flux:modal>
</div>
