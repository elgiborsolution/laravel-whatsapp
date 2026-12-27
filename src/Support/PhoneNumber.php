<?php

namespace ESolution\WhatsApp\Support;

/** E.164 normalization for notification recipients (strict: unlike normalizePhone(), never drops letters). */
final class PhoneNumber
{
    /**
     * '+62 812-3456-7890', '0812 3456 7890' (local, gets $defaultCountryCode), '0065…' (00 = international
     * prefix) and '6281…' (already with country code) all give '+6281234567890'. Spaces, dashes, dots and
     * parentheses are allowed; anything else, or a result outside 8..15 digits / starting with 0, gives null.
     */
    public static function e164(string $number, string $defaultCountryCode = '62'): ?string
    {
        if (! preg_match('/^\+?[0-9 ().\-]+$/', trim($number))) {
            return null;
        }
        $plus = str_starts_with(trim($number), '+');
        $digits = (string) preg_replace('/\D+/', '', $number);

        if (! $plus) {
            if (str_starts_with($digits, '00')) {
                $digits = substr($digits, 2);
            } elseif (str_starts_with($digits, '0')) {
                $digits = ltrim($defaultCountryCode, '+').substr($digits, 1);
            }
        }

        return preg_match('/^[1-9]\d{7,14}$/', $digits) ? '+'.$digits : null;
    }
}
