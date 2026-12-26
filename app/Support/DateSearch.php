<?php

namespace App\Support;

use DateTimeImmutable;

class DateSearch
{
    /**
     * Convert a dd-mm-yyyy or dd/mm/yyyy search value to Y-m-d.
     * Returns null when the value is not a valid date in those formats.
     */
    public static function normalize(string $value): ?string
    {
        $value = trim($value);

        if (! preg_match('/^\d{2}[-\/]\d{2}[-\/]\d{4}$/', $value)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!d-m-Y', str_replace('/', '-', $value));
        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $date->format('Y-m-d');
    }
}
