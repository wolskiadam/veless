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
            $ic = (string) ($item['ic'] ?? '');
            $out[] = ['href' => $href, 'label' => $label] + (isset(self::ICONS[$ic]) ? ['ic' => $ic] : []);
            if (count($out) >= self::MAX) { break; }
        }
        return $out;
    }

    /** Ikony skrótów (obrys 24×24, jak reszta panelu). */
    private const ICONS = [
        'list'    => '<path d="M8 6h13M8 12h13M8 18h13"/><path d="M3 6h.01M3 12h.01M3 18h.01"/>',
        'box'     => '<path d="M21 8 12 3 3 8v8l9 5 9-5Z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'truck'   => '<path d="M3 6h11v10H3zM14 9h4l3 3v4h-7"/><circle cx="7" cy="17" r="2"/><circle cx="17" cy="17" r="2"/>',
        'users'   => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6 6 0 0 1 3.5 6"/>',
        'undo'    => '<path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-3"/>',
        'tag'     => '<path d="M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8Z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
        'pin'     => '<path d="M12 21s7-6.2 7-12a7 7 0 0 0-14 0c0 5.8 7 12 7 12Z"/><circle cx="12" cy="9" r="2.5"/>',
        'chart'   => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'flame'   => '<path d="M12 22a6 6 0 0 0 6-6c0-4-3-6-4-10-2 2-3 4-3 6-1-1-2-2-2-4-2 2-3 5-3 8a6 6 0 0 0 6 6Z"/>',
        'label'   => '<path d="M3 5h12l6 7-6 7H3Z"/><path d="M7 12h5"/>',
        'drop'    => '<path d="M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11Z"/>',
        'book'    => '<path d="M4 4h11a3 3 0 0 1 3 3v13H7a3 3 0 0 1-3-3Z"/><path d="M4 17a3 3 0 0 1 3-3h11"/>',
        'file'    => '<path d="M14 3H6v18h12V7Z"/><path d="M14 3v4h4M9 13h6M9 17h6"/>',
        'message' => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12Z"/>',
        'zap'     => '<path d="M13 2 4 14h7l-1 8 9-12h-7Z"/>',
        'sliders' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
        'printer' => '<path d="M6 9V3h12v6M6 17H4v-6h16v6h-2"/><path d="M6 14h12v7H6Z"/>',
        'mail'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'store'   => '<path d="M3 9l1.5-5h15L21 9M4 9v11h16V9M3 9h18"/><path d="M9 20v-6h6v6"/>',
        'clock'   => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'import'  => '<path d="M12 3v12M7 10l5 5 5-5M5 21h14"/>',
        'shield'  => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6Z"/><path d="m9 12 2 2 4-4"/>',
        'coins'   => '<circle cx="12" cy="12" r="9"/><path d="M15 9.5c-.5-1-1.6-1.5-3-1.5-1.7 0-3 .9-3 2s1.3 1.8 3 2 3 .9 3 2-1.3 2-3 2c-1.4 0-2.5-.5-3-1.5M12 6v12"/>',
        'plus'    => '<path d="M12 5v14M5 12h14"/>',
    ];

    /** Słowa w nazwie albo adresie → ikona (pierwsze trafienie wygrywa). */
    private const ICON_WORDS = [
        'flame' => ['produkc', 'świec', 'swiec'], 'label' => ['etykiet', 'clp', 'label'], 'drop' => ['zapach', 'olejk'],
        'book' => ['księgow', 'ksiegow', 'ksg'], 'file' => ['ksef', 'faktur', 'paragon', 'receipt', 'dokument', 'wfirma', 'invoice'],
        'message' => ['wiadomo', 'messenger', 'instagram', 'message', 'czat'], 'printer' => ['druk', 'print'], 'mail' => ['mail'],
        'truck' => ['wysł', 'wysył', 'wysyl', 'shipping', 'kurier', 'courier', 'inpost', 'przesył', 'odbior', 'dostaw'],
        'store' => ['allegro', 'erli', 'oferty', 'offer', 'vonhalsky', 'marketplace', 'sklep'],
        'coins' => ['płatn', 'platn', 'payu', 'koszt', 'cost', 'ceny', 'cennik'], 'users' => ['klient', 'customer', 'użytkown', 'users'],
        'chart' => ['statyst', 'statistic', 'raport'], 'zap' => ['automaty'], 'shield' => ['kontrol', 'bezpiecz', 'security'],
        'clock' => ['kolejk', 'queue', 'histori', 'history'], 'import' => ['import'], 'undo' => ['zwrot', 'return'],
        'pin' => ['lokaliz', 'location'], 'tag' => ['produkt', 'product'], 'box' => ['pakow', 'packing', 'magazyn', 'stan'],
        'sliders' => ['ustaw', 'settings', 'konfig', 'config', 'szablon', 'template'], 'list' => ['zamówie', 'zamowie', 'index.php', 'order'],
    ];

    /**
     * Ikona skrótu (gotowy HTML): wybrana przez użytkownika, inaczej z nazwy, potem z adresu strony;
     * bez dopasowania - inicjały nazwy.
     */
    public static function icon(string $href, string $label, string $ic = ''): string
    {
        $svg = static fn(string $k): string => self::svg($k);
        if (isset(self::ICONS[$ic])) { return $svg($ic); }
        foreach ([mb_strtolower($label), strtolower(rawurldecode($href))] as $text) {
            foreach (self::ICON_WORDS as $icon => $words) {
                foreach ($words as $w) {
                    if (str_contains($text, $w)) { return $svg($icon); }
                }
            }
        }
        $words = preg_split('/[\s:\-–]+/u', trim($label), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ini = count($words) > 1 ? mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1) : mb_substr($words[0] ?? '?', 0, 2);
        return '<span class="sc-ini" aria-hidden="true">' . htmlspecialchars(mb_strtoupper($ini), ENT_QUOTES, 'UTF-8') . '</span>';
    }

    private static function svg(string $k): string
    {
        return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . self::ICONS[$k] . '</svg>';
    }

    /** Wszystkie ikony do wyboru w trybie „Układaj”: nazwa → HTML. */
    public static function iconChoices(): array
    {
        $out = [];
        foreach (array_keys(self::ICONS) as $k) { $out[$k] = self::svg($k); }
        return $out;
    }

    /** Lista z ikonami (do strony i odpowiedzi zapisu). */
    public static function withIcons(array $items): array
    {
        return array_map(static fn(array $s): array => $s + ['icon' => self::icon($s['href'], $s['label'], (string) ($s['ic'] ?? ''))], $items);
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
                    $full = $prefix !== '' ? $prefix . ': ' . $label : $label;
                    $items[] = ['href' => $href, 'label' => $full, 'desc' => $plain($c['desc'] ?? ''), 'icon' => self::icon($href, $full)];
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
