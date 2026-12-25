<?php

namespace App\Modules\WorkshopRepairs\Presentation;

final class WorkshopDisplay
{
    public const STATUS_TRANSLATIONS = [
        'passed' => 'ناجح',
        'failed' => 'فاشل',
        'waived' => 'إعفاء مسبب',
        'waiting_approval' => 'بانتظار الاعتماد',
        'billable' => 'قابل للفوترة',
        'partial' => 'فوترة جزئية',
        'warranty' => 'تحت الضمان',
        'nonbillable' => 'غير قابل للفوترة',
        'contract' => 'تعاقدي',
        'inspection' => 'قيد الفحص والتشخيص',
        'approved' => 'معتمد للتنفيذ',
        'repair' => 'قيد الإصلاح',
        'waiting_parts' => 'بانتظار قطع غيار',
        'on_hold' => 'موقوف مؤقتًا',
        'testing' => 'قيد الاختبار',
        'verified' => 'تم التحقق الفني',
        'ready' => 'جاهز للتسليم',
        'delivered' => 'تم التسليم',
        'rejected' => 'مرفوض / تعذر الإصلاح',
        'not_repairable' => 'غير قابل للإصلاح',
        'returned_unrepaired' => 'مُعاد دون إصلاح',
        'received' => 'تم الاستلام',
        'draft' => 'مسودة',
        'low' => 'منخفضة',
        'normal' => 'عادية',
        'high' => 'عالية',
        'urgent' => 'عاجلة',
    ];

    public static function formatMinutes(?int $minutes): string
    {
        if ($minutes === null) {
            return 'غير محددة';
        }
        if ($minutes <= 0) {
            return '0 دقيقة';
        }
        if ($minutes < 60) {
            return $minutes.' دقيقة';
        }

        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        return $hours.' ساعة'.($remaining > 0 ? ' و'.$remaining.' دقيقة' : '').' ('.$minutes.' دقيقة)';
    }

    public static function formatDays(int|float|string|null $days): string
    {
        if ($days === null || $days === '') {
            return 'غير محددة';
        }
        $clean = rtrim(rtrim(number_format((float) $days, 2, '.', ''), '0'), '.');
        if ($clean === '' || (float) $clean <= 0) {
            return '0 يوم';
        }
        if ($clean === '1') {
            return 'يوم واحد';
        }
        if ($clean === '2') {
            return 'يومان';
        }

        return $clean.' '.((float) $clean >= 3 && (float) $clean <= 10 && ! str_contains($clean, '.') ? 'أيام' : 'يوم');
    }

    public static function translateStatus(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $key = strtolower(trim($value));

        return self::STATUS_TRANSLATIONS[$key] ?? $value;
    }

    public static function localizeDocumentSnapshot(array $snapshot): array
    {
        if (isset($snapshot['content']['fields']) && is_array($snapshot['content']['fields'])) {
            foreach ($snapshot['content']['fields'] as $label => $value) {
                $snapshot['content']['fields'][$label] = self::translateStatus($value);
            }
        }
        if (isset($snapshot['content']['rows']) && is_array($snapshot['content']['rows'])) {
            foreach ($snapshot['content']['rows'] as $rowIndex => $row) {
                if (! is_array($row)) {
                    continue;
                }
                foreach ($row as $colIndex => $cell) {
                    $snapshot['content']['rows'][$rowIndex][$colIndex] = self::translateStatus($cell);
                }
            }
        }

        return $snapshot;
    }
}
