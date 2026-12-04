<?php

namespace Paymenter\Extensions\Gateways\Mpesa;

use App\Exceptions\DisplayException;

/**
 * Normalise a Kenyan mobile number to the 2547XXXXXXXX form Daraja expects.
 *
 * Customers write numbers five different ways (0712…, +254712…, 254 712 …,
 * 00254712…). Rejecting everything but one format produces support tickets, so
 * the accepted set is explicit and the rejection message says what to type.
 */
class PhoneNumber
{
    public static function normalise(string $input): string
    {
        $digits = preg_replace('/\D+/', '', $input);

        if (str_starts_with($digits, '00254')) {
            $digits = substr($digits, 2);
        }

        if (str_starts_with($digits, '0')) {
            $digits = '254' . substr($digits, 1);
        }

        if (str_starts_with($digits, '254') && strlen($digits) === 12) {
            $subscriber = substr($digits, 3);
            // Safaricom, Airtel and Telkom mobile ranges all start 7 or 1.
            if (preg_match('/^[17]\d{8}$/', $subscriber) === 1) {
                return $digits;
            }
        }

        throw new DisplayException(
            'Enter a valid Kenyan mobile number, for example 0712 345 678 or 254712345678.'
        );
    }

    /** Mask a number for display: 2547****678. */
    public static function mask(string $number): string
    {
        if (strlen($number) < 9) {
            return $number;
        }

        return substr($number, 0, 4) . '****' . substr($number, -3);
    }
}
