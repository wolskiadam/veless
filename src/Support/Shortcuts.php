<?php
declare(strict_types=1);

namespace Pase\Support;

use PDO;

/**
 * Skróty na ekranie głównym (lista zamówień): każdy użytkownik układa własne linki do
 * najczęściej używanych miejsc systemu (np. Odbiory kurierów, Produkcja, widok listy z filtrem).
 * Zapis per konto w user_layouts (view_key 'shortcuts'): {"items":[{"href":"...","label":"..."}]}.
 */
final class Shortcuts
{
    public const MAX = 24;
    public const LABEL_MAX = 40;
    private const VIEW_KEY = 'shortcuts';

    /**
     * Adres strony panelu (katalog public/admin) z opcjonalnym zapytaniem, albo null.
     * Przyjmuje też pełny adres skopiowany z przeglądarki - zostaje tylko plik i zapytanie,
     * więc skrót nie wyprowadzi poza panel.
     */
    public static function normalizeHref(string $href): ?string
    {
        $href = trim($href);
        if ($href === '' || strlen($href) > 500 || preg_match('/[\s"\'<>\\\\]/', $href)) {
            return null;
        }
        $parts = parse_url($href);
        if ($parts === false) {
            return null;
        }
        $file = basename((string) ($parts['path'] ?? ''));
        if (!preg_match('/^[a-z0-9_]+\.php$/', $file)) {
            return null;
        }
        // Pełny adres tylko z katalogu panelu (…/admin/plik.php) - nie z innej strony.
        if (isset($parts['scheme']) || isset($parts['host'])) {
            if (!in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                || !preg_match('#(^|/)admin/[a-z0-9_]+\.php$#', (string) ($parts['path'] ?? ''))) {
                return null;
            }
        } elseif (str_contains((string) ($parts['path'] ?? ''), '/')) {
            return null;
        }
        $query = (string) ($parts['query'] ?? '');
        parse_str($query, $q);
        unset($q['csrf'], $q['logout'], $q['setlang']);
        $query = http_build_query($q);
        return $file . ($query !== '' ? '?' . $query : '');
    }

    /** Nazwa skrótu: zwykły tekst bez emotikon, najwyżej LABEL_MAX znaków. */
    public static function normalizeLabel(string $label): string
    {
        $label = AdminMenu::plain(html_entity_decode(strip_tags($label), ENT_QUOTES, 'UTF-8'));
        $label = trim((string) preg_replace('/\s+/u', ' ', $label));
        return mb_substr($label, 0, self::LABEL_MAX);
    }

    /**
     * Lista skrótów po oczyszczeniu: poprawne adresy, bez powtórzeń, najwyżej MAX.
     * @param mixed $items
     * @return list<array{href:string,label:string}>
     */
    public static function sanitize(mixed $items): array
    {
        $out = [];
        $seen = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item)) { continue; }
            $href = self::normalizeHref((string) ($item['href'] ?? ''));
            if ($href === null || isset($seen[$href])) { continue; }
            $label = self::normalizeLabel((string) ($item['label'] ?? ''));
            if ($label === '') { $label = $href; }
            $seen[$href] = true;
            $out[] = ['href' => $href, 'label' => $label];
            if (count($out) >= self::MAX) { break; }
        }
        return $out;
    }

    /** @return list<array{href:string,label:string}> */
    public static function load(PDO $pdo, int $userId): array
    {
        try {
            $st = $pdo->prepare('SELECT layout FROM user_layouts WHERE user_id = ? AND view_key = ?');
            $st->execute([$userId, self::VIEW_KEY]);
            $raw = $st->fetchColumn();
        } catch (\Throwable) {
            return [];
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return self::sanitize(is_array($data) ? ($data['items'] ?? []) : []);
    }

    /** @return list<array{href:string,label:string}> zapisana (oczyszczona) lista */
    public static function save(PDO $pdo, int $userId, mixed $items): array
    {
        $clean = self::sanitize($items);
        // DELETE + INSERT zamiast ON DUPLICATE KEY - działa też na SQLite (testy).
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM user_layouts WHERE user_id = ? AND view_key = ?')->execute([$userId, self::VIEW_KEY]);
            $pdo->prepare('INSERT INTO user_layouts (user_id, view_key, layout) VALUES (?, ?, ?)')
                ->execute([$userId, self::VIEW_KEY, json_encode(['items' => $clean], JSON_UNESCAPED_UNICODE)]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $clean;
    }

    /**
     * Strony z menu do wyboru w oknie „Dodaj skrót”: zakładka → [nazwa, opis, adres].
     * Pozycje kanałów (Allegro, Erli…) mają nazwę kanału przed nazwą strony.
     * @param array<string,array{label:string,items:list<array<string,mixed>>}> $groups menu jak w nav.php
     * @return list<array{group:string,items:list<array{href:string,label:string,desc:string}>}>
     */
    public static function menuPages(array $groups): array
    {
        $plain = static fn(mixed $s): string => AdminMenu::plain(html_entity_decode(strip_tags((string) $s), ENT_QUOTES, 'UTF-8'));
        $out = [];
        foreach ($groups as $group) {
            $items = [];
            foreach ($group['items'] ?? [] as $item) {
                $list = isset($item['children']) ? $item['children'] : [$item];
                $prefix = isset($item['children']) ? $plain($item['label'] ?? '') : '';
                foreach ($list as $c) {
                    $href = self::normalizeHref((string) ($c['href'] ?? ''));
                    if ($href === null) { continue; }
                    $label = $plain($c['label'] ?? '');
                    $items[] = ['href' => $href, 'label' => $prefix !== '' ? $prefix . ': ' . $label : $label, 'desc' => $plain($c['desc'] ?? '')];
                }
            }
            if ($items) { $out[] = ['group' => $plain($group['label'] ?? ''), 'items' => $items]; }
        }
        return $out;
    }

    /**
     * Klucz strony do sprawdzenia dostępu: nazwa pliku, a dla stron rozszerzeń ext.php?page=….
     */
    public static function pageKey(string $href): string
    {
        $file = (string) strtok($href, '?');
        if ($file === 'ext.php') {
            parse_str((string) parse_url($href, PHP_URL_QUERY), $q);
            return 'ext.php?page=' . (is_string($q['page'] ?? null) ? $q['page'] : '');
        }
        return $file;
    }

    /**
     * Skróty, które użytkownik może otworzyć: strona, która jest w pełnym menu, musi być też
     * w jego menu (uprawnienia); strony spoza menu (np. karta zamówienia) pilnują dostępu same.
     * @param list<array{href:string,label:string}> $items
     * @param array<string,array<string,mixed>> $allGroups pełne menu (administrator)
     * @param array<string,array<string,mixed>> $userGroups menu użytkownika (przed układem administratora)
     * @return list<array{href:string,label:string}>
     */
    public static function visible(array $items, array $allGroups, array $userGroups): array
    {
        $keys = static function (array $groups): array {
            $k = [];
            foreach ($groups as $g) {
                foreach ($g['items'] ?? [] as $it) {
                    foreach (isset($it['children']) ? $it['children'] : [$it] as $c) {
                        if (isset($c['href'])) { $k[self::pageKey((string) $c['href'])] = true; }
                    }
                }
            }
            return $k;
        };
        $all = $keys($allGroups);
        $mine = $keys($userGroups);
        return array_values(array_filter($items, static function (array $s) use ($all, $mine): bool {
            $key = self::pageKey($s['href']);
            return !isset($all[$key]) || isset($mine[$key]);
        }));
    }
}
