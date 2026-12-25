<?php

namespace App\Modules\Sales\Application;

use App\Modules\Accounting\Application\Contracts\AccountingApi;
use App\Modules\Accounting\Domain\FinancialDecimal;

final class DraftTaxPreview
{
    /**
     * Enrich draft or saved calculation amounts with estimated tax and total
     * (or an explicit reason why tax cannot be computed) without altering official records.
     */
    public static function enrich(array $amounts, string $taxTreatment, ?string $documentDate = null): array
    {
        if ($amounts['official'] ?? false) {
            return $amounts + ['tax_status' => 'official'];
        }

        $treatment = $taxTreatment !== '' ? $taxTreatment : 'rule';
        $amounts['tax_treatment'] = $treatment;

        if (($amounts['net'] ?? null) === null || ! is_numeric((string) $amounts['net'])) {
            $amounts['preview'] = false;
            $amounts['tax_status'] = 'missing_net';
            $amounts['tax_reason'] = 'أكمل الكميات والأسعار لحساب الصافي والضريبة.';

            return $amounts;
        }

        $roundedNet = FinancialDecimal::round((string) $amounts['net']);

        if ($treatment === 'exempt_0') {
            $amounts['tax'] = '0.00';
            $amounts['total'] = $roundedNet;
            $amounts['preview_tax'] = '0.00';
            $amounts['preview_total'] = $roundedNet;
            $amounts['preview'] = true;
            $amounts['tax_status'] = 'preview_exempt_0';
            $amounts['tax_rate'] = '0';
            $amounts['tax_reason'] = null;

            return $amounts;
        }

        if ($treatment === 'vat_14') {
            $previewTax = FinancialDecimal::round(bcmul((string) $amounts['net'], '0.14', 10));
            $previewTotal = bcadd($roundedNet, $previewTax, 2);
            $amounts['tax'] = $previewTax;
            $amounts['total'] = $previewTotal;
            $amounts['preview_tax'] = $previewTax;
            $amounts['preview_total'] = $previewTotal;
            $amounts['preview'] = true;
            $amounts['tax_status'] = 'preview_vat_14';
            $amounts['tax_rate'] = '14';
            $amounts['tax_reason'] = null;

            return $amounts;
        }

        $date = $documentDate ?: now('Africa/Cairo')->toDateString();
        $status = app(AccountingApi::class)->saleTaxStatus($date);

        if ($status['available'] && $status['rate'] !== null && is_numeric($status['rate'])) {
            $previewTax = FinancialDecimal::round(bcdiv(bcmul((string) $amounts['net'], $status['rate'], 10), '100', 10));
            $previewTotal = bcadd($roundedNet, $previewTax, 2);
            $amounts['tax'] = $previewTax;
            $amounts['total'] = $previewTotal;
            $amounts['preview_tax'] = $previewTax;
            $amounts['preview_total'] = $previewTotal;
            $amounts['preview'] = true;
            $amounts['tax_status'] = 'preview_rule';
            $amounts['tax_rule_code'] = $status['code'];
            $amounts['tax_rate'] = rtrim(rtrim($status['rate'], '0'), '.') ?: '0';
            $amounts['tax_reason'] = null;

            return $amounts;
        }

        $amounts['tax'] = null;
        $amounts['total'] = null;
        unset($amounts['preview_tax'], $amounts['preview_total']);
        $amounts['preview'] = false;
        $amounts['tax_status'] = 'rule_unavailable';
        $amounts['tax_reason'] = $status['reason'] ?? 'لا توجد قاعدة ضريبية سارية لتاريخ المستند؛ أضف قاعدة في التفعيل المالي أو اختر معاملة ضريبية واضحة للمستند (14% أو بدون ضريبة).';

        return $amounts;
    }
}
