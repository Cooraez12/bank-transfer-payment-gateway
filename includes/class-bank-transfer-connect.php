<?php
/**
 * Connect with RT: one click instead of copying keys.
 *
 * SOURCE TEMPLATE. Each RT plugin ships its own copy with its own class name
 * and prefix (WordPress.org needs unique names, and all RT plugins can be
 * active together). Make a copy with integrations/wordpress/connect/make.sh;
 * never edit a copy by hand.
 *
 * Flow (reports/CONNECT-WITH-RT-DESIGN-20261201.md):
 * 1. "Connect with RT" (nonce, shop manager) makes a random state and a PKCE
 *    verifier, keeps them 10 minutes for this admin, and sends the browser to
 *    RT's "Connect <store> to RT?" screen with only the state and a hash.
 * 2. RT sends the browser back with a one-time code and the state.
 * 3. This store's SERVER swaps code + verifier for the keys. Keys never pass
 *    through a browser or a URL. The plugin saves them and shows
 *    "Connected to <business name>".
 */
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'RTBTCH_Connect' ) ) {
	final class RTBTCH_Connect {
		const TTL = 600;

		/** @var array<string,mixed> */
		private $c;

		/**
		 * @param array $config plugin (usdc|card|nft|bank|ff), section (WooCommerce section id),
		 *   mode (callable: 'test'|'live'), origin (callable mode => 'https://dev.rt.app'),
		 *   webhook (callable mode => URL or ''), save (callable answer => true|string),
		 *   forget (callable mode => void).
		 */
		public function __construct( array $config ) {
			$this->c = $config;
			add_action( 'admin_post_rtbtch_connect_start', array( $this, 'start' ) );
			add_action( 'admin_post_rtbtch_connect_return', array( $this, 'finish' ) );
			add_action( 'admin_post_rtbtch_disconnect', array( $this, 'disconnect' ) );
			add_action( 'admin_notices', array( $this, 'notice' ) );
		}

		/** What the plugin shows: the connection for the current mode, or null. */
		public function status( ?string $mode = null ): ?array {
			$all = get_option( 'rtbtch_connection', array() );
			$mode = $mode ?? $this->mode();
			return is_array( $all ) && isset( $all[ $mode ]['business_name'] ) ? $all[ $mode ] : null;
		}

		/** The settings-screen box: a big Connect button, or Connected + Disconnect. */
		public function box_html(): string {
			$mode = $this->mode();
			$connected = $this->status( $mode );
			$label = 'test' === $mode ? __( 'Test', 'rt-bank-transfer-checkout' ) : __( 'Live', 'rt-bank-transfer-checkout' );
			$out = '<div class="rt-connect" style="max-width:560px;padding:20px;border:1px solid #dcdcde;border-radius:12px;background:#fff;margin:8px 0 16px">';
			if ( $connected ) {
				$url = wp_nonce_url( admin_url( 'admin-post.php?action=rtbtch_disconnect' ), 'rtbtch_disconnect' );
				$out .= '<p style="margin:0 0 4px;font-size:16px;font-weight:600;color:#14532d">&#10003; ' . esc_html(
					/* translators: %s: business name */
					sprintf( __( 'Connected to %s', 'rt-bank-transfer-checkout' ), $connected['business_name'] )
				) . '</p>';
				$out .= '<p style="margin:0 0 14px;color:#50575e">' . esc_html(
					/* translators: %s: Test or Live */
					sprintf( __( '%s mode. Your keys were set up for you.', 'rt-bank-transfer-checkout' ), $label )
				) . '</p>';
				$out .= '<a class="button" href="' . esc_url( $url ) . '" onclick="return confirm(\'' . esc_js( __( 'Disconnect this store from RT? Customers will not be able to pay with it until you connect again.', 'rt-bank-transfer-checkout' ) ) . '\')">' . esc_html__( 'Disconnect', 'rt-bank-transfer-checkout' ) . '</a>';
			} else {
				$url = wp_nonce_url( admin_url( 'admin-post.php?action=rtbtch_connect_start' ), 'rtbtch_connect_start' );
				$out .= '<a class="rt-connect-button" href="' . esc_url( $url ) . '" style="display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 28px;border-radius:10px;background:#1D58DB;color:#fff;font-size:16px;font-weight:700;text-decoration:none">' . esc_html__( 'Connect with RT', 'rt-bank-transfer-checkout' ) . '</a>';
				$out .= '<p style="margin:12px 0 0;color:#50575e">' . esc_html(
					/* translators: %s: Test or Live */
					sprintf( __( 'Sign in to RT and press Connect. We set up your keys for you (%s mode). Nothing to copy.', 'rt-bank-transfer-checkout' ), $label )
				) . '</p>';
			}
			return $out . '</div>';
		}

		public function start(): void {
			$this->guard( 'rtbtch_connect_start' );
			$mode = $this->mode();
			$state = $this->random();
			$verifier = $this->random() . $this->random();
			set_transient( 'rtbtch_cs_' . hash( 'sha256', $state ), array(
				'user' => get_current_user_id(),
				'verifier' => $verifier,
				'mode' => $mode,
			), self::TTL );
			$challenge = hash( 'sha256', $verifier );
			$query = array(
				'plugin' => $this->c['plugin'],
				'store' => self::store_url(),
				'return' => admin_url( 'admin-post.php?action=rtbtch_connect_return' ),
				'state' => $state,
				'challenge' => $challenge,
				'mode' => $mode,
			);
			// The RT host is fixed by the plugin's own mode, never by the request.
			$origin = $this->origin( $mode );
			$host = (string) wp_parse_url( $origin, PHP_URL_HOST );
			add_filter( 'allowed_redirect_hosts', static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			} );
			wp_safe_redirect( $origin . '/connect-store?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
			exit;
		}

		public function finish(): void {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'Only a shop manager can connect this store.', 'rt-bank-transfer-checkout' ), 403 );
			}
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- RT returns here; the one-time state is the CSRF check.
			$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
			$code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
			// phpcs:enable
			$key = 'rtbtch_cs_' . hash( 'sha256', $state );
			$saved = '' === $state ? false : get_transient( $key );
			delete_transient( $key );
			if ( ! is_array( $saved ) || (int) $saved['user'] !== get_current_user_id() || '' === $code ) {
				$this->back( __( 'That connection link expired. Press Connect with RT again.', 'rt-bank-transfer-checkout' ) );
			}
			$mode = $saved['mode'];
			$webhook = isset( $this->c['webhook'] ) ? (string) call_user_func( $this->c['webhook'], $mode ) : '';
			$body = array(
				'code' => $code,
				'code_verifier' => $saved['verifier'],
				'store_url' => self::store_url(),
			);
			if ( '' !== $webhook ) {
				$body['webhook_url'] = $webhook;
			}
			$response = wp_safe_remote_post( $this->origin( $mode ) . '/payment-api/plugin-connect/exchange', array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body' => wp_json_encode( $body ),
				'timeout' => 20,
				'redirection' => 0,
				'limit_response_size' => 65536,
			) );
			$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$answer = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( 200 !== $status || ! is_array( $answer ) || ( $answer['plugin'] ?? '' ) !== $this->c['plugin'] ) {
				$said = is_array( $answer ) && isset( $answer['detail'] ) && is_string( $answer['detail'] ) ? $answer['detail'] : '';
				$this->back( '' !== $said ? $said : __( 'We could not reach RT to finish connecting. Press Connect with RT again.', 'rt-bank-transfer-checkout' ) );
			}
			if ( ( $answer['mode'] ?? '' ) !== $mode ) {
				$this->back( 'live' === $mode
					? __( 'This RT site only gives test keys. Turn on test mode in this plugin, then connect again.', 'rt-bank-transfer-checkout' )
					: __( 'This RT site only gives live keys. Turn off test mode in this plugin, then connect again.', 'rt-bank-transfer-checkout' ) );
			}
			$saved_ok = call_user_func( $this->c['save'], $answer );
			if ( true !== $saved_ok ) {
				$this->back( is_string( $saved_ok ) ? $saved_ok : __( 'The keys could not be saved. Press Connect with RT again.', 'rt-bank-transfer-checkout' ) );
			}
			$all = get_option( 'rtbtch_connection', array() );
			$all = is_array( $all ) ? $all : array();
			$all[ $mode ] = array(
				'business_name' => sanitize_text_field( (string) ( $answer['business_name'] ?? '' ) ),
				'connected_at' => time(),
			);
			update_option( 'rtbtch_connection', $all, false );
			$this->back( '', true );
		}

		public function disconnect(): void {
			$this->guard( 'rtbtch_disconnect' );
			$mode = $this->mode();
			call_user_func( $this->c['forget'], $mode );
			$all = get_option( 'rtbtch_connection', array() );
			if ( is_array( $all ) ) {
				unset( $all[ $mode ] );
				update_option( 'rtbtch_connection', $all, false );
			}
			$this->back( '', false, true );
		}

		public function notice(): void {
			$key = 'rtbtch_cn_' . get_current_user_id();
			$note = get_transient( $key );
			if ( ! is_array( $note ) ) {
				return;
			}
			delete_transient( $key );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $note['type'] ), esc_html( $note['text'] ) );
		}

		/** The store's own address: its home URL, or its origin when wp-admin lives elsewhere. */
		public static function store_url(): string {
			$home = untrailingslashit( home_url() );
			$admin = admin_url();
			if ( 0 === strpos( $admin, $home . '/' ) ) {
				return $home;
			}
			$parts = wp_parse_url( $home );
			return 'https://' . ( $parts['host'] ?? '' );
		}

		private function mode(): string {
			return 'live' === call_user_func( $this->c['mode'] ) ? 'live' : 'test';
		}

		private function origin( string $mode ): string {
			return untrailingslashit( (string) call_user_func( $this->c['origin'], $mode ) );
		}

		private function guard( string $action ): void {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'Only a shop manager can connect this store.', 'rt-bank-transfer-checkout' ), 403 );
			}
			check_admin_referer( $action );
		}

		private function random(): string {
			return bin2hex( random_bytes( 24 ) );
		}

		/** Back to the plugin's settings with one plain message. */
		private function back( string $error, bool $connected = false, bool $disconnected = false ): void {
			if ( $connected ) {
				$note = array( 'type' => 'success', 'text' => __( 'Connected to RT. You can take payments now.', 'rt-bank-transfer-checkout' ) );
			} elseif ( $disconnected ) {
				$note = array( 'type' => 'info', 'text' => __( 'Disconnected from RT. Connect again to take payments.', 'rt-bank-transfer-checkout' ) );
			} else {
				$note = array( 'type' => 'error', 'text' => $error );
			}
			set_transient( 'rtbtch_cn_' . get_current_user_id(), $note, 300 );
			wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . rawurlencode( $this->c['section'] ) ) );
			exit;
		}
	}
}
