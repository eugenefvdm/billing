<?php

namespace Eugenefvdm\Billing;

class ReturnUrl
{
    /**
     * A return or cancel target on this application, or null when it points elsewhere.
     */
    public static function target(mixed $candidate): ?string
    {
        if (! is_string($candidate) || $candidate === '') {
            return null;
        }

        $candidate = urldecode($candidate);

        if (preg_match('/[\r\n\t\\\\]/', $candidate) === 1) {
            return null;
        }

        if (str_starts_with($candidate, '/') && ! str_starts_with($candidate, '//')) {
            return $candidate;
        }

        $parts = parse_url($candidate);

        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        if (! in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower((string) $parts['host']);

        if (! in_array($host, self::allowedHosts(), true)) {
            return null;
        }

        return $candidate;
    }

    /**
     * @return list<string>
     */
    private static function allowedHosts(): array
    {
        $hosts = [];

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (is_string($appHost) && $appHost !== '') {
            $hosts[] = strtolower($appHost);
        }

        $requestHost = request()->getHost();

        if ($requestHost !== '') {
            $hosts[] = strtolower($requestHost);
        }

        return array_values(array_unique($hosts));
    }
}
