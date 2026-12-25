@php
    $hasGroups = isset($categorizedBlockers) && is_array($categorizedBlockers);
    $groupLabels = [
        'pricing' => 'التسعير والسياسة التجارية',
        'tax' => 'الضريبة',
        'general' => 'متطلبات عامة',
    ];
    $totalBlockers = $hasGroups
        ? count($categorizedBlockers['pricing'] ?? []) + count($categorizedBlockers['tax'] ?? []) + count($categorizedBlockers['general'] ?? [])
        : count($blockers ?? []);
@endphp
@if($totalBlockers > 0)
<details class="quote-readiness">
 <summary>متطلبات الإصدار الرسمي غير مكتملة <span>{{ $totalBlockers }} ملاحظة · عرض التفاصيل</span></summary>
 @if($hasGroups)
  <div class="space-y-3 pt-3">
   @foreach($groupLabels as $groupKey => $groupTitle)
    @if(!empty($categorizedBlockers[$groupKey]))
     <div>
      <p class="mb-1 text-xs font-semibold text-slate-700">{{ $groupTitle }}</p>
      <ul class="list-inside list-disc space-y-1 text-sm">
       @foreach($categorizedBlockers[$groupKey] as $blocker)<li>{{ $blocker }}</li>@endforeach
      </ul>
     </div>
    @endif
   @endforeach
  </div>
 @else
  <ul class="list-inside list-disc space-y-2 pt-3">@foreach($blockers as $blocker)<li>{{ $blocker }}</li>@endforeach</ul>
 @endif
</details>
@endif
