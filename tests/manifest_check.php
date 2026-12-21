<?php
/**
 * manifest.php: the release identity and the Plugin Manager panel.
 *
 * Run with: not-installed (default) | settings
 *
 * "settings" is an admin read with the Configuration page registered (fake db), so the Settings
 * button is in the row. A constant can't be undefined, so it runs in its own process; the default
 * run starts it and folds its result into this one.
 */

require __DIR__ . '/_bootstrap.php';

$state = $argv[1] ?? 'not-installed';
if ($state === 'settings') {
    define('IS_ADMIN_FLAG', true);
    define('TABLE_ADMIN_PAGES', 'zen_admin_pages');
    define('FILENAME_CONFIGURATION', 'configuration');
    $db = new BtDb();
    $db->answers["page_key = 'configBotTriage'"] = [['main_page' => 'FILENAME_CONFIGURATION', 'page_params' => 'gID=106']];
    $GLOBALS['db'] = $db;
}

$PLUGIN = bt_plugin_dir();
$version = basename($PLUGIN);
$src = (string)file_get_contents($PLUGIN . '/manifest.php');
$manifest = require $PLUGIN . '/manifest.php';
$desc = $manifest['pluginDescription'];
preg_match("~\\\$btForumUrl = '([^']*)';~", $src, $fm);
$forumUrl = $fm[1] ?? null;

section("manifest shape (state: $state)");
foreach (['pluginVersion', 'pluginName', 'pluginDescription', 'pluginAuthor', 'pluginId', 'zcVersions', 'changelog', 'github_repo', 'pluginGroups'] as $key) {
    check("has $key", array_key_exists($key, $manifest));
}
check('pluginVersion matches the directory: ' . $version, $manifest['pluginVersion'] === $version);
check('pluginName is Bot Triage', $manifest['pluginName'] === 'Bot Triage');
check('changelog.txt exists and leads with this version', is_file($PLUGIN . '/' . $manifest['changelog'])
    && preg_match('~^## v?([0-9.]+)~m', (string)file_get_contents($PLUGIN . '/' . $manifest['changelog']), $cv) === 1 && 'v' . $cv[1] === $version);
check('declares 1.5.8 through 3.0.0', $manifest['zcVersions'] === ['v1.5.8', 'v2.0.0', 'v2.0.1', 'v2.0.2', 'v2.1.0', 'v2.1.1', 'v2.2.0', 'v2.2.1', 'v2.2.2', 'v2.2.3', 'v2.3.0', 'v3.0.0']);
check('author is the agreed string', $manifest['pluginAuthor'] === 'myZenCartZone.com (dbltoe)');
check('pluginId is a bare integer (the Library rewrites it)', is_int($manifest['pluginId']) && preg_match("~'pluginId' => \d+,~", $src) === 1);
check('no pluginGroups', $manifest['pluginGroups'] === []);

section('panel buttons');
check('ReadMe opens the admin readme page in its own window, not a public file',
    strpos($desc, '<a href="index.php?cmd=bot_triage_readme" target="_blank" rel="noopener noreferrer" class="btn btn-primary" role="button"') !== false
    && strpos($desc, 'readme.html') === false && strpos($desc, 'zc_plugins/') === false);
check('the page and the README.md it shows exist', is_file($PLUGIN . '/admin/bot_triage_readme.php') && is_file($PLUGIN . '/README.md') && !is_file($PLUGIN . '/readme.html'));
check('no version-specific path in the manifest', strpos($src, 'zc_plugins/BotTriage/v') === false && strpos($src, 'DIR_WS_CATALOG') === false);
check('the ReadMe button is for superusers, asked only once admin access exists',
    strpos($src, "\$btShowReadme = true;\nif (function_exists('zen_is_superuser') && defined('SUPERUSER_PROFILE')) {\n    \$btShowReadme = zen_is_superuser();\n}") !== false
    && strpos($src, "(\$btShowReadme ? \$btButton(\$btReadmeUrl, 'ReadMe', true) : '')") !== false);
