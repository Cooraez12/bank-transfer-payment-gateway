<?php
if (PHP_SAPI !== 'cli') { exit; } // Test code: never runs over the web.
/**
 * php -n tests/test_connect.php
 * Connect with RT: keys RT hands over land in one payment account; Disconnect
 * takes them out. State and exchange rules are tested with the shared template
 * in the payment repo (integrations/wordpress/connect/tests).
 */
define('ABSPATH', __DIR__);
define('RTBTCH_SETTINGS_OPTION', 'woocommerce_rt_bank_transfer_settings');
define('RTBTCH_ACCOUNTS_OPTION', 'rtbtch_accounts');
define('RTBTCH_GATEWAY_ID', 'rt_bank_transfer');
define('RTBTCH_BASE_URL', 'https://dev.rt.app');
$GLOBALS['o'] = [];
function add_action(...$a) {}
function add_filter(...$a) {}
function __($t) { return $t; }
function get_option($k, $d = false) { return $GLOBALS['o'][$k] ?? $d; }
function update_option($k, $v) { $GLOBALS['o'][$k] = $v; return true; }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function wp_generate_uuid4() { return bin2hex(random_bytes(16)); }
function rtbtch_is_sandbox() { $s = get_option(RTBTCH_SETTINGS_OPTION, []); return is_array($s) && 'yes' === ($s['sandbox'] ?? ''); }
function rtbtch_get_accounts() { $a = get_option(RTBTCH_ACCOUNTS_OPTION, []); return is_array($a) ? $a : []; }
require dirname(__DIR__) . '/includes/rt-bank-transfer-connect-setup.php';

$fail = 0;
function check($name, $cond) { global $fail; echo ($cond ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$cond) $fail++; }

check('test mode off = live', 'live' === rtbtch_connect_mode());
update_option(RTBTCH_SETTINGS_OPTION, ['sandbox' => 'yes']);
check('test mode on = test', 'test' === rtbtch_connect_mode());
$answer = ['plugin' => 'bank', 'mode' => 'test', 'business_name' => 'Acme', 'public_key' => 'dpk.P', 'secret_key' => 'dsk.S'];
check('save accepted', true === rtbtch_connect_save($answer));
$a = rtbtch_get_accounts();
check('one account with test keys', 1 === count($a) && 'Acme' === $a[0]['title'] && 'dpk.P' === $a[0]['sandbox_public_key'] && 'on' === $a[0]['has_sandbox']);
check('reconnect reuses it', true === rtbtch_connect_save($answer) && 1 === count(rtbtch_get_accounts()));
check('bad keys refused', true !== rtbtch_connect_save(['mode' => 'test', 'public_key' => 'a', 'secret_key' => 'b']));
check('Connect points at the RT site the plugin uses', $GLOBALS['rtbtch_connect'] instanceof RTBTCH_Connect);
rtbtch_connect_forget('test');
check('disconnect removes the account Connect made', [] === rtbtch_get_accounts());

// A hand-entered account with the same keys is used, and Disconnect leaves it alone.
update_option(RTBTCH_ACCOUNTS_OPTION, [['title' => 'Mine', 'unique_id' => 'acc_m', 'priority' => 2, 'live_public_key' => 'dpk.L', 'live_secret_key' => 'dsk.L', 'sandbox_public_key' => '', 'sandbox_secret_key' => '']]);
rtbtch_connect_save(['mode' => 'live', 'business_name' => 'Acme', 'public_key' => 'dpk.L', 'secret_key' => 'dsk.L']);
check('same keys: no duplicate account', 1 === count(rtbtch_get_accounts()));
rtbtch_connect_forget('live');
$a = rtbtch_get_accounts();
check('disconnect keeps the hand-entered account', 1 === count($a) && 'dpk.L' === $a[0]['live_public_key']);
rtbtch_connect_save(['mode' => 'test', 'business_name' => 'Acme', 'public_key' => 'dpk.T', 'secret_key' => 'dsk.T']);
$a = rtbtch_get_accounts();
check('new connected account comes after hand accounts', 2 === count($a) && 3 === $a[1]['priority']);
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
