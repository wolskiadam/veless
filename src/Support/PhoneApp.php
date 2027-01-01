<?php
declare(strict_types=1);

namespace Pase\Support;

use Pase\Repository\SettingsRepository;
use PDO;

/**
 * Nazwa panelu na ekranie głównym telefonu (Konfiguracja → Wygląd): podpowiadana przy
 * „Do ekranu początkowego” na iPhonie i „Zainstaluj aplikację” na Androidzie.
 * Jedno ustawienie na instalację; puste = nazwa produktu (AppVersion::brand()).
 */
final class PhoneApp
{
    public const SETTING = 'phone_app_name';
    public const MAX_LENGTH = 30;

    public static function name(?PDO $pdo): string
    {
        $own = $pdo !== null ? self::clean((string) (new SettingsRepository($pdo))->get(self::SETTING, '')) : '';
        return $own !== '' ? $own : AppVersion::brand();
    }

    /** Zapisuje nazwę (pusta = powrót do domyślnej) i zwraca tę, która teraz obowiązuje. */
    public static function save(PDO $pdo, string $name): string
    {
        (new SettingsRepository($pdo))->setMany([self::SETTING => self::clean($name)]);
        return self::name($pdo);
    }

    /** Jedna linia bez zbędnych odstępów, najwyżej MAX_LENGTH znaków. */
    public static function clean(string $name): string
    {
        $name = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $name));
        return trim(mb_substr($name, 0, self::MAX_LENGTH));
    }
}
