<?php

namespace App\Modules\WorkshopRepairs\Presentation;

final class WorkshopDisplay
{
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
}
