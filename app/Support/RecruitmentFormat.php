<?php

namespace App\Support;

use Carbon\CarbonInterface;

class RecruitmentFormat
{
    public const STAGES = [
        'applied' => ['تقديم', '#2563eb'],
        'screening' => ['فرز', '#7c3aed'],
        'interview' => ['مقابلة', '#f59e0b'],
        'offer' => ['عرض', '#0d9488'],
        'hired' => ['اتعين', '#16a34a'],
        'rejected' => ['مرفوض', '#dc2626'],
    ];

    /** "الثلاثاء 8 ديسمبر - 11:00 ص" in Arabic UI, "Tue 8 Dec - 11:00 AM" otherwise. English digits in both. */
    public static function when(?CarbonInterface $date): string
    {
        if (! $date) {
            return '—';
        }
        if (app()->getLocale() === 'ar') {
            $d = $date->copy()->locale('ar');
            return $d->translatedFormat('l j F') . ' - ' . $d->format('h:i') . ' ' . ($date->hour < 12 ? 'ص' : 'م');
        }
        return $date->copy()->locale('en')->translatedFormat('D j M') . ' - ' . $date->format('h:i A');
    }

    public static function stars(?int $rating): string
    {
        $rating = max(0, min(5, (int) $rating));
        return str_repeat('★', $rating) . str_repeat('☆', 5 - $rating);
    }
}
