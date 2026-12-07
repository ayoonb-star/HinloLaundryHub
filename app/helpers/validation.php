<?php

declare(strict_types=1);

function isBlank(mixed $value): bool
{
    return $value === null || trim((string) $value) === '';
}

function isValidEmail(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function isValidLength(string $value, int $minimum, int $maximum): bool
{
    $length = mb_strlen(trim($value), 'UTF-8');
    return $length >= $minimum && $length <= $maximum;
}

function isPositiveDecimal(mixed $value): bool
{
    return is_numeric($value) && (float) $value >= 0;
}
