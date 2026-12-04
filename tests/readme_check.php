<?php
/**
 * README.md (in two places), the admin ReadMe page that shows it, the docs, the changelogs, and
 * what a release archive leaves out.
 *
 * README.md isn't a public file: the ReadMe button in Plugin Manager opens it through
 * admin/bot_triage_readme.php, behind the admin login, for superusers only (zencart/zencart#8031).
 */

require __DIR__ . '/_bootstrap.php';

$PLUGIN = bt_plugin_dir();
$ROOT = bt_repo_root();
$version = basename($PLUGIN);
$plain = ltrim($version, 'v');
$readme = (string)file_get_contents($PLUGIN . '/README.md');
$installer = (string)file_get_contents($PLUGIN . '/Installer/ScriptedInstaller.php');
preg_match_all("~\\\$key\('BOT_TRIAGE_[A-Z_]+', '([^']+)'~", $installer, $tm);
$titles = $tm[1];

section('README.md, in two places');
check('README.md is in the plugin, and no readme.html anywhere', is_file($PLUGIN . '/README.md') && !is_file($PLUGIN . '/readme.html') && !is_file($ROOT . '/readme.html'));
check('the repository-root README.md is byte-identical to the plugin\'s', is_file($ROOT . '/README.md') && md5_file($ROOT . '/README.md') === md5_file($PLUGIN . '/README.md'));
check('the top block has the agreed shape', strpos($readme, "# Bot Triage\n\nVersion $plain \u{00B7} Zen Cart 1.5.8 through 3.0.0 \u{00B7} PHP 7.4 through 8.5 \u{00B7} GPL v2 \u{00B7} by myZenCartZone.com (dbltoe)\n\n") === 0);
check('it has at least 10 sections', preg_match_all('~^## ~m', $readme) >= 10);
check('it ends with Changelog, Credits, then License', preg_match('~\n## Changelog\n.*\n## Credits\n.*\n## License\n\n[^#]+$~s', $readme) === 1);
check('it names the license: GPL version 2, with the GNU URL', strpos($readme, 'GNU General Public License, version 2 (https://www.gnu.org/licenses/old-licenses/gpl-2.0.html)') !== false);
check('it carries the copyright sentence', strpos($readme, "Copyright \u{00A9} 2026 myZenCartZone.com (dbltoe).") !== false);
check('it credits the network-list sources and their licenses', strpos($readme, 'X4BNet') !== false && strpos($readme, 'brianhama') !== false && strpos($readme, 'ipverse') !== false && substr_count($readme, 'MIT') >= 1 && strpos($readme, 'CC0') !== false);
check('it says how to open it once installed', strpos($readme, "Once it's installed, a superuser can open this guide from the **ReadMe** button in Plugin Manager.") !== false);
check('LF line endings, no tabs', strpos($readme, "\r") === false && strpos($readme, "\t") === false);
$missing = array_values(array_filter($titles, static function ($t) use ($readme) {
    return $t !== 'Human Check Key' && strpos($readme, '| ' . $t . ' |') === false;
}));
check('the settings table names every setting the installer makes (the key aside)' . ($missing ? ': ' . implode(', ', $missing) : ''), count($titles) === 30 && $missing === []);

section('only the Markdown the admin page renders');
check('no raw HTML', preg_match('~<(?!/?RequireAll>)/?[a-z][^>\n]*>~i', preg_replace('~`[^`\n]*`~', '', $readme)) === 0);
check('no [text](url) links and no images', preg_match('~\]\(|!\[~', $readme) === 0);
check('no nested lists', preg_match('~^[ \t]+(-|\d+\.)[ \t]~m', $readme) === 0);
check('no heading deeper than ###', preg_match('~^#{4,}~m', $readme) === 0);

