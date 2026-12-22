<?php
/**
 * Bot Triage -- plugin manifest.
 *
 * The description is shown as HTML in Plugin Manager's side panel, so the ReadMe, Settings,
 * Forum Thread and GitHub buttons go here (house layout, as Cloudflare Turnstile's).
 *
 * Zen Cart 3.0.0 reads every manifest on every admin page, early, before admin access exists:
 * zen_is_superuser() is asked only once SUPERUSER_PROFILE is defined. The Settings button is read
 * from the admin page the installer registers (its gID differs per store); on 1.5.8 to 2.1 the
 * installer re-saves this description at Install, Upgrade and Uninstall.
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

$btReadmeUrl = 'index.php?cmd=bot_triage_readme';
$btShowReadme = true;
if (function_exists('zen_is_superuser') && defined('SUPERUSER_PROFILE')) {
    $btShowReadme = zen_is_superuser();
}
$btGithubUrl = 'https://github.com/dbltoe/Bot_Triage';

/** The Zen Cart forum support thread's opening-post permalink. Empty renders no button. */
$btForumUrl = 'https://www.zen-cart.com/threads/207533?page=1#post-1348209';

$btSettingsUrl = '';
if (defined('IS_ADMIN_FLAG') && IS_ADMIN_FLAG === true && defined('TABLE_ADMIN_PAGES')
    && isset($GLOBALS['db']) && is_object($GLOBALS['db'])) {
    $btPage = $GLOBALS['db']->Execute(
        "SELECT main_page, page_params FROM " . TABLE_ADMIN_PAGES . " WHERE page_key = 'configBotTriage' LIMIT 1"
    );
    if (!$btPage->EOF && defined($btPage->fields['main_page'])) {
        $btSettingsUrl = 'index.php?cmd=' . constant($btPage->fields['main_page']) . '&' . $btPage->fields['page_params'];
    }
}

$btButtonStyle = ' style="margin:0 4px 0 0;padding-left:8px;padding-right:8px"';
$btButton = static function ($url, $label, $newTab) use ($btButtonStyle) {
    return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"'
        . ($newTab ? ' target="_blank" rel="noopener noreferrer"' : '')
        . ' class="btn btn-primary" role="button"' . $btButtonStyle . '>' . $label . '</a>';
};

$btLinks =
    '<div style="margin:10px 0 0;padding:0 0 0 4px">'
    . ($btShowReadme ? $btButton($btReadmeUrl, 'ReadMe', true) : '')
    . ($btSettingsUrl !== '' ? $btButton($btSettingsUrl, 'Settings', false) : '')
    . ($btForumUrl !== '' ? $btButton($btForumUrl, 'Forum Thread', true) : '')
    . $btButton($btGithubUrl, 'GitHub', true)
    . '</div>';

return [
    'pluginVersion' => 'v1.1.4',
    'pluginName' => 'Bot Triage',
    'pluginDescription' =>
        'Stops fake-cart and flood bots before they cost your store a session: per-address rate limits and bans '
        . 'that run before Zen Cart starts a session, search engines exempt by their own published address lists, '
        . 'the real visitor address behind Cloudflare or another proxy, signup rules against bogus accounts, and an '
        . 'optional Cloudflare Turnstile human check instead of a hard block. Works on its own, or with AbuseIPDB and '
        . 'the free Cloudflare Turnstile plugin. Starts in Watch mode (records, refuses nothing) until you choose '
        . 'Enforce under Configuration &gt; Bot Triage.'
        . $btLinks,
    'pluginAuthor' => 'myZenCartZone.com (dbltoe)',
    'pluginId' => 3038, // the Plugins Library listing id
    'zcVersions' => ['v1.5.8', 'v2.0.0', 'v2.0.1', 'v2.0.2', 'v2.1.0', 'v2.1.1', 'v2.2.0', 'v2.2.1', 'v2.2.2', 'v2.2.3', 'v2.3.0', 'v3.0.0'],
    'changelog' => 'changelog.txt',
    'github_repo' => $btGithubUrl,
    'pluginGroups' => [],
];
