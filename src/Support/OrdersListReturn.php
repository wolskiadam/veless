<?php
declare(strict_types=1);

namespace Pase\Support;

/**
 * „Powrót” z karty zamówienia do listy zamówień z tymi samymi filtrami.
 *
 * Lista (index.php i wyszukiwanie na żywo orders_search.php) zapamiętuje w sesji swoje
 * parametry z adresu: status (np. „Do realizacji” z paska), filtry, wyszukiwanie, stronę,
 * sortowanie, widok. Przyciski „Powrót” na karcie zamówienia prowadzą potem pod
 * index.php z tymi parametrami, zamiast pod gołe index.php (które czyściło filtr).
 */
final class OrdersListReturn
{
    private const SESSION_KEY = 'orders_list_query';
    private const MAX_LENGTH  = 2000;

    /** Zapamiętuje parametry listy z bieżącego żądania (zwykle $_GET). */
    public static function remember(array $get): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION[self::SESSION_KEY] = self::query($get);
    }

    /** Adres listy z ostatnio użytymi filtrami (albo samo index.php). */
    public static function url(string $base = 'index.php'): string
    {
        $query = (string) ($_SESSION[self::SESSION_KEY] ?? '');
        return $query === '' ? $base : $base . '?' . $query;
    }

    /** Czysty query string: tylko niepuste wartości tekstowe, bez tablic i śmieci. */
    public static function query(array $get): string
    {
        $keep = [];
        foreach ($get as $key => $value) {
            if (!is_string($key) || !preg_match('/^[a-z_][a-z0-9_]{0,40}$/i', $key)) {
                continue;
            }
            if (!is_string($value) && !is_int($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            $keep[$key] = $value;
        }
        $query = http_build_query($keep, '', '&', PHP_QUERY_RFC3986);
        return strlen($query) > self::MAX_LENGTH ? '' : $query;
    }
}
