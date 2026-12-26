<?php

namespace Base\Marketplace\Controller\Admin;

use Base\Admin\Context\MomentZone;

/**
 * The time zone of the hours this bundle prints itself in the back office: the one omnipack/admin shows the others in
 * (the visitor's, or the application's when it is not known). An omnipack/admin from before it shows them in PHP's.
 *
 * For display only: nothing is written with it. The hours of an order, a quote or an invoice come back from the database
 * in UTC, whether datetime or datetime_immutable (the bridges' column types), and were printed so.
 *
 * @internal
 */
final class BackOfficeZone
{
    public static function current(): \DateTimeZone
    {
        return class_exists(MomentZone::class) ? MomentZone::current() : new \DateTimeZone(date_default_timezone_get());
    }

    /** That moment as the back office's lists and records write one. */
    public static function show(mixed $moment): mixed
    {
        return $moment instanceof \DateTimeInterface ? self::in($moment)->format('Y-m-d H:i') : $moment;
    }

    /** That moment, for a text that writes it in PHP's zone, which is all an ICU message knows. */
    public static function written(\DateTimeInterface $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::in($moment)->format('Y-m-d H:i:s'));
    }

    private static function in(\DateTimeInterface $moment): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(self::current());
    }
}
