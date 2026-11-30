<?php
declare(strict_types=1);

namespace Pase\Support;

/**
 * Skracanie dzienników (storage/cron.log, storage/app.log), które inaczej rosną bez końca:
 * cron co minutę dopisuje do cron.log każdą operację i odpowiedź API (na produkcji doszło do ~1 GB).
 *
 * Gdy plik przekroczy $maxBytes, zostaje tylko jego koniec (ostatnie ~$keepBytes, od pełnej linii).
 * Plik jest skracany w miejscu (ten sam i-węzeł), więc proces, który akurat dopisuje przez
 * „>> cron.log” (O_APPEND), dalej pisze na koniec skróconego pliku - nic się nie rozjeżdża.
 */
final class LogTrim
{
    public const MAX_BYTES  = 20 * 1024 * 1024;
    public const KEEP_BYTES = 5 * 1024 * 1024;

    /** @return int ile bajtów zwolniono (0 = nic nie trzeba było robić) */
    public static function trim(string $path, int $maxBytes = self::MAX_BYTES, int $keepBytes = self::KEEP_BYTES): int
    {
        clearstatcache(true, $path);
        $size = is_file($path) ? (int) @filesize($path) : 0;
        if ($size <= $maxBytes) {
            return 0;
        }
        $h = @fopen($path, 'r+');
        if ($h === false) {
            return 0;
        }
        try {
            if (!flock($h, LOCK_EX)) {
                return 0;
            }
            fseek($h, -min($keepBytes, $size), SEEK_END);
            $tail = (string) stream_get_contents($h);
            $nl = strpos($tail, "\n");
            $tail = $nl === false ? '' : substr($tail, $nl + 1);   // bez uciętej pierwszej linii
            $note = '[' . gmdate('Y-m-d H:i:s') . '] INFO dziennik skrócony: było ' . round($size / 1048576) . " MB, zostały ostatnie wpisy\n";
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, $note . $tail);
            fflush($h);
            flock($h, LOCK_UN);
            clearstatcache(true, $path);
            return max(0, $size - (int) @filesize($path));
        } finally {
            fclose($h);
        }
    }

    /** Wyczyść dziennik do zera (przycisk w System → Obciążenie serwera). */
    public static function clear(string $path): int
    {
        clearstatcache(true, $path);
        $size = is_file($path) ? (int) @filesize($path) : 0;
        if ($size === 0) {
            return 0;
        }
        $h = @fopen($path, 'r+');
        if ($h === false) {
            return 0;
        }
        ftruncate($h, 0);
        fclose($h);
        return $size;
    }
}
