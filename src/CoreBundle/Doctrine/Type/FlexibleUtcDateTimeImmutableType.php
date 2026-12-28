<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 *
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\CoreBundle\Doctrine\Type;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Exception;
use Override;
use function is_string;

/**
 * UTC DateTimeImmutable Doctrine type that accepts both timezone-qualified values
 * (TIMESTAMPTZ) and legacy PostgreSQL TIMESTAMP WITHOUT TIME ZONE values.
 */
final class FlexibleUtcDateTimeImmutableType extends DateTimeTzImmutableType
{
    private static DateTimeZone $utc;

    #[Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value instanceof DateTime || $value instanceof DateTimeImmutable) {
            $value = $value->setTimezone($this->getUtc());
        }

        return parent::convertToDatabaseValue($value, $platform);
    }

    #[Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (! is_string($value)) {
            throw InvalidType::new(
                $value,
                self::class,
                ['null', 'string', DateTimeInterface::class],
            );
        }

        $utc = $this->getUtc();
        $formats = [
            $platform->getDateTimeTzFormatString(),
            $platform->getDateTimeFormatString(),
            'Y-m-d H:i:s.uP',
            'Y-m-d H:i:s.u',
        ];

        foreach ($formats as $format) {
            $converted = DateTimeImmutable::createFromFormat($format, $value, $utc);
            if ($converted !== false) {
                return $converted;
            }
        }

        try {
            return new DateTimeImmutable($value, $utc);
        } catch (Exception) {
            throw InvalidFormat::new(
                $value,
                self::class,
                $platform->getDateTimeFormatString(),
            );
        }
    }

    private function getUtc(): DateTimeZone
    {
        return self::$utc ??= new DateTimeZone('UTC');
    }
}
