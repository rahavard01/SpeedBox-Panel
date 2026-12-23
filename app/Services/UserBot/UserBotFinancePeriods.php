<?php

namespace App\Services\UserBot;

use App\Support\JalaliCalendar;
use App\Support\JalaliDateFormatter;
use Carbon\CarbonImmutable;

final class UserBotFinancePeriods
{
    public const QUICK = [
        'today' => 'امروز',
        'yesterday' => 'دیروز',
        'current' => 'ماه جاری',
        'previous' => 'ماه قبل',
    ];

    public readonly CarbonImmutable $now;
    private readonly CarbonImmutable $today;
    private readonly CarbonImmutable $month;
    private readonly CarbonImmutable $previousMonth;
    private readonly CarbonImmutable $cutoff;

    public function __construct(?CarbonImmutable $now = null)
    {
        $this->now = ($now ?? CarbonImmutable::now('Asia/Tehran'))->setTimezone('Asia/Tehran')->startOfSecond();
        $this->cutoff = $this->now->addSecond();
        $this->today = $this->now->startOfDay();
        [$year, $month] = JalaliCalendar::parts($this->now);
        $this->month = JalaliCalendar::date($year, $month);
        [$previousYear, $previousMonth] = JalaliCalendar::parts($this->month->subDay());
        $this->previousMonth = JalaliCalendar::date($previousYear, $previousMonth);
    }

    /** Both endpoints are Tehran times, with the upper endpoint excluded. */
    private function range(string $id, string $label, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $inclusiveEnd = $to->subSecond();
        $partial = !$to->isStartOfDay();
        $description = $from->isSameDay($inclusiveEnd)
            ? self::date($from)
            : 'از '.self::date($from).' تا '.self::date($inclusiveEnd);
        if ($partial) {
            $description .= ($from->isSameDay($inclusiveEnd) ? ' تا ساعت ' : ' ساعت ').self::time($inclusiveEnd);
        }

        return compact('id', 'label', 'from', 'to', 'description');
    }

    public function resolve(string $id): ?array
    {
        return match ($id) {
            'today' => $this->range($id, self::QUICK[$id], $this->today, $this->cutoff),
            'yesterday' => $this->range($id, self::QUICK[$id], $this->today->subDay(), $this->today),
            'current' => $this->range($id, self::QUICK[$id], $this->month, $this->cutoff),
            'previous' => $this->range($id, self::QUICK[$id], $this->previousMonth, $this->month),
            default => $this->historical($id),
        };
    }

    private function historical(string $id): ?array
    {
        if (preg_match('/^([0-9]{4}-[0-9]{2})-([0-9]{2})$/D', $id, $matches)) {
            return $this->days($matches[1])[$id] ?? null;
        }

        return $this->months()[$id] ?? null;
    }

    public function months(): array
    {
        $ranges = [];
        $from = $this->month;
        $to = $this->cutoff;

        for ($i = 0; $i < 12; $i++) {
            $id = JalaliDateFormatter::format($from, 'Y-m');
            [$year, $month] = JalaliCalendar::parts($from);
            $label = ['', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
                'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'][$month].' '.JalaliDateFormatter::persianDigits((string) $year);
            $ranges[$id] = $this->range($id, $label, $from, $to);
            $to = $from;
            [$year, $month] = JalaliCalendar::parts($from->subDay());
            $from = JalaliCalendar::date($year, $month);
        }

        return $ranges;
    }

    public function days(string $month): array
    {
        $range = $this->months()[$month] ?? null;
        if (!$range) {
            return [];
        }

        $days = [];
        for ($from = $range['to']->subSecond()->startOfDay(); $from->gte($range['from']); $from = $from->subDay()) {
            $to = $from->addDay()->min($range['to']);
            $id = JalaliDateFormatter::format($from, 'Y-m-d');
            $days[$id] = $this->range($id, self::date($from), $from, $to);
        }

        return $days;
    }

    public static function date(CarbonImmutable $date): string
    {
        return JalaliDateFormatter::forTelegram($date, 'Y/m/d');
    }

    private static function time(CarbonImmutable $date): string
    {
        return JalaliDateFormatter::persianDigits($date->format('H:i'));
    }
}
