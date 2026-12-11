<?php

declare(strict_types=1);

namespace EugeneErg\GoogleInformalIcuI18nTranslator\Client\Exceptions;

/**
 * Google answered with a redirect instead of a translation: to its "unusual traffic" page (google.com/sorry), which
 * asks for a captcha, when too many requests came from the address — or, for a data centre, from the first one.
 */
final class RefusedException extends ClientException
{
    public static function redirectedTo(string $location): self
    {
        return str_contains($location, '/sorry')
            ? new self('Google refused the request: it asks for a captcha (google.com/sorry), as too many requests came '
                . 'from this address, or it takes the address for a data centre. Wait an hour or more, or put another '
                . 'provider first.')
            : new self('Google answered with a redirect instead of a translation' . ($location === '' ? '.' : ': ' . $location));
    }
}
