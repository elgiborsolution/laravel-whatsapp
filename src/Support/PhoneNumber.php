<?php

namespace ESolution\WhatsApp\Support;

/** E.164 normalization for notification recipients (strict: unlike normalizePhone(), never drops letters). */
final class PhoneNumber
{
    /** Minimum national (after the country code) digits per default country code. */
    private const MIN_NATIONAL = ['62' => 9];

    /** Country codes whose numbers drop a national trunk 0 after the code (Italy etc. keep it). */
    private const TRUNK_PREFIX = ['62'];

    /**
     * Foreign numbers need '+' or '00'. Without them a number is national for $defaultCountryCode: '0812…' and
     * '812…' give '+62812…'; one that already starts with the code ('62812…', '620812…') keeps it. A trunk 0
     * right after the default code is dropped ('+62 (0)812…'). Spaces, dashes, dots and parentheses are allowed;
     * anything else, or a result outside 8..15 digits / starting with 0, gives null.
     */
    public static function e164(string $number, string $defaultCountryCode = '62'): ?string
    {
        $number = trim($number);
        $cc = ltrim($defaultCountryCode, '+');
        if (! preg_match('/^\+?[0-9 ().\-]+$/', $number) || ! preg_match('/^[1-9]\d{0,2}$/', $cc)) {
            return null;
        }
        $digits = (string) preg_replace('/\D+/', '', $number);

        if (str_starts_with($number, '+')) {
            // international as given
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = $cc.substr($digits, 1);
        } elseif (! str_starts_with($digits, $cc)) {
            $digits = $cc.$digits;
        }

        if (in_array($cc, self::TRUNK_PREFIX, true) && str_starts_with($digits, $cc.'0')) {
            $digits = $cc.substr($digits, strlen($cc) + 1); // trunk prefix after the country code
        }
        if (str_starts_with($digits, $cc) && strlen($digits) - strlen($cc) < (self::MIN_NATIONAL[$cc] ?? 0)) {
            return null;
        }

        return preg_match('/^[1-9]\d{7,14}$/', $digits) ? '+'.$digits : null;
    }
}
