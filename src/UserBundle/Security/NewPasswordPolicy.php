<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Security;

use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Shared new-password policy. Existing passwords are never revalidated at login. */
final class NewPasswordPolicy
{
    public const MIN_LENGTH = 12;
    public const MAX_BYTES = 4096;

    public static function isValid(string $password): bool
    {
        return self::error($password) === null;
    }

    public static function validate(mixed $password, ExecutionContextInterface $context, mixed $payload = null): void
    {
        $error = self::error(is_string($password) ? $password : '');
        if ($error === null) {
            return;
        }
        $violation = $context->buildViolation($error);
        if ($error === 'user.password.min_length_long') {
            $violation->setParameter('{{ limit }}', (string) self::MIN_LENGTH);
        }
        $violation->addViolation();
    }

    private static function error(string $password): ?string
    {
        if (trim($password) === '' || preg_match('/^[\\s\\p{Z}]*$/uD', $password) === 1) {
            return 'user.password.not_blank';
        }
        if (strlen($password) > self::MAX_BYTES || ! mb_check_encoding($password, 'UTF-8')) {
            return 'user.password.max_or_invalid';
        }
        if (mb_strlen($password, 'UTF-8') < self::MIN_LENGTH) {
            return 'user.password.min_length_long';
        }
        if (preg_match('/^(.)\\1*$/usD', $password) === 1) {
            return 'user.password.repeated';
        }

        return null;
    }
}
