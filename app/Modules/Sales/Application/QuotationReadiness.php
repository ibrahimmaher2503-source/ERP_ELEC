<?php

namespace App\Modules\Sales\Application;

use App\Modules\Accounting\Application\Contracts\AccountingApi;
use App\Modules\Sales\Domain\Quotation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class QuotationReadiness
{
    public function blockers(Quotation $r): array
    {
        $groups = $this->categorizedBlockers($r);

        return array_values(array_merge($groups['general'], $groups['pricing'], $groups['tax']));
    }

    /** @return array{general: array<int,string>, pricing: array<int,string>, tax: array<int,string>} */
    public function categorizedBlockers(Quotation $r): array
    {
        if (in_array($r->status, ['issued', 'sent', 'accepted', 'converted'], true)) {
            return ['general' => [], 'pricing' => [], 'tax' => []];
        }
        $general = [];
        $pricing = [];
        $tax = [];
        if ($r->lines->isEmpty()) {
            $general[] = 'أضف بندًا من كتالوج المنتجات.';
        }
        if ($r->lines->contains(fn ($l) => $l->suggested_price === null || $l->price_source === null)) {
            $pricing[] = 'قائمة أسعار البيع المعتمدة غير متاحة؛ الأسعار المطلوبة في المسودة لا تُعد أسعارًا معتمدة.';
        }
        $evaluation = app(QuotationCommercialPolicy::class)->evaluate($r);
        $pricing = array_merge($pricing, $evaluation['blockers']);
        if ($evaluation['exceptions'] && ! app(QuotationApprovals::class)->hasCurrentApproval($r, $evaluation)) {
            $pricing[] = 'الاستثناءات التجارية تحتاج طلب موافقة مرتبطًا بهذه المسودة والسياسة الحالية.';
        }

        $taxTreatment = (string) ($r->tax_treatment ?? 'rule');
        if ($taxTreatment === 'exempt_0' && mb_strlen(trim((string) ($r->tax_exempt_reason ?? ''))) < 5) {
            $tax[] = 'المعاملة «بدون ضريبة (0%)» تتطلب سببًا واضحًا لا يقل عن 5 أحرف.';
        } elseif ($taxTreatment === 'rule') {
            $taxStatus = app(AccountingApi::class)->saleTaxStatus($r->quotation_date?->toDateString() ?? now('Africa/Cairo')->toDateString());
            if (! $taxStatus['available']) {
                $tax[] = $taxStatus['reason'] ?? 'لا توجد قاعدة ضريبية سارية لتاريخ العرض.';
            }
        }

        if (! $r->valid_until || $r->valid_until->toDateString() < now('Africa/Cairo')->toDateString()) {
            $general[] = 'عرض السعر منتهي الصلاحية.';
        }

        return ['general' => array_values(array_unique($general)), 'pricing' => array_values(array_unique($pricing)), 'tax' => array_values(array_unique($tax))];
    }

    public function requireIssueReady(Quotation $r): void
    {
        if ($blockers = $this->blockers($r)) {
            throw ValidationException::withMessages(['readiness' => implode(' ', $blockers)]);
        }
    }

    public function guardOperation(int $actor, Quotation $r, string $operation, int $version): void
    {
        app(QuotationAccess::class)->authorize($actor);
        app(QuotationAccess::class)->authorize($actor, $operation);
        if ($operation === 'issue') {
            app(QuotationIssuance::class)->issue($actor, $r->id, $version);

            return;
        }
        app(QuotationActions::class)->version($r, $version);
        if (in_array($r->status, ['cancelled', 'rejected', 'expired'], true)) {
            throw ValidationException::withMessages(['readiness' => 'عرض السعر مغلق نهائيًا؛ يمكن إنشاء عرض جديد عن طريق النسخ.']);
        }
        $issued = DB::table('sales_quotation_issues')->where('quotation_id', $r->id)->exists();
        $reason = match ($operation) {
            'convert' => 'استخدم صفحة التحويل مع الفرع المصرح به؛ يلزم إصدار مقبول بإثبات مكتوب وكميات لم تحول سابقًا.',
            'accept' => $issued ? 'أدخل تاريخ ومرجع القبول وأرفق الإثبات المكتوب من صفحة قبول العميل.' : 'لا توجد نسخة صادرة يمكن ربط قبول العميل وإثباته بها.',
            'deliver' => $issued ? 'توثيق الإرسال اليدوي لم يكتمل بعد. تنزيل الملف لا يسجل إرساله.' : 'أصدر الملف الرسمي قبل تسجيل الإرسال.',
            'revise' => $issued ? 'الإصدار محفوظ وثابت؛ إنشاء مراجعة رسمية جديدة يحتاج مسار إعادة إصدار مستقلًا.' : 'لا توجد نسخة صادرة محفوظة لإنشاء مراجعة منها. يمكن متابعة تعديل المسودة.',
            default => implode(' ', $this->blockers($r)),
        };
        throw ValidationException::withMessages(['readiness' => $reason]);
    }
}