section('the admin ReadMe page');
$page = (string)file_get_contents($PLUGIN . '/admin/bot_triage_readme.php');
$guard = strpos($page, "if (!defined('IS_ADMIN_FLAG'))");
$top = strpos($page, "require 'includes/application_top.php';");
check('404 guard, then application_top (the login check)', $guard !== false && $top !== false && $guard < $top);
check('superusers only, checked before anything is read', strpos($page, "if (!function_exists('zen_is_superuser') || !zen_is_superuser())") !== false && strpos($page, 'FILENAME_DENIED') !== false
    && strpos($page, 'zen_is_superuser()') > $top && strpos($page, 'zen_is_superuser()') < strpos($page, 'file_get_contents('));
foreach ([
    'HTML' => "header('Content-Type: text/html; charset=utf-8');",
    'nosniff' => "header('X-Content-Type-Options: nosniff');",
    'no framing' => "header('X-Frame-Options: DENY');",
    'a CSP with no scripts, no framing, sandboxed' => "header(\"Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'; sandbox allow-popups allow-popups-to-escape-sandbox\");",
    'no referrer' => "header('Referrer-Policy: no-referrer');",
    'no caching' => "header('Cache-Control: no-store, private');",
] as $what => $line) {
    check("it sends $what", strpos($page, $line) !== false);
}
check('it reads only the plugin\'s own README.md', strpos($page, "\$btrReadmeFile = dirname(__DIR__) . '/README.md';") !== false && substr_count($page, 'file_get_contents(') === 1);
check('it outputs only the escaped Markdown render', substr_count($page, 'echo ') === 1 && strpos($page, '<?php echo $btrReadmeHtml; ?>') !== false);
check('it has no script', stripos($page, '<script') === false);
check('it takes nothing from the request', preg_match('~\$_(GET|POST|REQUEST|COOKIE|SERVER|FILES)~', $page) === 0);
check('it isn\'t registered in admin_pages (reached by cmd, gated by its own superuser check)', strpos($installer, 'bot_triage_readme') === false);
check('it is the generated page (prefix btr), not a hand-made one', strpos($page, 'function btr_markdown_html(') !== false && strpos($page, 'function btr_markdown_inline(') !== false);

// The renderer itself: lift the functions out of the page and run them.
$a = strpos($page, "if (!function_exists('btr_markdown_html'))");
$b = strpos($page, '$btrReadmeFile');
eval(substr($page, $a, $b - $a));
$html = btr_markdown_html($readme);
check('the guide renders with every heading', substr_count($html, '<h1>') === 1 && substr_count($html, '<h2>') === preg_match_all('~^## ~m', $readme));
check('the settings render as a table, every row with three cells', substr_count($html, '<table>') === 1 && strpos($html, '<td>Enable Bot Triage?</td>') !== false
    && preg_match_all('~<tr>~', $html) === preg_match_all('~<tr>(<t([hd])(?: scope="col")?>.*?</t\2>){3}</tr>~', $html) && preg_match_all('~<tr>~', $html) === 30);
check('the lists render', substr_count($html, '<ol>') === 1 && substr_count($html, '<ul>') >= 4);
check('no Markdown left unrendered', strpos($html, '**') === false && strpos($html, '`') === false);
check('nothing in the render but the tags the renderer makes', preg_match('~<(?!/?(h[1-3]|p|ul|ol|li|blockquote|pre|code|table|thead|tbody|tr|th|td|strong|em|a|div|span)[ >])~', $html) === 0);
check('every link opens in a new window with no opener or referrer', preg_match_all('~<a ~', $html) >= 4
    && preg_match_all('~<a ~', $html) === preg_match_all('~<a href="https?://[^"]+" target="_blank" rel="noopener noreferrer">~', $html));

$evil = btr_markdown_html("# <script>alert(1)</script>\n\n<img src=x onerror=alert(1)> [x](javascript:alert(1))\n\n| <b>a</b> | `<i>` |\n| --- | --- |\n| \"onmouseover=\"x | javascript:alert(1) |\n\n```\n</code></pre><script>x</script>\n```\n");
check('markup in the file comes out escaped, never live', stripos($evil, '<script') === false && stripos($evil, '<img') === false && stripos($evil, '<b>') === false
    && stripos($evil, '<i>') === false && strpos($evil, 'href="javascript') === false && strpos($evil, '"onmouseover') === false);
