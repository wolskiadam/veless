<?php
declare(strict_types=1);

/**
 * Skróty na ekranie głównym (lista zamówień, index.php): własne linki użytkownika do najczęściej
 * używanych miejsc systemu, jako małe ikony w wierszu tytułu (nazwa w dymku po najechaniu).
 * Ten plik (dołączany PRZED header.php) przygotowuje dane i dopisuje pasek ikon do $PAGE_TITLE_SIDE;
 * okno „Dodaj skrót”, tryb „Układaj” i skrypt są w _shortcuts_panel.php (w treści strony).
 * Zapis: shortcuts_save.php → Support\Shortcuts (user_layouts, per konto).
 *
 * Wymaga: $pdo; opcjonalnie $scThisView = ['href' => ..., 'label' => ...] - bieżący widok listy z filtrami.
 */

use Pase\Repository\SettingsRepository;
use Pase\Support\AdminMenu;
use Pase\Support\Shortcuts;

/** @var PDO $pdo */
$scData = null;
$scUserId = currentUserId();
if ($scUserId === null) { return; }
$scItems = Shortcuts::load($pdo, $scUserId);
// Skróty do stron, do których konto straciło dostęp, nie są pokazywane, ale zostają w zapisie (wrócą z uprawnieniem).
$scUserGroups = AdminMenu::forCurrentUser();
$scVisibleHrefs = array_column(Shortcuts::visible($scItems, AdminMenu::build(true, true), $scUserGroups), 'href');
// Okno „Dodaj skrót” pokazuje strony tak jak menu (z układem administratora).
try {
    $scMenu = AdminMenu::applyLayout($scUserGroups, (new SettingsRepository($pdo))->get(AdminMenu::SETTING));
} catch (\Throwable) {
    $scMenu = $scUserGroups;
}
if (isset($scThisView)) { $scThisView['icon'] = Shortcuts::icon($scThisView['href'], $scThisView['label']); }
$scData = [
    'items' => array_map(static fn(array $s): array => $s + ['hidden' => !in_array($s['href'], $scVisibleHrefs, true)], Shortcuts::withIcons($scItems)),
    'pages' => Shortcuts::menuPages($scMenu),
    'thisView' => $scThisView ?? null,
    'max' => Shortcuts::MAX,
    'icons' => Shortcuts::iconChoices(),
];
$scShown = array_values(array_filter($scData['items'], static fn(array $s): bool => !$s['hidden']));
$scE = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
ob_start();
?>
<div class="shortcuts<?= $scShown ? '' : ' is-empty' ?>" id="shortcuts" role="navigation" aria-label="<?= $scE(t('sc.title')) ?>">
    <div class="sc-list" id="scList">
        <?php foreach ($scShown as $s): ?><a class="sc-chip" href="<?= $scE($s['href']) ?>" data-tip="<?= $scE($s['label']) ?>" aria-label="<?= $scE($s['label']) ?>"><?= $s['icon'] ?></a><?php endforeach; ?>
    </div>
    <button type="button" class="sc-tool sc-add" id="scAdd" data-tip="<?= $scE(t('sc.add')) ?>" aria-label="<?= $scE(t('sc.add')) ?>">
        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
    </button>
    <button type="button" class="sc-tool" id="scEdit" aria-pressed="false" data-tip="<?= $scE(t('sc.edit')) ?>" aria-label="<?= $scE(t('sc.edit')) ?>"<?= $scShown ? '' : ' hidden' ?>>
        <svg class="sc-ic-edit" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
        <span class="sc-tool-label"><?= $scE(t('sc.done')) ?></span>
    </button>
</div>
<?php
$PAGE_TITLE_SIDE = ($PAGE_TITLE_SIDE ?? '') . ob_get_clean();
