<?php
/**
 * Plugin Name:       Newsroom
 * Plugin URI:        https://github.com/rantbot/newsroom-wordpress
 * Description:       Run this site from your Newsroom. Articles you publish there show up here as posts, with their photo, section, and byline, and posts you write or edit here show up in the Newsroom, so both stay in sync.
 * Version:           1.7.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            High Desert Taste
 * License:           GPL-2.0-or-later
 * Text Domain:       newsroom-connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Newsroom_Connector {
	const OPTION  = 'newsroom_connector';
	// true while a request from the Newsroom is saving a post, so that save isn't sent back to it
	private static $receiving = false;
	const NS      = 'newsroom/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'application_password_is_api_request', array( __CLASS__, 'not_a_login' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_newsroom_connect', array( __CLASS__, 'start_connect' ) );
		add_action( 'admin_post_newsroom_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_newsroom_save', array( __CLASS__, 'save_settings' ) );
		add_filter( 'the_author', array( __CLASS__, 'byline' ) );
		add_filter( 'get_the_author_display_name', array( __CLASS__, 'byline' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_link' ) );
		add_action( 'save_post', array( __CLASS__, 'changed' ), 20, 2 );
		add_action( 'wp_trash_post', array( __CLASS__, 'trashed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'trashed' ) );
		// updates come from the plugin's GitHub releases and install on their own
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'update_info' ), 10, 3 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_action( 'wp', array( __CLASS__, 'quiet_audio' ) );
		// a way back to the Newsroom from anywhere in WordPress
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 35 );
		add_action( 'admin_menu', array( __CLASS__, 'open_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'open_newsroom' ) );
		add_action( 'admin_footer', array( __CLASS__, 'menu_new_tab' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
	}

	// The connected Newsroom's address, or nothing when this site isn't connected.
	private static function newsroom_url( $path = '' ) {
		$s = self::settings();
		if ( ! $s['secret'] || ! preg_match( '#^https://[^/]+$#', (string) $s['newsroom'] ) ) {
			return '';
		}
		return $s['newsroom'] . '/newsroom/' . ltrim( $path, '/' );
	}

	// The Newsroom article a post is linked to, for "Edit in Newsroom". Only posts of the types the
	// Newsroom keeps get one.
	private static function article_url( $post_id ) {
		$id = sanitize_key( (string) get_post_meta( (int) $post_id, '_newsroom_id', true ) );
		if ( $id ) {
			return self::newsroom_url( 'article/' . rawurlencode( $id ) );
		}
		// a post written here: the Newsroom finds the article it became, if it keeps posts like this
		$kept = (array) self::settings()['kept'];
		if ( $kept && ! has_category( $kept, (int) $post_id ) ) {
			return '';
		}
		$url = self::newsroom_url( 'from-wordpress/' . (int) $post_id );
		return $url ? add_query_arg( 'site', rawurlencode( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), $url ) : '';
	}

	public static function admin_bar( $bar ) {
		$url = self::newsroom_url();
		if ( ! $url || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$bar->add_node( array( 'id' => 'newsroom', 'title' => '<span class="ab-icon dashicons dashicons-welcome-write-blog" style="margin-top:2px"></span><span class="ab-label">Newsroom</span>', 'href' => esc_url( $url ), 'meta' => array( 'title' => 'Open the Newsroom', 'target' => '_blank', 'rel' => 'noopener' ) ) );
		$post_id = is_admin() ? ( isset( $_GET['post'] ) ? (int) $_GET['post'] : 0 ) : ( is_singular() ? get_queried_object_id() : 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$edit    = $post_id && in_array( get_post_type( $post_id ), self::types(), true ) && current_user_can( 'edit_post', $post_id ) ? self::article_url( $post_id ) : '';
		if ( $edit ) {
			$bar->add_node( array( 'id' => 'newsroom-edit', 'parent' => 'newsroom', 'title' => 'Edit this in the Newsroom', 'href' => esc_url( $edit ), 'meta' => array( 'target' => '_blank', 'rel' => 'noopener' ) ) );
		}
	}

	public static function open_menu() {
		if ( self::newsroom_url() ) {
			add_menu_page( 'Newsroom', 'Newsroom', 'edit_posts', 'newsroom-open', '__return_null', 'dashicons-welcome-write-blog', 3 );
		}
	}

	// The left menu's Newsroom item opens the Newsroom in a new tab, like the other Newsroom links.
	public static function menu_new_tab() {
		$url = self::newsroom_url();
		if ( ! $url || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		echo '<script>(function(){var a=document.querySelector("#toplevel_page_newsroom-open > a");if(a){a.href=' . wp_json_encode( esc_url_raw( $url ) ) . ';a.target="_blank";a.rel="noopener";}})();</script>';
	}

	// Without scripts, the left menu's Newsroom item goes straight there.
	public static function open_newsroom() {
		if ( 'newsroom-open' !== ( $_GET['page'] ?? '' ) || ! current_user_can( 'edit_posts' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$url = self::newsroom_url();
		if ( $url ) {
			wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- the connected Newsroom
			exit;
		}
	}

	public static function row_action( $actions, $post ) {
		$url = in_array( $post->post_type, self::types(), true ) && current_user_can( 'edit_post', $post->ID ) ? self::article_url( $post->ID ) : '';
		if ( $url ) {
			$actions['newsroom'] = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">Edit in Newsroom</a>';
		}
		return $actions;
	}

	// Leaves out "listen to this article" players on posts in the chosen categories (Obituaries, say).
	public static function quiet_audio() {
		$cats = array_filter( array_map( 'trim', explode( ',', (string) self::settings()['no_audio'] ) ) );
		if ( ! $cats || ! is_singular( 'post' ) || ! has_category( $cats, get_queried_object_id() ) ) {
			return;
		}
		$players = 'instaread|beyondwords|trinity|speechkit|ad-auris|audioeye-tts';
		add_filter(
			'script_loader_tag',
			function ( $tag, $handle, $src ) use ( $players ) {
				return preg_match( '#' . $players . '#i', $src . ' ' . $handle ) ? '' : $tag;
			},
			10,
			3
		);
		add_filter(
			'the_content',
			function ( $html ) use ( $players ) {
				return preg_replace( '#<iframe[^>]*(' . $players . ')[^>]*>\s*</iframe>#i', '', $html );
			},
			9999
		);
		add_action(
			'wp_head',
			function () {
				echo '<style id="newsroom-no-audio">[class*="instaread"],[class*="beyondwords"],[class*="trinity-tts"],[id*="beyondwords"],[id*="trinity"]{display:none!important}</style>';
			}
		);
		// a player added straight to the page, outside the post text, is taken out as the page is sent
		ob_start(
			function ( $page ) use ( $players ) {
				$page = preg_replace( '#<script[^>]*src=["\'][^"\']*(' . $players . ')[^"\']*["\'][^>]*>\s*</script>#i', '', $page );
				return preg_replace( '#<iframe[^>]*(' . $players . ')[^>]*>\s*</iframe>#i', '', $page );
			}
		);
	}

	const REPO = 'rantbot/newsroom-wordpress';

	private static function version() {
		$d = get_file_data( __FILE__, array( 'v' => 'Version' ) );
		return (string) $d['v'];
	}

	// The newest release on GitHub, checked at most every six hours.
	private static function latest() {
		$cached = get_site_transient( 'newsroom_latest_release' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$r    = wp_remote_get( 'https://api.github.com/repos/' . self::REPO . '/releases/latest', array( 'timeout' => 8, 'headers' => array( 'Accept' => 'application/vnd.github+json' ) ) );
		$out  = array();
		$body = is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
		if ( is_array( $body ) && ! empty( $body['tag_name'] ) ) {
			foreach ( (array) ( $body['assets'] ?? array() ) as $a ) {
				// only a zip published in this repo's own releases is ever installed
				if ( 'newsroom-connector.zip' === ( $a['name'] ?? '' ) && 0 === strpos( (string) ( $a['browser_download_url'] ?? '' ), 'https://github.com/' . self::REPO . '/releases/download/' ) ) {
					$out = array( 'version' => ltrim( (string) $body['tag_name'], 'v' ), 'package' => (string) $a['browser_download_url'], 'url' => (string) ( $body['html_url'] ?? '' ), 'notes' => (string) ( $body['body'] ?? '' ) );
				}
			}
		}
		set_site_transient( 'newsroom_latest_release', $out, $out ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $out;
	}

	public static function check_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$rel  = self::latest();
		$file = plugin_basename( __FILE__ );
		if ( $rel && version_compare( $rel['version'], self::version(), '>' ) ) {
			$transient->response[ $file ] = (object) array( 'slug' => 'newsroom-connector', 'plugin' => $file, 'new_version' => $rel['version'], 'package' => $rel['package'], 'url' => $rel['url'] );
		} elseif ( isset( $transient->no_update ) ) {
			$transient->no_update[ $file ] = (object) array( 'slug' => 'newsroom-connector', 'plugin' => $file, 'new_version' => self::version(), 'url' => 'https://github.com/' . self::REPO );
		}
		return $transient;
	}

	public static function update_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || 'newsroom-connector' !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$rel = self::latest();
		return (object) array(
			'name'          => 'Newsroom',
			'slug'          => 'newsroom-connector',
			'version'       => $rel['version'] ?? self::version(),
			'download_link' => $rel['package'] ?? '',
			'homepage'      => 'https://github.com/' . self::REPO,
			'sections'      => array( 'description' => 'Run this site from your Newsroom.', 'changelog' => esc_html( $rel['notes'] ?? '' ) ),
		);
	}

	public static function auto_update( $update, $item ) {
		return isset( $item->plugin ) && plugin_basename( __FILE__ ) === $item->plugin ? true : $update;
	}

	public static function settings() {
		return wp_parse_args(
			get_option( self::OPTION, array() ),
			array(
				'newsroom'  => '',
				'secret'    => '',
				'site_id'   => '',
				'connected' => 0,
				'author'    => 0,
				'last'      => 0,
				'no_audio'  => '',
				'kept'      => array(),
			)
		);
	}

	private static function update( $changes ) {
		update_option( self::OPTION, array_merge( self::settings(), $changes ), false );
	}

	// A staging site behind a password prompt gets that login on every request from the Newsroom.
	// WordPress would otherwise try it as a WordPress application password and refuse the request.
	// The Newsroom's own routes are checked by their signature instead, so they skip that.
	public static function not_a_login( $is_api ) {
		$route = isset( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( 0 === strpos( $route, '/' . self::NS . '/' ) || false !== strpos( $uri, '/wp-json/' . self::NS . '/' ) ) {
			return false;
		}
		return $is_api;
	}

	/* ---------- REST routes the Newsroom calls ---------- */

	public static function routes() {
		register_rest_route( self::NS, '/pair', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'pair' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( self::NS, '/ping', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'ping' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/posts', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'upsert' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/unpublish', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'unpublish' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/list', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'list_posts' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/authors', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'authors' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/categories', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'categories' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/post-types', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'post_types' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/health', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'health' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/fix', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'fix' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/disconnect', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'remote_disconnect' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
	}

	// Every call after pairing is signed with the shared secret: HMAC-SHA256 of
	// "timestamp.route.body", so a signed request only works for the one action it was signed for.
	// Each signature works once, and only for five minutes.
	public static function signed( WP_REST_Request $request ) {
		$s   = self::settings();
		$ts  = (int) $request->get_header( 'x_newsroom_timestamp' );
		$sig = strtolower( (string) $request->get_header( 'x_newsroom_signature_v2' ) );
		if ( ! $s['secret'] || ! $ts || ! preg_match( '/^[0-9a-f]{64}$/', $sig ) || abs( time() - $ts ) > 300 ) {
			return new WP_Error( 'newsroom_unsigned', 'This site isn’t connected to that Newsroom, or the request is too old.', array( 'status' => 401 ) );
		}
		$expected = hash_hmac( 'sha256', $ts . '.' . $request->get_route() . '.' . $request->get_body(), $s['secret'] );
		if ( ! hash_equals( $expected, $sig ) ) {
			return new WP_Error( 'newsroom_bad_signature', 'The request wasn’t signed by the connected Newsroom.', array( 'status' => 401 ) );
		}
		$seen = 'newsroom_seen_' . substr( $sig, 0, 40 );
		if ( get_transient( $seen ) ) {
			return new WP_Error( 'newsroom_replay', 'That request was already received.', array( 'status' => 401 ) );
		}
		set_transient( $seen, 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	// Pairing: the Newsroom sends back the one-time code this site made when the editor clicked Connect.
	public static function pair( WP_REST_Request $request ) {
		$nonce    = preg_replace( '/[^A-Za-z0-9]/', '', (string) $request->get_param( 'nonce' ) );
		$secret   = (string) $request->get_param( 'secret' );
		$newsroom = esc_url_raw( (string) $request->get_param( 'newsroom' ) );
		$expected = $nonce ? get_transient( 'newsroom_pair_' . $nonce ) : false;
		if ( ! $expected || ! hash_equals( (string) $expected, untrailingslashit( $newsroom ) ) ) {
			return new WP_Error( 'newsroom_pair', 'That connection code expired or came from a different Newsroom. Click Connect in WordPress again.', array( 'status' => 403 ) );
		}
		if ( strlen( $secret ) < 40 ) {
			return new WP_Error( 'newsroom_pair', 'Bad connection secret.', array( 'status' => 400 ) );
		}
		delete_transient( 'newsroom_pair_' . $nonce );
		self::update(
			array(
				'newsroom'  => untrailingslashit( $newsroom ),
				'secret'    => $secret,
				'site_id'   => sanitize_key( (string) $request->get_param( 'site_id' ) ),
				'connected' => time(),
			)
		);
		return array_merge( array( 'ok' => true ), self::info() );
	}

	private static function info() {
		return array(
			'name'      => get_bloginfo( 'name' ),
			'url'       => home_url( '/' ),
			'wordpress' => get_bloginfo( 'version' ),
			'plugin'    => self::version(),
		);
	}

	public static function ping() {
		return array_merge( array( 'ok' => true ), self::info() );
	}

	/* ---------- Fixes ---------- */

	// Small fixes someone can press a button for in the Newsroom. Only what's written here can run,
	// each is harmless to repeat, and none changes posts, settings, or anyone's account.
	public static function fix( WP_REST_Request $request ) {
		if ( 'cache' !== $request->get_param( 'what' ) || ! self::cache_plugin() ) {
			return new WP_Error( 'newsroom_fix', 'This site can’t do that from the Newsroom.', array( 'status' => 400 ) );
		}
		// rebuilding every saved page takes some work, so not over and over
		if ( get_transient( 'newsroom_cache_cleared' ) ) {
			return array( 'ok' => true, 'message' => 'The saved pages were just cleared, so there’s nothing more to clear. Give it a few minutes.' );
		}
		set_transient( 'newsroom_cache_cleared', 1, 10 * MINUTE_IN_SECONDS );
		switch ( self::cache_plugin() ) {
			case 'rocket':
				rocket_clean_domain();
				break;
			case 'super':
				wp_cache_clear_cache();
				break;
			case 'w3':
				w3tc_flush_posts();
				break;
			case 'litespeed':
				do_action( 'litespeed_purge_all' );
				break;
		}
		return array( 'ok' => true, 'message' => 'Done. Readers will see fresh pages within about five minutes.' );
	}

	// The plugin that keeps saved copies of this site's pages, if it's one this knows how to ask.
	private static function cache_plugin() {
		if ( function_exists( 'rocket_clean_domain' ) ) {
			return 'rocket';
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			return 'super';
		}
		if ( function_exists( 'w3tc_flush_posts' ) ) {
			return 'w3';
		}
		return defined( 'LSCWP_V' ) ? 'litespeed' : '';
	}

	/* ---------- Health report ---------- */

	// How the site is doing, for the Newsroom's Site screen. It only reads. It sends counts, dates,
	// and plugin names, never anything about a subscriber.
	public static function health( WP_REST_Request $request ) {
		global $wpdb;
		return array_merge(
			array( 'ok' => true ),
			self::info(),
			array(
				'time'     => gmdate( 'c' ),
				'timezone' => wp_timezone_string(),
				'php'      => PHP_VERSION,
				'database' => '1' === (string) self::quiet_var( 'SELECT 1' ) ? $wpdb->db_version() : null,
				'disk'     => self::health_disk(),
				'tasks'    => self::health_tasks(),
				'updates'  => self::health_updates(),
				'watch'    => self::health_watch( $request->get_param( 'watch' ) ),
				'payments' => self::health_payments(),
				'backup'   => self::health_backup(),
				'fixes'    => self::cache_plugin() ? array( 'cache' ) : array(),
			)
		);
	}

	// One value from the database. A missing table or column gives null instead of an error on the page.
	private static function quiet_var( $sql ) {
		global $wpdb;
		$was   = $wpdb->suppress_errors( true );
		$value = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( $was );
		return $value;
	}

	// Null when the host doesn't let PHP ask.
	private static function health_disk() {
		$free  = function_exists( 'disk_free_space' ) ? @disk_free_space( ABSPATH ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$total = function_exists( 'disk_total_space' ) ? @disk_total_space( ABSPATH ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $free || ! $total ) {
			return null;
		}
		return array( 'used' => (int) round( 100 - $free / $total * 100 ), 'free' => (int) $free, 'total' => (int) $total );
	}

	// When the last good backup finished. UpdraftPlus keeps its own record. A server with its own backup
	// job can write the time to one small file when it succeeds (date +%s), and only that number is read.
	private static function health_backup() {
		$last    = 0;
		// UpdraftPlus leaves its last-backup setting behind when it's removed, so only trust it while it's running
		$updraft = class_exists( 'UpdraftPlus' ) ? get_option( 'updraft_last_backup' ) : null;
		if ( is_array( $updraft ) && ! empty( $updraft['success'] ) ) {
			$last = (int) ( $updraft['backup_time'] ?? 0 );
		}
		$file = defined( 'NEWSROOM_BACKUP_FILE' ) ? NEWSROOM_BACKUP_FILE : '/var/log/newsroom-backup.log';
		$text = @is_readable( $file ) ? @file_get_contents( $file, false, null, 0, 32 ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( preg_match( '/^\s*(\d{10})\s*$/', (string) $text, $m ) && (int) $m[1] <= time() + HOUR_IN_SECONDS ) {
			$last = max( $last, (int) $m[1] );
		}
		// a server's own nightly job may keep a plain log instead (SCDN's database backup writes /var/log/scdn-db-backup.log).
		// If WordPress can read it and its last line doesn't report a failure, the time it was written is the last backup.
		$logs = defined( 'NEWSROOM_BACKUP_LOGS' ) ? (array) NEWSROOM_BACKUP_LOGS : array( '/var/log/scdn-db-backup.log' );
		foreach ( $logs as $log ) {
			if ( ! @is_readable( $log ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				continue;
			}
			$size = (int) @filesize( $log ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$tail = (string) @file_get_contents( $log, false, null, max( 0, $size - 2048 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$rows = array_values( array_filter( array_map( 'trim', explode( "\n", $tail ) ) ) );
			$end  = $rows ? end( $rows ) : '';
			$when = (int) @filemtime( $log ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( '' !== $end && ! preg_match( '/error|fail|denied|refused|cannot|could not|not found/i', $end ) && $when <= time() + HOUR_IN_SECONDS ) {
				$last = max( $last, $when );
			}
		}
		return $last ? array( 'last' => $last ) : null;
	}

	// WordPress's own scheduled tasks that should have run by now, and how late the oldest is, in seconds.
	private static function health_tasks() {
		$late   = 0;
		$oldest = 0;
		foreach ( (array) _get_cron_array() as $ts => $hooks ) {
			$behind = time() - (int) $ts;
			if ( is_array( $hooks ) && $behind > 15 * MINUTE_IN_SECONDS ) {
				$late  += count( $hooks );
				$oldest = max( $oldest, $behind );
			}
		}
		return array( 'late' => $late, 'oldest' => $oldest );
	}

	// Updates WordPress already knows about. This never goes looking for new ones.
	private static function health_updates() {
		$plugins = array();
		$known   = get_site_transient( 'update_plugins' );
		foreach ( (array) ( $known->response ?? array() ) as $file => $u ) {
			$path      = WP_PLUGIN_DIR . '/' . $file;
			$data      = is_file( $path ) ? get_file_data( $path, array( 'name' => 'Plugin Name', 'version' => 'Version' ) ) : array();
			$plugins[] = array( 'name' => (string) ( $data['name'] ?? '' ) ?: dirname( $file ), 'from' => (string) ( $data['version'] ?? '' ), 'to' => (string) ( ( (object) $u )->new_version ?? '' ) );
		}
		$themes = get_site_transient( 'update_themes' );
		$core   = '';
		foreach ( (array) ( get_site_transient( 'update_core' )->updates ?? array() ) as $u ) {
			if ( 'upgrade' === ( $u->response ?? '' ) ) {
				$core = (string) ( $u->current ?? '' );
				break;
			}
		}
		return array( 'wordpress' => $core, 'plugins' => $plugins, 'themes' => count( (array) ( $themes->response ?? array() ) ) );
	}

	// Posts that should keep coming, like a daily roundup. The Newsroom names each one by words in its
	// headline, a category, or both, and gets back when each was published over the last 45 days.
	private static function health_watch( $items ) {
		global $wpdb;
		$out = array();
		foreach ( array_slice( is_array( $items ) ? $items : array(), 0, 10 ) as $item ) {
			$id       = sanitize_key( (string) ( $item['id'] ?? '' ) );
			$headline = trim( sanitize_text_field( (string) ( $item['headline'] ?? '' ) ) );
			$category = trim( sanitize_text_field( (string) ( $item['category'] ?? '' ) ) );
			if ( ! $id || ( ! $headline && ! $category ) ) {
				continue;
			}
			$join  = '';
			$where = $wpdb->prepare( "p.post_type = 'post' AND p.post_status = 'publish' AND p.post_date >= %s", gmdate( 'Y-m-d H:i:s', time() - 45 * DAY_IN_SECONDS ) );
			if ( $headline ) {
				$where .= $wpdb->prepare( ' AND p.post_title LIKE %s', '%' . $wpdb->esc_like( $headline ) . '%' );
			}
			if ( $category ) {
				$cat = get_category_by_slug( sanitize_title( $category ) ) ?: get_term_by( 'name', $category, 'category' );
				if ( ! $cat ) {
					$out[ $id ] = array( 'error' => 'category' );
					continue;
				}
				$join = $wpdb->prepare( " INNER JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID AND r.term_taxonomy_id = %d", $cat->term_taxonomy_id );
			}
			$dates      = $wpdb->get_col( "SELECT p.post_date_gmt FROM {$wpdb->posts} p{$join} WHERE {$where} ORDER BY p.post_date DESC LIMIT 100" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ $id ] = array(
				'published' => array_map(
					function ( $d ) {
						return str_replace( ' ', 'T', $d ) . 'Z';
					},
					$dates
				),
			);
		}
		return (object) $out;
	}

	// MemberPress payments, as counts. Null on a site without MemberPress.
	private static function health_payments() {
		global $wpdb;
		$t = $wpdb->prefix . 'mepr_transactions';
		if ( self::quiet_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) !== $t ) {
			return null;
		}
		$was  = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(created_at) AS day, SUM(status = 'complete') AS paid, SUM(status = 'failed') AS failed FROM {$t} WHERE created_at >= %s AND total > 0 AND status IN ('complete','failed') GROUP BY DATE(created_at) ORDER BY day", gmdate( 'Y-m-d 00:00:00', time() - 45 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$bad  = $wpdb->last_error;
		$wpdb->suppress_errors( $was );
		// MemberPress changed its tables, so say that instead of looking like nobody is paying
		if ( $bad ) {
			return array( 'error' => 'memberpress' );
		}
		$last = self::quiet_var( "SELECT MAX(created_at) FROM {$t} WHERE status = 'complete' AND total > 0" );
		// people whose card failed this week and who haven't paid since, each counted once
		$failing = self::quiet_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT f.user_id) FROM {$t} f WHERE f.status = 'failed' AND f.created_at >= %s AND NOT EXISTS (SELECT 1 FROM {$t} c WHERE c.user_id = f.user_id AND c.status = 'complete' AND c.created_at > f.created_at)", // phpcs:ignore WordPress.DB.PreparedSQL
				gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS )
			)
		);
		return array(
			'last_paid'     => $last ? str_replace( ' ', 'T', $last ) . 'Z' : null,
			'cards_failing' => null === $failing ? null : (int) $failing,
			'days'          => array_map(
				function ( $r ) {
					return array( 'day' => $r->day, 'paid' => (int) $r->paid, 'failed' => (int) $r->failed );
				},
				(array) $rows
			),
		);
	}

	public static function remote_disconnect() {
		self::update( array( 'secret' => '', 'connected' => 0 ) );
		return array( 'ok' => true );
	}

	// Posts, plus any public custom post types this site has (a Newsroom post type can match one).
	private static function types() {
		$types = array( 'post' );
		foreach ( get_post_types( array( 'public' => true, '_builtin' => false ), 'objects' ) as $t ) {
			if ( post_type_supports( $t->name, 'title' ) && post_type_supports( $t->name, 'editor' ) ) {
				$types[] = $t->name;
			}
		}
		return $types;
	}

	public static function post_types() {
		$out = array();
		foreach ( self::types() as $name ) {
			$o     = get_post_type_object( $name );
			$out[] = array( 'name' => $name, 'label' => $o ? $o->labels->name : $name );
		}
		return array( 'post_types' => $out );
	}

	private static function find( $newsroom_id ) {
		$q = get_posts(
			array(
				'post_type'      => self::types(),
				'post_status'    => 'any',
				'meta_key'       => '_newsroom_id',
				'meta_value'     => $newsroom_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		return $q ? (int) $q[0] : 0;
	}

	// [text](https://…) links, ## headings and > quotes, the way the Newsroom writes paragraphs.
	// A paragraph like {{wp:3 image}} stands for a block the Newsroom can't edit (a photo, an embed,
	// a gallery, a list). It's put back exactly as it was, from what export_content() kept.
	private static function content( $paragraphs, $post_id = 0 ) {
		$kept = $post_id ? (array) get_post_meta( $post_id, '_newsroom_blocks', true ) : array();
		$out  = array();
		foreach ( (array) $paragraphs as $p ) {
			$p = trim( (string) $p );
			if ( '' === $p ) {
				continue;
			}
			if ( preg_match( '/^\{\{wp:(\d+)[^}]*\}\}$/', $p, $m ) ) {
				if ( isset( $kept[ (int) $m[1] ] ) ) {
					$out[] = $kept[ (int) $m[1] ];
				}
				continue;
			}
			$html = esc_html( $p );
			$html = preg_replace_callback(
				'/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/',
				function ( $m ) {
					return '<a href="' . esc_url( html_entity_decode( $m[2] ) ) . '">' . $m[1] . '</a>';
				},
				$html
			);
			// **bold** becomes bold
			$html = preg_replace( '/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $html );
			if ( preg_match( '/^[-*]\s+/', $html ) ) {
				// lines starting with "- " become a list; a line that doesn't start one continues the item above
				$items = array();
				foreach ( preg_split( '/\n/', $html ) as $line ) {
					$line = trim( $line );
					if ( '' === $line ) {
						continue;
					}
					if ( preg_match( '/^[-*]\s+(.*)$/', $line, $lm ) || ! $items ) {
						$items[] = $lm[1] ?? $line;
					} else {
						$items[ count( $items ) - 1 ] .= '<br>' . $line;
					}
				}
				$li    = implode( '', array_map( function ( $t ) { return "<!-- wp:list-item -->\n<li>" . $t . "</li>\n<!-- /wp:list-item -->"; }, $items ) );
				$out[] = wp_kses_post( "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . $li . "</ul>\n<!-- /wp:list -->" );
				continue;
			}
			if ( preg_match( '/^#{2,3}\s+(.*)$/', $html, $m ) ) {
				$out[] = wp_kses_post( "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . $m[1] . "</h2>\n<!-- /wp:heading -->" );
			} elseif ( preg_match( '/^&gt;\s*(.*)$/s', $html, $m ) ) {
				$out[] = wp_kses_post( "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><p>" . str_replace( "\n", '<br>', $m[1] ) . "</p></blockquote>\n<!-- /wp:quote -->" );
			} else {
				// a single line break inside a paragraph (service times, survivor lists) stays a line break
				$html  = str_replace( "\n", '<br>', $html );
				$out[] = wp_kses_post( "<!-- wp:paragraph -->\n<p>" . $html . "</p>\n<!-- /wp:paragraph -->" );
			}
		}
		return implode( "\n\n", $out );
	}

	// HTML to the Newsroom's plain text: links become [text](url), line breaks stay, other tags go.
	private static function inline( $html ) {
		$html = preg_replace_callback(
			'#<a\b[^>]*href=(["\'])([^"\']+)\1[^>]*>(.*?)</a>#is',
			function ( $m ) {
				$t = trim( wp_strip_all_tags( $m[3] ) );
				return preg_match( '#^https?://#', $m[2] ) && '' !== $t ? '[' . $t . '](' . $m[2] . ')' : $t;
			},
			$html
		);
		$html = preg_replace( '#<br\s*/?>#i', "\n", $html );
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	// A post's content as Newsroom paragraphs. Paragraphs, headings, and quotes become text the
	// Newsroom can edit. Everything else is kept here, untouched, and stands in as {{wp:N kind}}.
	private static function export_content( $post_id, $content ) {
		$paras = array();
		$kept  = array();
		$keep  = function ( $raw, $kind ) use ( &$paras, &$kept ) {
			$n          = count( $kept );
			$kept[ $n ] = $raw;
			$paras[]    = '{{wp:' . $n . ' ' . $kind . '}}';
		};
		$blocks = parse_blocks( (string) $content );
		$named  = array_filter( $blocks, function ( $b ) { return ! empty( $b['blockName'] ); } );
		if ( ! $named ) {
			// classic editor content
			preg_match_all( '#<p\b[^>]*>.*?</p>|<h[1-6]\b[^>]*>.*?</h[1-6]>|<blockquote\b.*?</blockquote>|<(ul|ol|figure|div|table|iframe|script)\b.*?</\1>|<img\b[^>]*>|\[[a-z_]+[^\]]*\](?:.*?\[/[a-z_]+\])?#is', wpautop( (string) $content ), $m );
			foreach ( $m[0] as $chunk ) {
				if ( preg_match( '#^<p\b#i', $chunk ) && ! preg_match( '#<(img|iframe|script|video|audio)\b#i', $chunk ) ) {
					$t = self::inline( $chunk );
					if ( '' !== $t ) {
						$paras[] = $t;
					}
				} elseif ( preg_match( '#^<h[1-6]#i', $chunk ) ) {
					$paras[] = '## ' . self::inline( $chunk );
				} elseif ( preg_match( '#^<blockquote#i', $chunk ) ) {
					$paras[] = '> ' . self::inline( $chunk );
				} else {
					$keep( $chunk, preg_match( '#<img\b#i', $chunk ) ? 'photo' : ( preg_match( '#^\[#', $chunk ) ? 'shortcode' : 'html' ) );
				}
			}
		} else {
			foreach ( $blocks as $b ) {
				$name = (string) $b['blockName'];
				if ( '' === $name && '' === trim( (string) $b['innerHTML'] ) ) {
					continue;
				}
				if ( 'core/paragraph' === $name ) {
					$t = self::inline( $b['innerHTML'] );
					if ( '' !== $t ) {
						$paras[] = $t;
					}
				} elseif ( 'core/heading' === $name ) {
					$paras[] = '## ' . self::inline( $b['innerHTML'] );
				} elseif ( 'core/quote' === $name && ! preg_match( '#<(img|iframe)\b#i', serialize_block( $b ) ) ) {
					$paras[] = '> ' . self::inline( implode( "\n", array_map( 'serialize_block', $b['innerBlocks'] ) ) ?: $b['innerHTML'] );
				} else {
					$kind = preg_replace( '#^core/#', '', $name ? $name : 'html' );
					$keep( serialize_block( $b ), $kind );
				}
			}
		}
		update_post_meta( $post_id, '_newsroom_blocks', wp_slash( $kept ) );
		return $paras;
	}

	private static function export( $post ) {
		$thumb = (int) get_post_thumbnail_id( $post );
		$date  = '0000-00-00 00:00:00' === $post->post_date_gmt ? get_gmt_from_date( $post->post_date ) : $post->post_date_gmt;
		return array(
			'post_id'      => (int) $post->ID,
			'newsroom_id'  => (string) get_post_meta( $post->ID, '_newsroom_id', true ),
			'title'        => html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ),
			'excerpt'      => html_entity_decode( $post->post_excerpt, ENT_QUOTES, 'UTF-8' ),
			'paragraphs'   => self::export_content( $post->ID, $post->post_content ),
			'status'       => $post->post_status,
			'date_gmt'     => $date,
			'modified_gmt' => $post->post_modified_gmt,
			'slug'         => $post->post_name,
			'post_type'    => $post->post_type,
			'categories'   => wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) ),
			'tags'         => wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ),
			'author'       => get_the_author_meta( 'display_name', $post->post_author ),
			'author_id'    => (int) $post->post_author,
			'byline'       => (string) get_post_meta( $post->ID, '_newsroom_byline', true ),
			'url'          => get_permalink( $post ),
			'image'        => $thumb ? array(
				'attachment_id' => $thumb,
				'url'           => wp_get_attachment_image_url( $thumb, 'large' ),
				'alt'           => (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true ),
				'caption'       => (string) wp_get_attachment_caption( $thumb ),
			) : null,
		);
	}

	public static function list_posts( WP_REST_Request $request ) {
		$since = preg_match( '/^\d{4}-\d\d-\d\d$/', (string) $request->get_param( 'since' ) ) ? $request->get_param( 'since' ) : gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
		// a Newsroom that keeps only some sections (Obituaries, say) asks for just those categories
		$cats = array();
		foreach ( (array) $request->get_param( 'categories' ) as $name ) {
			$cat = get_category_by_slug( sanitize_title( (string) $name ) ) ?: get_term_by( 'name', (string) $name, 'category' );
			if ( $cat ) {
				$cats[] = (int) $cat->term_id;
			}
		}
		// remembered so "Edit in Newsroom" only shows on posts the Newsroom keeps
		self::update( array( 'kept' => array_values( array_map( 'sanitize_text_field', array_slice( (array) $request->get_param( 'categories' ), 0, 40 ) ) ) ) );
		// custom post types a Newsroom post type matches, as well as ordinary posts
		$types = array( 'post' );
		foreach ( (array) $request->get_param( 'post_types' ) as $name ) {
			if ( in_array( (string) $name, self::types(), true ) ) {
				$types[] = (string) $name;
			}
		}
		$posts = get_posts(
			array(
				'category__in'   => $cats,
				'post_type'      => array_values( array_unique( $types ) ),
				'post_status'    => array( 'publish', 'draft', 'pending', 'future' ),
				'posts_per_page' => min( 100, max( 1, (int) $request->get_param( 'limit' ) ?: 50 ) ),
				'paged'          => max( 1, (int) $request->get_param( 'page' ) ),
				'date_query'     => array( array( 'column' => 'post_modified_gmt', 'after' => $since ) ),
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		return array( 'posts' => array_map( array( __CLASS__, 'export' ), $posts ) );
	}

	// Everyone with a published post, for the Newsroom's authors. The avatar is only sent when the
	// person has a real one, not WordPress's generated placeholder.
	public static function authors() {
		$out = array();
		foreach ( get_users( array( 'has_published_posts' => array( 'post' ), 'number' => 100 ) ) as $u ) {
			$avatar = get_avatar_url( $u->ID, array( 'size' => 512, 'default' => '404' ) );
			if ( $avatar && false !== strpos( $avatar, 'gravatar.com' ) ) {
				$check  = wp_remote_head( $avatar, array( 'timeout' => 3 ) );
				$avatar = ( ! is_wp_error( $check ) && 200 === wp_remote_retrieve_response_code( $check ) ) ? $avatar : '';
			}
			$out[] = array(
				'id'     => (int) $u->ID,
				'name'   => html_entity_decode( $u->display_name, ENT_QUOTES, 'UTF-8' ),
				'bio'    => wp_strip_all_tags( (string) get_the_author_meta( 'description', $u->ID ) ),
				'avatar' => (string) $avatar,
				'url'    => get_author_posts_url( $u->ID ),
			);
		}
		return array( 'authors' => $out );
	}

	public static function categories() {
		return array( 'categories' => array_values( wp_list_pluck( get_categories( array( 'hide_empty' => false ) ), 'name' ) ) );
	}

	// Tells the Newsroom about a change made here. Signed like the Newsroom's own requests, and sent
	// without waiting, so saving a post never slows down.
	private static function notify( $payload ) {
		$s = self::settings();
		if ( ! $s['secret'] || ! $s['newsroom'] ) {
			return;
		}
		$body = wp_json_encode( $payload );
		$ts   = (string) time();
		wp_remote_post(
			$s['newsroom'] . '/api/wp/hook',
			array(
				'blocking' => false,
				'timeout'  => 3,
				'body'     => $body,
				'headers'  => array(
					'content-type'         => 'application/json',
					'x-newsroom-site'      => $s['site_id'],
					'x-newsroom-timestamp' => $ts,
					'x-newsroom-signature' => hash_hmac( 'sha256', $ts . '.' . $body, $s['secret'] ),
					'x-newsroom-signature-v2' => hash_hmac( 'sha256', $ts . './api/wp/hook.' . $body, $s['secret'] ),
				),
			)
		);
	}

	// Posts saved during this request. They're sent once the request is done, because tags,
	// categories and the photo are often set just after the post itself is saved.
	private static $changed = array();

	public static function changed( $post_id, $post ) {
		if ( self::$receiving || ! in_array( $post->post_type, self::types(), true ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || in_array( $post->post_status, array( 'auto-draft', 'inherit', 'trash' ), true ) ) {
			return;
		}
		if ( ! self::$changed ) {
			add_action( 'shutdown', array( __CLASS__, 'send_changed' ), 1 );
		}
		self::$changed[ (int) $post_id ] = true;
	}

	public static function send_changed() {
		foreach ( array_keys( self::$changed ) as $id ) {
			clean_post_cache( $id );
			$post = get_post( $id );
			if ( $post && ! in_array( $post->post_status, array( 'auto-draft', 'inherit', 'trash' ), true ) ) {
				self::notify( array( 'post' => self::export( $post ) ) );
			}
		}
		self::$changed = array();
	}

	public static function trashed( $post_id ) {
		$post = get_post( $post_id );
		if ( self::$receiving || ! $post || ! in_array( $post->post_type, self::types(), true ) ) {
			return;
		}
		self::notify( array( 'deleted' => true, 'post_id' => (int) $post_id, 'newsroom_id' => (string) get_post_meta( $post_id, '_newsroom_id', true ) ) );
	}

	private static function category( $name ) {
		$name = sanitize_text_field( (string) $name );
		if ( '' === $name ) {
			return array();
		}
		$term = term_exists( $name, 'category' );
		if ( ! $term ) {
			$term = wp_insert_term( $name, 'category' );
		}
		return is_wp_error( $term ) ? array() : array( (int) $term['term_id'] );
	}

	private static function image( $post_id, $img ) {
		$url = isset( $img['url'] ) ? esc_url_raw( (string) $img['url'] ) : '';
		if ( ! $url ) {
			delete_post_thumbnail( $post_id );
			delete_post_meta( $post_id, '_newsroom_image_src' );
			return 'none';
		}
		$s = self::settings();
		// only photos from the connected Newsroom
		if ( 0 !== strpos( $url, $s['newsroom'] . '/' ) ) {
			return 'not from the connected Newsroom (' . $s['newsroom'] . ')';
		}
		$caption = trim( (string) ( isset( $img['credit'] ) ? $img['credit'] : '' ) );
		if ( ! empty( $img['ai'] ) ) {
			$caption = $caption ? $caption . ' · Made with AI' : 'Made with AI';
		}
		$alt = sanitize_text_field( (string) ( isset( $img['alt'] ) ? $img['alt'] : '' ) );
		$att = (int) get_post_thumbnail_id( $post_id );
		if ( get_post_meta( $post_id, '_newsroom_image_src', true ) !== $url || ! $att ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			// the Newsroom sends the photo itself, so sites that can't download from outside still get it
			$tmp = '';
			if ( ! empty( $img['data'] ) && is_string( $img['data'] ) && strlen( $img['data'] ) < 6 * 1024 * 1024 ) {
				$bytes = base64_decode( $img['data'], true );
				$info  = $bytes ? @getimagesizefromstring( $bytes ) : false; // phpcs:ignore
				if ( $info && in_array( $info['mime'], array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) {
					$tmp = wp_tempnam( 'newsroom-photo' );
					if ( ! $tmp || false === file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore
						$tmp = '';
					}
				}
			}
			if ( ! $tmp ) {
				$tmp = download_url( $url, 30 );
				if ( is_wp_error( $tmp ) ) {
					return 'download failed: ' . $tmp->get_error_message();
				}
			}
			$name = basename( wp_parse_url( $url, PHP_URL_PATH ) );
			if ( ! preg_match( '/\.(jpe?g|png|webp|gif)$/i', $name ) ) {
				$name .= '.webp';
			}
			$att = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), $post_id, $alt );
			if ( is_wp_error( $att ) ) {
				@unlink( $tmp ); // phpcs:ignore
				return 'save failed: ' . $att->get_error_message();
			}
			set_post_thumbnail( $post_id, $att );
			update_post_meta( $post_id, '_newsroom_image_src', $url );
		}
		update_post_meta( $att, '_wp_attachment_image_alt', $alt );
		wp_update_post( array( 'ID' => $att, 'post_excerpt' => sanitize_text_field( $caption ) ) );
		return 'ok';
	}

	public static function upsert( WP_REST_Request $request ) {
		$a  = $request->get_json_params();
		$id = sanitize_key( (string) ( isset( $a['id'] ) ? $a['id'] : '' ) );
		if ( ! $id || empty( $a['headline'] ) ) {
			return new WP_Error( 'newsroom_bad', 'An article needs an id and a headline.', array( 'status' => 400 ) );
		}
		$s       = self::settings();
		$status  = in_array( $a['status'] ?? '', array( 'publish', 'draft', 'future' ), true ) ? $a['status'] : 'draft';
		$when    = ! empty( $a['publishedAt'] ) ? (int) ( $a['publishedAt'] / 1000 ) : time();
		$type    = ! empty( $a['post_type'] ) && in_array( (string) $a['post_type'], self::types(), true ) ? (string) $a['post_type'] : 'post';
		$post_id = ! empty( $a['post_id'] ) && in_array( get_post_type( (int) $a['post_id'] ), self::types(), true ) ? (int) $a['post_id'] : self::find( $id );
		// an author the Newsroom matched to one of this site's accounts writes the post
		$writer  = ! empty( $a['author_wp_id'] ) && get_userdata( (int) $a['author_wp_id'] ) ? (int) $a['author_wp_id'] : 0;
		$author  = $writer ? $writer : ( (int) $s['author'] ? (int) $s['author'] : ( $post_id ? (int) get_post_field( 'post_author', $post_id ) : 0 ) );
		if ( ! $author ) {
			$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
			$author = $admins ? (int) $admins[0] : 1;
		}
		$post = array(
			'post_type'     => $type,
			'post_title'    => sanitize_text_field( (string) $a['headline'] ),
			'post_excerpt'  => sanitize_textarea_field( (string) ( $a['dek'] ?? '' ) ),
			'post_content'  => self::content( $a['body'] ?? array(), $post_id ),
			'post_status'   => $status,
			'post_author'   => $author,
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $when ),
			'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $when ) ),
			'post_category' => self::category( $a['section'] ?? '' ),
			'tags_input'    => array_map( 'sanitize_text_field', array_slice( (array) ( $a['tags'] ?? array() ), 0, 20 ) ),
		);
		if ( ! $post_id && ! empty( $a['slug'] ) ) {
			$post['post_name'] = sanitize_title( (string) $a['slug'] );
		}
		if ( $post_id && ! $writer ) {
			// the person who owns a post in WordPress stays its owner, unless the Newsroom names one
			unset( $post['post_author'] );
		}
		if ( $post_id ) {
			$post['ID'] = $post_id;
		}
		// the Newsroom's own text is already escaped above, and kept blocks (embeds, galleries) are
		// this site's own, so WordPress's filter would only strip things like video embeds
		self::$receiving = true;
		kses_remove_filters();
		$result = $post_id ? wp_update_post( wp_slash( $post ), true ) : wp_insert_post( wp_slash( $post ), true );
		kses_init_filters();
		self::$receiving = false;
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'newsroom_save', $result->get_error_message(), array( 'status' => 500 ) );
		}
		$post_id = (int) $result;
		update_post_meta( $post_id, '_newsroom_id', $id );
		// a real author shows under their own WordPress name, so no separate byline is kept
		update_post_meta( $post_id, '_newsroom_byline', $writer ? '' : sanitize_text_field( (string) ( $a['byline'] ?? '' ) ) );
		$photo = empty( $a['image']['keep'] ) ? self::image( $post_id, $a['image'] ?? array() ) : 'kept';
		self::update( array( 'last' => time() ) );
		return array(
			'ok'      => true,
			'post_id' => $post_id,
			'status'  => get_post_status( $post_id ),
			'url'     => get_permalink( $post_id ),
			'edit'    => get_edit_post_link( $post_id, 'raw' ),
			'photo'   => $photo,
		);
	}

	public static function unpublish( WP_REST_Request $request ) {
		$id      = sanitize_key( (string) $request->get_param( 'id' ) );
		$post_id = $id ? self::find( $id ) : 0;
		if ( ! $post_id && $request->get_param( 'post_id' ) ) {
			$post_id = in_array( get_post_type( (int) $request->get_param( 'post_id' ) ), self::types(), true ) ? (int) $request->get_param( 'post_id' ) : 0;
		}
		if ( $post_id ) {
			self::$receiving = true;
			wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
			self::$receiving = false;
		}
		return array( 'ok' => true, 'post_id' => $post_id );
	}

	// The Newsroom byline (a desk name like High Desert Taste Staff, or the writer) shows on the post.
	public static function byline( $name ) {
		if ( is_admin() ) {
			return $name;
		}
		$post = get_post();
		if ( $post ) {
			$b = get_post_meta( $post->ID, '_newsroom_byline', true );
			if ( $b ) {
				return $b;
			}
		}
		return $name;
	}

	/* ---------- Settings screen ---------- */

	public static function menu() {
		add_options_page( 'Newsroom', 'Newsroom', 'manage_options', 'newsroom', array( __CLASS__, 'page' ) );
	}

	public static function action_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=newsroom' ) ) . '">Settings</a>' );
		return $links;
	}

	public static function start_connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You can’t do that.' );
		}
		check_admin_referer( 'newsroom_connect' );
		$newsroom = untrailingslashit( esc_url_raw( trim( (string) wp_unslash( $_POST['newsroom'] ?? '' ) ) ) );
		if ( ! preg_match( '#^https://[^/]+$#', preg_replace( '#/newsroom.*$#', '', $newsroom ) ) ) {
			wp_safe_redirect( admin_url( 'options-general.php?page=newsroom&newsroom_error=address' ) );
			exit;
		}
		$newsroom = preg_replace( '#/newsroom.*$#', '', $newsroom );
		$nonce    = wp_generate_password( 32, false, false );
		// the address is only saved once that Newsroom approves the connection (see pair()), so until
		// then posts and photos keep going only to the Newsroom this site already trusts
		set_transient( 'newsroom_pair_' . $nonce, $newsroom, 15 * MINUTE_IN_SECONDS );
		$url = add_query_arg(
			array(
				'site'   => rawurlencode( home_url( '/' ) ),
				'name'   => rawurlencode( get_bloginfo( 'name' ) ),
				'nonce'  => $nonce,
				'return' => rawurlencode( admin_url( 'options-general.php?page=newsroom' ) ),
			),
			$newsroom . '/newsroom/connect-wordpress'
		);
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- the editor typed this address
		exit;
	}

	public static function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You can’t do that.' );
		}
		check_admin_referer( 'newsroom_disconnect' );
		self::update( array( 'secret' => '', 'connected' => 0 ) );
		wp_safe_redirect( admin_url( 'options-general.php?page=newsroom&newsroom=disconnected' ) );
		exit;
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You can’t do that.' );
		}
		check_admin_referer( 'newsroom_save' );
		self::update(
			array(
				'author'   => absint( $_POST['author'] ?? 0 ),
				'no_audio' => sanitize_text_field( wp_unslash( (string) ( $_POST['no_audio'] ?? '' ) ) ),
			)
		);
		wp_safe_redirect( admin_url( 'options-general.php?page=newsroom&newsroom=saved' ) );
		exit;
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s    = self::settings();
		$note = sanitize_key( $_GET['newsroom'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$err  = sanitize_key( $_GET['newsroom_error'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$host = $s['newsroom'] ? wp_parse_url( $s['newsroom'], PHP_URL_HOST ) : '';
		echo '<div class="wrap"><h1>Newsroom</h1>';
		if ( 'connected' === $note && $s['secret'] ) {
			echo '<div class="notice notice-success"><p>Connected. Articles you publish in the Newsroom will show up here.</p></div>';
		} elseif ( 'disconnected' === $note ) {
			echo '<div class="notice notice-info"><p>Disconnected. Posts already here stay as they are.</p></div>';
		} elseif ( 'saved' === $note ) {
			echo '<div class="notice notice-success"><p>Saved.</p></div>';
		} elseif ( 'address' === $err ) {
			echo '<div class="notice notice-error"><p>Paste your Newsroom’s address, starting with https://</p></div>';
		}
		if ( $s['secret'] ) {
			echo '<p>This site is connected to the Newsroom at <strong>' . esc_html( $host ) . '</strong>. Articles published there show up here as posts, and posts written or edited here show up there, so both stay in sync. Choose in the Newsroom whether its articles go live right away or wait here as drafts.</p>';
			if ( $s['last'] ) {
				echo '<p class="description">Last article received ' . esc_html( human_time_diff( (int) $s['last'] ) ) . ' ago.</p>';
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="newsroom_save">';
			wp_nonce_field( 'newsroom_save' );
			echo '<table class="form-table"><tr><th scope="row"><label for="newsroom-author">Post as</label></th><td>';
			wp_dropdown_users( array( 'name' => 'author', 'id' => 'newsroom-author', 'selected' => (int) $s['author'], 'show_option_none' => 'The first administrator', 'option_none_value' => 0, 'capability' => array( 'edit_posts' ) ) );
			echo '<p class="description">The WordPress account that owns the posts. Readers see the Newsroom byline either way.</p></td></tr>';
			echo '<tr><th scope="row"><label for="newsroom-no-audio">No listen player on</label></th><td><input type="text" class="regular-text" name="no_audio" id="newsroom-no-audio" value="' . esc_attr( $s['no_audio'] ) . '" placeholder="Obituaries">';
			echo '<p class="description">Categories, separated by commas. Posts in these categories don’t show a “listen to this article” audio player (Instaread, BeyondWords, and similar). Every other post keeps it.</p></td></tr></table>';
			submit_button( 'Save' );
			echo '</form><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="newsroom_disconnect">';
			wp_nonce_field( 'newsroom_disconnect' );
			submit_button( 'Disconnect', 'secondary' );
			echo '</form>';
		} else {
			echo '<p>Connect this site to your Newsroom, and articles you publish there show up here as posts, with their photo, section, and byline.</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="newsroom_connect">';
			wp_nonce_field( 'newsroom_connect' );
			echo '<table class="form-table"><tr><th scope="row"><label for="newsroom-address">Newsroom address</label></th><td><input type="url" class="regular-text" id="newsroom-address" name="newsroom" placeholder="https://yourpaper.com" value="' . esc_attr( $s['newsroom'] ) . '" required>';
			echo '<p class="description">The site your Newsroom runs on. You’ll sign in there and choose Allow.</p></td></tr></table>';
			submit_button( 'Connect' );
			echo '</form>';
		}
		echo '</div>';
	}
}

Newsroom_Connector::init();