check('GitHub button and github_repo agree', strpos($desc, 'href="' . $manifest['github_repo'] . '"') !== false && $manifest['github_repo'] === 'https://github.com/dbltoe/Bot_Triage');
if ($forumUrl === '') {
    check('no Forum Thread button while the thread doesn\'t exist', strpos($desc, 'Forum Thread') === false);
} else {
    check('Forum Thread button links an opening-post permalink', preg_match('~^https://www\.zen-cart\.com/threads/\d+\?page=1#post-\d+$~', (string)$forumUrl) === 1
        && strpos($desc, 'href="' . htmlspecialchars((string)$forumUrl, ENT_QUOTES, 'UTF-8') . '"') !== false);
}
$hasSettings = ($state === 'settings');
$hasForum = ($forumUrl !== '');
$expected = array_values(array_filter(['ReadMe', $hasSettings ? 'Settings' : null, $hasForum ? 'Forum Thread' : null, 'GitHub']));
check(count($expected) . ' buttons, all styled as core buttons', substr_count($desc, 'class="btn btn-primary" role="button"') === count($expected));
preg_match_all('~role="button"[^>]*>([^<]+)</a>~', $desc, $labels);
check('the row reads ' . implode(' | ', $labels[1]), $labels[1] === $expected);
check('one row, nothing block-level between the buttons', substr_count($desc, '<div') === 1 && preg_match('~</a><a~', $desc) === (count($expected) > 1 ? 1 : 0));
check('equal spacing and side padding on every button', strpos($desc, 'padding:0 0 0 4px') !== false
    && substr_count($desc, 'style="margin:0 4px 0 0;padding-left:8px;padding-right:8px"') === count($expected));
$newTabs = count($expected) - ($hasSettings ? 1 : 0);
check('the new-window buttons open safely', substr_count($desc, 'target="_blank" rel="noopener noreferrer"') === $newTabs && substr_count($desc, 'target="_blank"') === $newTabs);

section('the Settings button');
if ($hasSettings) {
    check('links relatively to this store\'s Configuration group, in the same tab', strpos($desc, 'href="index.php?cmd=configuration&amp;gID=106" class="btn btn-primary"') !== false);
    check('looked up by the installer\'s page key', count($db->matching("page_key = 'configBotTriage'")) === 1);
} else {
    check('absent when the page isn\'t registered or this isn\'t an admin read', strpos($desc, '>Settings<') === false);
}
check('the lookup is guarded (admin, admin_pages table, a database object)',
    strpos($src, "defined('IS_ADMIN_FLAG') && IS_ADMIN_FLAG === true && defined('TABLE_ADMIN_PAGES')") !== false
    && strpos($src, "isset(\$GLOBALS['db']) && is_object(\$GLOBALS['db'])") !== false);
check('the page key is the one the installer registers', strpos((string)file_get_contents($PLUGIN . '/Installer/ScriptedInstaller.php'), "'configBotTriage'") !== false);
check('the description says it starts in Watch mode', strpos($desc, 'Watch mode') !== false && strpos($desc, 'Configuration &gt; Bot Triage') !== false);

section('license');
$all = implode("\n", bt_shipped_php());
check('no zen-cart.com license URL anywhere (GNU URL only)', strpos($all, 'zen-cart.com/license') === false);
check('LICENSE is the GNU GPL version 2', strpos((string)file_get_contents(bt_repo_root() . '/LICENSE'), 'Version 2, June 1991') !== false);
$noHeader = [];
foreach (bt_shipped_php() as $rel => $text) {
    if (substr_count($text, '@license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0') !== 1) {
        $noHeader[] = $rel;
    }
}
check('every PHP file carries the GPL v2 @license line, once' . ($noHeader ? ': ' . implode(', ', $noHeader) : ''), $noHeader === []);
check('nothing shipped says GPL v3', preg_match('~gpl-3\.0|Public License,? (V|version )3(?![.\d])|GPL[ -]?v?3(?![.\d])~i', $all) === 0);

if ($state === 'not-installed') {
    $m = var_export($PLUGIN . '/manifest.php', true);
    check('a non-superuser sees no ReadMe button, and the rest of the row stays', trim(bt_child(
        "define('SUPERUSER_PROFILE', 1); function zen_is_superuser() { return false; } \$m = require $m;"
        . " echo (strpos(\$m['pluginDescription'], 'ReadMe') === false && strpos(\$m['pluginDescription'], '>GitHub</a>') !== false) ? 'hidden' : 'shown';"
    )) === 'hidden');
    check('a superuser sees it', trim(bt_child(
        "define('SUPERUSER_PROFILE', 1); function zen_is_superuser() { return true; } \$m = require $m;"
        . " echo strpos(\$m['pluginDescription'], 'href=\"index.php?cmd=bot_triage_readme\"') !== false ? 'shown' : 'hidden';"
    )) === 'shown');
    // Zen Cart 3.0.0 reads manifests early on every admin page, before SUPERUSER_PROFILE exists;
    // core's zen_is_superuser() would then die on the undefined constant.
    check('the manifest loads before admin access exists (3.0.0 reads it on every admin page)', trim(bt_child(
        "function zen_is_superuser() { return 1 === SUPERUSER_PROFILE; } \$m = require $m; echo strpos(\$m['pluginDescription'], '>ReadMe</a>') !== false ? 'loaded' : 'no button';"
    )) === 'loaded');
    bt_run_self(__FILE__, 'settings');
}

bt_done("manifest is consistent (state: $state)");
