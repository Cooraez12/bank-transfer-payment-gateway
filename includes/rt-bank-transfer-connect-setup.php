<?php
/**
 * Connect with RT for Bank transfer: one click puts the business's keys into a
 * payment account. class-bank-transfer-connect.php is generated from the RT
 * template (payment repo integrations/wordpress/connect); do not edit it here.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-bank-transfer-connect.php';

/** Test mode on = test keys. */
function rtbtch_connect_mode() {
	$settings = get_option( RTBTCH_SETTINGS_OPTION, [] );
	return is_array( $settings ) && 'yes' === ( $settings['sandbox'] ?? 'no' ) ? 'test' : 'live';
}

/**
 * Save the keys RT handed over into the payment account Connect made (or the
 * one already holding these keys). @return true|string
 */
function rtbtch_connect_save( array $answer ) {
	$mode   = 'live' === ( $answer['mode'] ?? '' ) ? 'live' : 'sandbox';
	$public = sanitize_text_field( (string) ( $answer['public_key'] ?? '' ) );
	$secret = sanitize_text_field( (string) ( $answer['secret_key'] ?? '' ) );
	if ( strpos( $public, 'dpk.' ) !== 0 || strpos( $secret, 'dsk.' ) !== 0 ) {
		return __( 'RT sent keys this plugin does not recognise. Update the plugin, then connect again.', 'rt-bank-transfer-checkout' );
	}
	$name     = sanitize_text_field( (string) ( $answer['business_name'] ?? '' ) );
	$accounts = rtbtch_get_accounts();
	$links    = get_option( 'rtbtch_connect_accounts', [] );
	$links    = is_array( $links ) ? $links : [];
	$index    = null;
	foreach ( $accounts as $i => $account ) {
		$same_id  = ! empty( $links[ $mode ] ) && ( $account['unique_id'] ?? '' ) === $links[ $mode ];
		$same_key = hash_equals( (string) ( $account[ $mode . '_public_key' ] ?? '' ), $public );
		if ( $same_id || $same_key ) {
			$index = $i;
			break;
		}
	}
	if ( null === $index ) {
		$accounts[] = [
			'title'              => '' !== $name ? $name : __( 'Main account', 'rt-bank-transfer-checkout' ),
			'priority'           => 1,
			'live_public_key'    => '',
			'live_secret_key'    => '',
			'sandbox_public_key' => '',
			'sandbox_secret_key' => '',
			'has_sandbox'        => 'off',
			'sandbox_status'     => 'inactive',
			'live_status'        => 'inactive',
			'unique_id'          => 'acc_' . wp_generate_uuid4(),
			'checkout_title'     => '',
			'checkout_subtitle'  => '',
		];
		$index = array_key_last( $accounts );
	}
	$accounts[ $index ][ $mode . '_public_key' ] = $public;
	$accounts[ $index ][ $mode . '_secret_key' ] = $secret;
	$accounts[ $index ][ $mode . '_status' ]     = 'unknown';
	if ( 'sandbox' === $mode ) {
		$accounts[ $index ]['has_sandbox'] = 'on';
	}
	update_option( RTBTCH_ACCOUNTS_OPTION, array_values( $accounts ), false );
	$links[ $mode ] = $accounts[ $index ]['unique_id'];
	update_option( 'rtbtch_connect_accounts', $links, false );
	// Ask RT straight away whether the account is approved, as Save does.
	if ( class_exists( 'RTBTCH_GATEWAY_Loader' ) ) {
		$loader = RTBTCH_GATEWAY_Loader::get_instance();
		if ( method_exists( $loader, 'handle_cron_event' ) ) {
			$loader->handle_cron_event();
		}
	}
	return true;
}

/** Disconnect: take this mode's keys out of the account Connect filled. */
function rtbtch_connect_forget( $mode ) {
	$mode  = 'live' === $mode ? 'live' : 'sandbox';
	$links = get_option( 'rtbtch_connect_accounts', [] );
	$id    = is_array( $links ) ? (string) ( $links[ $mode ] ?? '' ) : '';
	if ( '' === $id ) {
		return;
	}
	$accounts = [];
	foreach ( rtbtch_get_accounts() as $account ) {
		if ( ( $account['unique_id'] ?? '' ) === $id ) {
			$account[ $mode . '_public_key' ] = '';
			$account[ $mode . '_secret_key' ] = '';
			$account[ $mode . '_status' ]     = 'inactive';
			if ( 'sandbox' === $mode ) {
				$account['has_sandbox'] = 'off';
			}
			if ( '' === ( $account['live_public_key'] ?? '' ) && '' === ( $account['sandbox_public_key'] ?? '' ) ) {
				continue; // no keys left: the account goes
			}
		}
		$accounts[] = $account;
	}
	update_option( RTBTCH_ACCOUNTS_OPTION, $accounts, false );
	unset( $links[ $mode ] );
	update_option( 'rtbtch_connect_accounts', $links, false );
}

$GLOBALS['rtbtch_connect'] = new RTBTCH_Connect( [
	'plugin'  => 'bank',
	'section' => RTBTCH_GATEWAY_ID,
	'mode'    => 'rtbtch_connect_mode',
	'origin'  => static function () {
		return RTBTCH_BASE_URL; // the RT site this plugin already talks to
	},
	'save'    => 'rtbtch_connect_save',
	'forget'  => 'rtbtch_connect_forget',
] );