preg_match_all('~https?://[^\s<>()"\']+~', $readme, $urls);
// The house Donations section's two links and the support thread (the manifest's own permalink),
// exactly; anything else must be GitHub or the GNU license.
$donate = ['https://myzencartzone.com/index.php?main_page=page&id=215', 'https://www.zen-cart.com/donate'];
$forumUrl = preg_match("~\\\$btForumUrl = '([^']*)';~", (string)file_get_contents($PLUGIN . '/manifest.php'), $fu) ? $fu[1] : '';
$hosts = array_values(array_unique(array_map(static function ($u) {
    return (string)parse_url($u, PHP_URL_HOST);
}, array_diff($urls[0], array_merge($donate, [$forumUrl])))));
sort($hosts);
check('it links only GitHub and the GNU license, plus the donation pages and the support thread (' . implode(', ', $hosts) . ')', $hosts === ['github.com', 'www.gnu.org']);
check('the Support section links the same forum thread as the Plugin Manager button', $forumUrl === ''
    || preg_match('~\n## Support\n\n[^\n]*\(' . preg_quote($forumUrl, '~') . '\)~', $readme) === 1);
check('the Donations section sits just above the Changelog, with both donation links', preg_match('~\n## Donations\n.*' . preg_quote($donate[0], '~') . '.*' . preg_quote($donate[1], '~') . '\n\n## Changelog\n~s', $readme) === 1);

section('accessibility (WCAG 2.2)');
check('every new-window link says so to screen readers', preg_match_all('~<a ~', $html) === substr_count($html, '<span class="sr"> (opens in a new window)</span></a>'));
check('column headings carry scope="col"', substr_count($html, '<th>') === 0 && substr_count($html, '<th scope="col">') === 3);
check('the table scrolls in a named, focusable region (not display:block on the table)', preg_match('~<div class="scroll" role="region" tabindex="0" aria-label="[^"]+"><table>~', $html) === 1
    && strpos($page, 'display:block') === false);
$codeBlocks = btr_markdown_html("```\nclosed\n```\n\n```\nleft open\n");
check('code blocks can be scrolled from the keyboard (closed and left open)', strpos($codeBlocks, '<pre>') === false && substr_count($codeBlocks, '<pre tabindex="0"><code>') === 2);
check('the table region is named after the heading above it (Settings)', preg_match('~<h2>Settings</h2>.*<div class="scroll" role="region" tabindex="0" aria-label="Settings"><table>~s', $html) === 1);
check('visible keyboard focus and a screen-reader-only class in the page style', strpos($page, ':focus-visible{outline:3px solid #0b3d91') !== false && strpos($page, '.sr{position:absolute;width:1px;height:1px;') !== false);
check('the page has a language, a title and a main landmark', strpos($page, '<html lang="en">') !== false && strpos($page, '<title>Bot Triage ReadMe</title>') !== false
    && strpos($page, '<main>') !== false);

