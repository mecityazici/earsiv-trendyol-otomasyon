<?php

declare(strict_types=1);

namespace Mlevent\Fatura\Utils;

class FormatValidator
{
    protected const FormatValidationPatterns = [
        'invoiceNumber' => '/^(GIB)[a-zA-Z0-9]{13}$/',
        'gtipCode'      => '/^[0-9]{12}$/',
        'date'          => '/^(0[1-9]|[12][0-9]|3[01])\/(0[1-9]|1[0-2])\/(\d{4})$/',
        'time'          => '/^(?:2[0-3]|[01][0-9]):[0-5][0-9]:[0-5][0-9]$/',
    ];

    /**
     * __callStatic
     *
     * @param  [type]  $name
     * @param  [type]  $args
     * @return boolean
     */
    public static function __callStatic($name, $args): bool
    {
        if (array_key_exists($name, self::FormatValidationPatterns)) {
            $matches = [];
            if (!preg_match(self::FormatValidationPatterns[$name], $args[0], $matches)) {
                return false;
            }

            // The regex validates d/m/Y; checkdate validates the calendar date.
            if ($name === 'date') {
                return checkdate((int) $matches[2], (int) $matches[1], (int) $matches[3]);
            }

            return true;
        }
        return false;
    }
}
