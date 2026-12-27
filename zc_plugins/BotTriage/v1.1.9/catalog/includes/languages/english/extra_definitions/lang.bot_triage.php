<?php
/**
 * Bot Triage -- visitor-facing wording. Zen Cart loads this array file normally for the signup,
 * Contact Us and cart messages; the gate (breakpoint 65, before languages load) reads it directly through
 * BotTriage::text().
 *
 * @package  BotTriage
 * @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
 */

return [
    'BOT_TRIAGE_REFUSED_TITLE' => 'Too Many Requests',
    'BOT_TRIAGE_REFUSED_TEXT' => 'This connection has sent too many requests in a short time. Please wait a few minutes and try again.',
    'BOT_TRIAGE_CHALLENGE_TITLE' => 'One Moment',
    'BOT_TRIAGE_CHALLENGE_TEXT' => "Please confirm you're a person, then you'll go straight on to the page you asked for.",
    'BOT_TRIAGE_CHALLENGE_BUTTON' => 'Continue',
    'BOT_TRIAGE_CART_LIMIT_LOGIN' => 'The number of different items in a guest cart is limited to %s. Please log in, or create an account, to add more.',
    'BOT_TRIAGE_SIGNUP_REFUSED' => "We couldn't create an account from this connection. If you're using a VPN or a hosting network, please turn it off and try again, or contact us.",
    'BOT_TRIAGE_NOT_AVAILABLE_TITLE' => 'Not Available',
    'BOT_TRIAGE_NOT_AVAILABLE_TEXT' => "This store isn't available from your location or network. If you think this is a mistake, please contact the store by email.",
    'BOT_TRIAGE_SIGNUP_BLOCKED' => "We can't create accounts from your location or network. If you think this is a mistake, please contact us.",
    'BOT_TRIAGE_SIGNUP_TOO_MANY' => 'Too many accounts have been created from this connection today. Please try again tomorrow, or contact us.',
    'BOT_TRIAGE_SIGNUP_RELOAD' => "We couldn't accept this form. Please reload the page, wait a moment, then fill it in and send it again. If this keeps happening, please contact us.",
    'BOT_TRIAGE_MESSAGE_TOO_MANY' => "Too many messages have been sent from this connection today, so this one wasn't sent. Please try again tomorrow, or contact us another way.",
];
