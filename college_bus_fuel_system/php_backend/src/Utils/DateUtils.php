<?php

declare(strict_types=1);

namespace App\Utils;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

final class DateUtils
{
    private static ?DateTimeZone $utcTz = null;
    private static ?DateTimeZone $istTz = null;

    public static function utcTz(): DateTimeZone
    {
        return self::$utcTz ??= new DateTimeZone('UTC');
    }

    public static function istTz(): DateTimeZone
    {
        return self::$istTz ??= new DateTimeZone('Asia/Kolkata');
    }

    public static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', self::utcTz());
    }

    public static function nowIst(): DateTimeImmutable
    {
        return self::nowUtc()->setTimezone(self::istTz());
    }

    public static function toIst(?DateTimeInterface $dt): DateTimeImmutable
    {
        if ($dt === null) {
            return self::nowIst();
        }
        return DateTimeImmutable::createFromInterface($dt)->setTimezone(self::istTz());
    }

    public static function sqlUtc(DateTimeInterface $dt): string
    {
        return DateTimeImmutable::createFromInterface($dt)->setTimezone(self::utcTz())->format('Y-m-d H:i:s');
    }

    public static function parseDate(mixed $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone(self::utcTz());
        }

        $str = trim((string) $value);
        if ($str === '' || strtolower($str) === 'null') {
            return null;
        }

        $hasExplicitOffset = str_ends_with($str, 'Z')
            || str_ends_with($str, 'z')
            || str_contains($str, '+')
            || preg_match('/-\d{2}:?\d{2}$/', $str) === 1;

        try {
            if ($hasExplicitOffset) {
                $dt = new DateTimeImmutable($str);
                return $dt->setTimezone(self::utcTz());
            }
            $dt = new DateTimeImmutable($str, self::utcTz());
            return $dt;
        } catch (Throwable) {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $str, self::utcTz());
            if ($parsed instanceof DateTimeImmutable) {
                return $parsed;
            }
            return null;
        }
    }

    public static function formatIsoUtc(mixed $dt): ?string
    {
        $parsed = self::parseDate($dt);
        if ($parsed === null) {
            return null;
        }
        return $parsed->setTimezone(self::utcTz())->format('Y-m-d\TH:i:s\Z');
    }

    public static function formatIstDateTime(mixed $dt): ?string
    {
        $parsed = self::parseDate($dt);
        if ($parsed === null) {
            return null;
        }
        return $parsed->setTimezone(self::istTz())->format('d-m-Y H:i:s');
    }

    public static function formatIstDate(mixed $dt): ?string
    {
        $parsed = self::parseDate($dt);
        if ($parsed === null) {
            return null;
        }
        return $parsed->setTimezone(self::istTz())->format('d-m-Y');
    }

    public static function formatIstTime(mixed $dt, bool $withSeconds = false): ?string
    {
        $parsed = self::parseDate($dt);
        if ($parsed === null) {
            return null;
        }
        return $parsed->setTimezone(self::istTz())->format($withSeconds ? 'h:i:s A' : 'h:i A');
    }

    public static function addHours(DateTimeImmutable $dt, int $hours): DateTimeImmutable
    {
        return $dt->add(new DateInterval('PT' . $hours . 'H'));
    }
}