section('the docs');
$docs = ['docs/INSTALL.md', 'docs/CONFIGURATION.md', 'docs/COMPATIBILITY.md', 'docs/CUSTOMIZING.md'];
$texts = ['README.md' => $readme, 'CHANGELOG.md' => (string)@file_get_contents($ROOT . '/CHANGELOG.md')];
foreach ($docs as $doc) {
    $texts[$doc] = (string)@file_get_contents($ROOT . '/' . $doc);
    check("$doc exists", $texts[$doc] !== '');
}
// The Library listing and forum-post drafts are kept out of the repo (local only), so a fresh clone
// has neither; when they're present they get the same wording checks as the docs.
foreach (['docs/PLUGIN_LIBRARY_LISTING.md', 'docs/SUPPORT_THREAD.md'] as $doc) {
    if (is_file($ROOT . '/' . $doc)) {
        $texts[$doc] = (string)file_get_contents($ROOT . '/' . $doc);
    }
}
$conf = $texts['docs/CONFIGURATION.md'];
$missing = array_values(array_filter($titles, static function ($t) use ($conf) {
    return strpos($conf, '| ' . $t . ' |') === false;
}));
check('CONFIGURATION.md documents every setting by its exact title' . ($missing ? ': ' . implode(', ', $missing) : ''), $missing === []);
preg_match_all('~^\| ([^|]+?) \| [^|]+ \| ~m', $conf, $rows);
$extra = array_values(array_diff(array_diff($rows[1], ['Setting', '---']), $titles));
check('and names no setting that doesn\'t exist' . ($extra ? ': ' . implode(', ', $extra) : ''), $extra === []);
foreach ($docs as $doc) {
    preg_match_all('~BotTriage/(v[0-9.]+)~', $texts[$doc], $m);
    check("$doc quotes only $version as the plugin folder", $m[1] === [] || array_unique($m[1]) === [$version]);
}
check('INSTALL.md installs this version', strpos($texts['docs/INSTALL.md'], "zc_plugins/BotTriage/$version/") !== false);
check('COMPATIBILITY.md says which releases ran in a real store', strpos($texts['docs/COMPATIBILITY.md'], 'Run in a real store') !== false);
preg_match_all("~'(BOT_TRIAGE_[A-Z_]+)' =>~", (string)file_get_contents($PLUGIN . '/catalog/includes/languages/english/extra_definitions/lang.bot_triage.php'), $lm);
$undoc = array_values(array_filter($lm[1], static function ($k) use ($texts) {
    return strpos($texts['docs/CUSTOMIZING.md'], '| ' . $k . ' |') === false;
}));
check('CUSTOMIZING.md lists every visitor-facing constant' . ($undoc ? ': ' . implode(', ', $undoc) : ''), count($lm[1]) === 12 && $undoc === []);

section('American English, plain register');
foreach (bt_shipped_php() as $rel => $text) {
    if (strpos($rel, 'shared/data/') !== 0) {
        $texts[$rel] = $text;
    }
}
$bad = [];
foreach ($texts as $name => $text) {
    if (preg_match_all('~\b(colour\w*|centre\w*|organis\w*|customis\w*|recognis\w*|behaviour\w*|licence\w*|catalogue\w*|grey|authoris\w*|cancelled|whilst|amongst|shall|in order to|utilis\w*|analys(e|ed|ing)\b)~i', $text, $m)) {
        $bad[] = $name . ': ' . implode(', ', array_unique($m[0]));
    }
}
check('no British spellings or stiff phrasing', $bad === []);
foreach ($bad as $line) {
    echo "          $line\n";
}
check('the readme uses contractions', preg_match_all("~\\b(doesn't|isn't|can't|won't|you'll|it's|don't|that's|you're|there's)\\b~", $readme) >= 5);

section('changelogs and the release archive');
$txt = (string)file_get_contents($PLUGIN . '/changelog.txt');
check('changelog.txt and CHANGELOG.md are the same text', $txt === $texts['CHANGELOG.md']);
check('both lead with this version', preg_match('~^## v?([0-9.]+)~m', $txt, $cv) === 1 && $cv[1] === $plain);
$attr = (string)file_get_contents($ROOT . '/.gitattributes');
foreach (['tests', 'spikes', 'tools', 'SCOPE.md', 'SPIKES.md', 'docs/PLUGIN_LIBRARY_LISTING.md', 'docs/SUPPORT_THREAD.md'] as $path) {
    check("a release archive leaves out $path", preg_match('~^' . preg_quote($path, '~') . '\s+export-ignore\s*$~m', $attr) === 1);
}
check('LF everywhere (eol=lf)', preg_match('~^\*\s+text=auto\s+eol=lf\s*$~m', $attr) === 1);

bt_done('readme and docs are complete');
