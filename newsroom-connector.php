<?php
/**
 * Plugin Name:       Newsroom
 * Plugin URI:        https://github.com/rantbot/newsroom-wordpress
 * Description:       Publish to this site from your Newsroom. Articles you publish there show up here as posts, with their photo, section, and byline, and stay in sync when you edit or take them down.
 * Version:           1.0.0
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
	const VERSION = '1.0.0';
	const NS      = 'newsroom/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_newsroom_connect', array( __CLASS__, 'start_connect' ) );
		add_action( 'admin_post_newsroom_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_newsroom_save', array( __CLASS__, 'save_settings' ) );
		add_filter( 'the_author', array( __CLASS__, 'byline' ) );
		add_filter( 'get_the_author_display_name', array( __CLASS__, 'byline' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_link' ) );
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
			)
		);
	}

	private static function update( $changes ) {
		update_option( self::OPTION, array_merge( self::settings(), $changes ), false );
	}

	/* ---------- REST routes the Newsroom calls ---------- */

	public static function routes() {
		register_rest_route( self::NS, '/pair', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'pair' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( self::NS, '/ping', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'ping' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/posts', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'upsert' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/unpublish', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'unpublish' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
		register_rest_route( self::NS, '/disconnect', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'remote_disconnect' ), 'permission_callback' => array( __CLASS__, 'signed' ) ) );
	}

	// Every call after pairing is signed with the shared secret: HMAC-SHA256 of "timestamp.body".
	public static function signed( WP_REST_Request $request ) {
		$s      = self::settings();
		$ts     = (int) $request->get_header( 'x_newsroom_timestamp' );
		$sig    = (string) $request->get_header( 'x_newsroom_signature' );
		if ( ! $s['secret'] || ! $ts || ! $sig || abs( time() - $ts ) > 300 ) {
			return new WP_Error( 'newsroom_unsigned', 'This site isn’t connected to that Newsroom, or the request is too old.', array( 'status' => 401 ) );
		}
		$expected = hash_hmac( 'sha256', $ts . '.' . $request->get_body(), $s['secret'] );
		if ( ! hash_equals( $expected, $sig ) ) {
			return new WP_Error( 'newsroom_bad_signature', 'The request wasn’t signed by the connected Newsroom.', array( 'status' => 401 ) );
		}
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
			'plugin'    => self::VERSION,
		);
	}

	public static function ping() {
		return array_merge( array( 'ok' => true ), self::info() );
	}

	public static function remote_disconnect() {
		self::update( array( 'secret' => '', 'connected' => 0 ) );
		return array( 'ok' => true );
	}

	private static function find( $newsroom_id ) {
		$q = get_posts(
			array(
				'post_type'      => 'post',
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
	private static function content( $paragraphs ) {
		$out = array();
		foreach ( (array) $paragraphs as $p ) {
			$p = trim( (string) $p );
			if ( '' === $p ) {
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
			if ( preg_match( '/^#{2,3}\s+(.*)$/', $html, $m ) ) {
				$out[] = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . $m[1] . "</h2>\n<!-- /wp:heading -->";
			} elseif ( preg_match( '/^&gt;\s*(.*)$/', $html, $m ) ) {
				$out[] = "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><p>" . $m[1] . "</p></blockquote>\n<!-- /wp:quote -->";
			} else {
				// a single line break inside a paragraph (service times, survivor lists) stays a line break
				$html  = str_replace( "\n", "<br>", $html );
				$out[] = "<!-- wp:paragraph -->\n<p>" . $html . "</p>\n<!-- /wp:paragraph -->";
			}
		}
		return wp_kses_post( implode( "\n\n", $out ) );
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
			return;
		}
		$s = self::settings();
		// only photos from the connected Newsroom
		if ( 0 !== strpos( $url, $s['newsroom'] . '/' ) ) {
			return;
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
			$tmp = download_url( $url, 30 );
			if ( is_wp_error( $tmp ) ) {
				return;
			}
			$name = basename( wp_parse_url( $url, PHP_URL_PATH ) );
			if ( ! preg_match( '/\.(jpe?g|png|webp|gif)$/i', $name ) ) {
				$name .= '.webp';
			}
			$att = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), $post_id, $alt );
			if ( is_wp_error( $att ) ) {
				@unlink( $tmp ); // phpcs:ignore
				return;
			}
			set_post_thumbnail( $post_id, $att );
			update_post_meta( $post_id, '_newsroom_image_src', $url );
		}
		update_post_meta( $att, '_wp_attachment_image_alt', $alt );
		wp_update_post( array( 'ID' => $att, 'post_excerpt' => sanitize_text_field( $caption ) ) );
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
		$post_id = self::find( $id );
		$author  = (int) $s['author'] ? (int) $s['author'] : ( $post_id ? (int) get_post_field( 'post_author', $post_id ) : 0 );
		if ( ! $author ) {
			$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
			$author = $admins ? (int) $admins[0] : 1;
		}
		$post = array(
			'post_type'     => 'post',
			'post_title'    => sanitize_text_field( (string) $a['headline'] ),
			'post_excerpt'  => sanitize_textarea_field( (string) ( $a['dek'] ?? '' ) ),
			'post_content'  => self::content( $a['body'] ?? array() ),
			'post_status'   => $status,
			'post_author'   => $author,
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $when ),
			'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $when ) ),
			'post_category' => self::category( $a['section'] ?? '' ),
			'tags_input'    => array_map( 'sanitize_text_field', array_slice( (array) ( $a['tags'] ?? array() ), 0, 10 ) ),
		);
		if ( ! $post_id && ! empty( $a['slug'] ) ) {
			$post['post_name'] = sanitize_title( (string) $a['slug'] );
		}
		if ( $post_id ) {
			$post['ID'] = $post_id;
			$result     = wp_update_post( wp_slash( $post ), true );
		} else {
			$result = wp_insert_post( wp_slash( $post ), true );
		}
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'newsroom_save', $result->get_error_message(), array( 'status' => 500 ) );
		}
		$post_id = (int) $result;
		update_post_meta( $post_id, '_newsroom_id', $id );
		update_post_meta( $post_id, '_newsroom_byline', sanitize_text_field( (string) ( $a['byline'] ?? '' ) ) );
		self::image( $post_id, $a['image'] ?? array() );
		self::update( array( 'last' => time() ) );
		return array(
			'ok'      => true,
			'post_id' => $post_id,
			'status'  => get_post_status( $post_id ),
			'url'     => get_permalink( $post_id ),
			'edit'    => get_edit_post_link( $post_id, 'raw' ),
		);
	}

	public static function unpublish( WP_REST_Request $request ) {
		$id      = sanitize_key( (string) $request->get_param( 'id' ) );
		$post_id = $id ? self::find( $id ) : 0;
		if ( $post_id ) {
			wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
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
		set_transient( 'newsroom_pair_' . $nonce, $newsroom, 15 * MINUTE_IN_SECONDS );
		self::update( array( 'newsroom' => $newsroom ) );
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
		self::update( array( 'author' => absint( $_POST['author'] ?? 0 ) ) );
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
			echo '<p>This site is connected to the Newsroom at <strong>' . esc_html( $host ) . '</strong>. Articles published there show up here as posts, and stay in sync when they’re edited or taken down. Choose in the Newsroom whether they go live right away or wait here as drafts.</p>';
			if ( $s['last'] ) {
				echo '<p class="description">Last article received ' . esc_html( human_time_diff( (int) $s['last'] ) ) . ' ago.</p>';
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="newsroom_save">';
			wp_nonce_field( 'newsroom_save' );
			echo '<table class="form-table"><tr><th scope="row"><label for="newsroom-author">Post as</label></th><td>';
			wp_dropdown_users( array( 'name' => 'author', 'id' => 'newsroom-author', 'selected' => (int) $s['author'], 'show_option_none' => 'The first administrator', 'option_none_value' => 0, 'capability' => array( 'edit_posts' ) ) );
			echo '<p class="description">The WordPress account that owns the posts. Readers see the Newsroom byline either way.</p></td></tr></table>';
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
