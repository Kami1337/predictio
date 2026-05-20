<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class AppExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('country_flag', $this->countryFlag(...)),
            new TwigFilter('attendance_short', $this->attendanceShort(...)),
        ];
    }

    public function countryFlag(?string $iso2): string
    {
        if ($iso2 === null || strlen($iso2) !== 2) {
            return '';
        }

        $code = strtoupper($iso2);

        return mb_chr(ord($code[0]) + 127397) . mb_chr(ord($code[1]) + 127397);
    }

    public function attendanceShort(?int $value): string
    {
        if ($value === null) {
            return 'n/a';
        }

        if ($value >= 1_000_000) {
            $formatted = rtrim(rtrim(number_format($value / 1_000_000, 1), '0'), '.');

            return $formatted . 'M';
        }

        if ($value >= 1_000) {
            return number_format((int) round($value / 1_000)) . 'K';
        }

        return (string) $value;
    }
}
