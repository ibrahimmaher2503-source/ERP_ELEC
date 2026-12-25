@php($money=fn($v)=>\App\Modules\Sales\Application\DraftAmounts::display($v))
@php($isOfficial=(bool)($amounts['official']??false))
@php($isPreview=(bool)($amounts['preview']??false))
<div class="quote-amounts">
 <div><span>الإجمالي قبل الخصم</span><bdi>{{ $money($amounts['gross']??null) }}</bdi></div>
 <div><span>خصومات البنود</span><bdi>{{ $money($amounts['line_discounts']??null) }}</bdi></div>
 <div><span>خصم عرض السعر</span><bdi>{{ $money($amounts['quotation_discount']??null) }}</bdi></div>
 <div class="quote-net"><strong>الصافي قبل الضريبة (ج.م)</strong><bdi>{{ $money($amounts['net']??null) }}</bdi></div>
 <div><span>{{ $isOfficial ? 'الضريبة المعتمدة' : ($isPreview ? 'الضريبة التقديرية'.(isset($amounts['tax_rate']) ? ' ('.$amounts['tax_rate'].'%)' : '') : 'الضريبة') }}</span><bdi>{{ ($amounts['tax']??null)!==null ? $money($amounts['tax']) : (($amounts['tax_status']??null)==='rule_unavailable' ? 'تعذر الحساب' : $money(null)) }}</bdi></div>
 <div><strong>{{ $isOfficial ? 'الإجمالي النهائي الرسمي (ج.م)' : ($isPreview ? 'الإجمالي التقديري (ج.م)' : 'الإجمالي النهائي (ج.م)') }}</strong><bdi>{{ ($amounts['total']??null)!==null ? $money($amounts['total']) : (($amounts['tax_status']??null)==='rule_unavailable' ? 'تعذر الحساب' : $money(null)) }}</bdi></div>
 @if(!$isOfficial && ($amounts['tax_status']??null)==='rule_unavailable' && !empty($amounts['tax_reason']))
  <p class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-5 text-amber-900"><strong>الضريبة:</strong> {{ $amounts['tax_reason'] }}</p>
 @endif
 <p class="mt-3 text-xs text-slate-500">{{ $isOfficial ? 'مبالغ ثابتة من الإصدار الرسمي وقواعد الضريبة المحفوظة.' : ($isPreview ? 'معاينة تقديرية بناءً على المعاملة الضريبية المختارة للمستند قبل الإصدار الرسمي.' : 'حساب مسودة دقيق دون تقريب رسمي. يتحقق الإصدار من السعر والخصم والضريبة.') }}</p>
</div>
