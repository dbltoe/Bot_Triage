<?php
/**
 * Bot Triage -- admin page wording (Tools > Bot Triage).
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

return [
    'HEADING_TITLE' => 'Bot Triage',
    'BT_TAB_STATUS' => 'Status',
    'BT_TAB_ACTIVITY' => 'Activity',
    'BT_TAB_BANS' => 'Bans',
    'BT_TAB_LISTS' => 'Lists',
    'BT_TAB_SIGNUPS' => 'Signups',
    'BT_TAB_SUSPECTS' => 'Suspect Accounts',
    'BT_BUTTON_SETTINGS' => 'Settings',
    'BT_BUTTON_UNBAN' => 'Lift Ban',
    'BT_BUTTON_SAVE_LISTS' => 'Save Lists',
    'BT_BUTTON_EXPORT' => 'Export Selected',
    'BT_BUTTON_REMOVE' => 'Export and Remove Selected',
    'BT_CONFIRM_REMOVE' => 'Remove the selected accounts? A file listing them is saved first. This cannot be undone.',
    'BT_MODE_WATCH' => 'Watch mode: Bot Triage records what it would refuse and refuses nothing. Switch Mode to enforce in Settings when the Activity tab looks right.',
    'BT_MODE_ENFORCE' => 'Enforce mode: Bot Triage is refusing (or sending to the human check) for real.',
    'BT_MODE_OFF' => 'Bot Triage is switched off.',
    'BT_NONE' => 'Nothing to show.',
    'BT_SAVED_LISTS' => 'Lists saved.',
    'BT_SKIPPED_ENTRIES' => 'Not saved, because they aren\'t IP addresses or CIDR ranges: %s',
    'BT_UNBANNED' => 'Ban lifted: %s',
    'BT_BUTTON_WHITELIST_ME' => 'Add My Address to the Whitelist',
    'BT_WHITELIST_ME_HELP' => 'If the storefront turns you away, this lets your address through every check and lifts any ban on it.',
    'BT_ON_WHITELIST' => 'On the whitelist.',
    'BT_ON_MAINTENANCE_LIST' => 'On Zen Cart\'s Down For Maintenance (exclude this IP-Address) list, so Bot Triage never checks it.',
    'BT_MAINTENANCE_LIST_HELP' => 'Neither are the addresses in Configuration &gt; Website Maintenance &gt; Down For Maintenance (exclude this IP-Address).',
    'BT_WHITELISTED_ME' => 'Added %s to the whitelist, and lifted any ban on it.',
    'BT_ALREADY_WHITELISTED' => '%s is already on the whitelist.',
    'BT_NO_ADDRESS' => 'Bot Triage couldn\'t read your address, so nothing was added.',
    'BT_WHITELIST_ME_PROXY' => 'This is a proxy\'s address, not yours, so it can\'t be whitelisted: that would let everyone behind the proxy through. Set Proxy in Front of This Store in Settings first.',
    'BT_REMOVED' => '%d account(s) removed. Their details were saved first to %s.',
    'BT_EXPORTED' => 'Exported %d account(s) to %s.',
    'BT_NOTHING_SELECTED' => 'No accounts were selected.',
    'BT_HEADING_BLOCKS' => 'Blocked Countries and Networks',
    'BT_BLOCKS_INTRO' => 'Both lists start empty, and Bot Triage never blocks anything you haven\'t listed here. When you save, it downloads the address ranges of each listed country and network from ipverse (free, CC0, updated daily) and keeps them; Refresh downloads them again. The whitelist always wins, and search engines are never refused.',
    'BT_HEADING_COUNTRIES' => 'Countries',
    'BT_COUNTRIES_HELP' => 'Two-letter country codes, separated by commas. A country is matched by where its address ranges are registered, so a visitor using a VPN in another country isn\'t caught by country.',
    'BT_HEADING_NETWORKS' => 'Networks (AS Numbers)',
    'BT_NETWORKS_HELP' => 'A hosting company\'s or provider\'s public AS number (for example AS64500), separated by commas. Its name is shown after you save, so you can confirm it\'s the one you meant. To find a network\'s AS number, click one of its addresses on the Signups, Activity or Suspect Accounts tab (or look the address up at bgp.he.net) and copy the AS number shown, for example AS55821.',
    'BT_APPLIES_TO' => 'Applies To',
    'BT_SCOPE_SIGNUPS' => 'Signups Only',
    'BT_SCOPE_STOREWIDE' => 'Whole Storefront',
    'BT_BUTTON_SAVE_BLOCKS' => 'Save and Download',
    'BT_BUTTON_REFRESH_BLOCKS' => 'Refresh',
    'BT_REFRESH_HELP' => 'Downloads every listed country and network again, to pick up addresses they\'ve gained since.',
    'BT_COL_LISTED' => 'Listed',
    'BT_COL_NAME' => 'Name',
    'BT_COL_APPLIES' => 'Applies To',
    'BT_COL_RANGES' => 'Address Ranges',
    'BT_COL_DOWNLOADED' => 'Downloaded',
    'BT_NOT_DOWNLOADED' => 'not downloaded, so not blocked: check the code',
    'BT_SAVED_BLOCKS' => 'Blocked countries and networks saved.',
    'BT_REFRESHED_BLOCKS' => 'Blocked countries and networks downloaded again.',
    'BT_BLOCK_FAILED' => 'Could not download, so not blocked yet: %s',
    'BT_SKIPPED_CODES' => 'Not saved, because they aren\'t two-letter country codes or AS numbers: %s',

    // Read out by screen readers, not shown.
    'BT_TABS_LABEL' => 'Bot Triage Sections',
    'BT_NEW_WINDOW' => '(opens in a new window)',
    'BT_COL_ACTION' => 'Action',
    'BT_COL_SELECT' => 'Select',
    'BT_FOR' => 'for %s',
    'BT_SELECT_ACCOUNT' => 'Select account %d, %s',
    'BT_EDIT_CUSTOMER' => 'Edit customer',
    'BT_HTACCESS_NEW' => '.htaccess lines, Apache 2.4 form',
    'BT_HTACCESS_OLD' => '.htaccess lines, older form',

    // Status tab: the link to each plugin's Plugins Library page.
    'BT_LIBRARY_TEXT' => 'Plugins Library',
    'BT_LIBRARY_LINK' => '%s in the Plugins Library',

    // An address on the Activity, Signups and Suspect Accounts tabs: a link to Hurricane Electric's
    // free lookup page, which shows the network (AS number and owner) the address belongs to.
    'BT_LOOKUP_LINK' => 'Look up the network that owns %s',
    'BT_SIGNUPS_HELP' => 'Click an address to see the network it belongs to: its AS number and owner, which the Networks list on the Lists tab takes. Range is the block of neighboring addresses (an IPv4 /24 or IPv6 /48) that Signups per Network per Day counts.',
];
