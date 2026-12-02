<?php
/**
 * Update otomatis dari GitHub Releases (repo publik).
 *
 * Setiap rilis di GitHub (tag "v1.2.3") dengan lampiran warta-wa.zip akan
 * muncul sebagai pembaruan biasa di Dasbor > Pembaruan / halaman Plugin.
 */

defined( 'ABSPATH' ) || exit;

define( 'WWA_GH_REPO', 'txdvil/warta-wa' );
define( 'WWA_SLUG', 'warta-wa' );

function wwa_plugin_basename() {
	return plugin_basename( WWA_DIR . 'warta-wa.php' );
}

/**
 * Info rilis terbaru dari GitHub, di-cache 6 jam.
 * @return array|null { version, package, url, notes, published }
 */
function wwa_gh_latest( $force = false ) {
	$key = 'wwa_gh_latest';
	if ( ! $force ) {
		$c = get_site_transient( $key );
		if ( is_array( $c ) ) {
			return $c ? $c : null;
		}
	}
	$res = wp_remote_get(
		'https://api.github.com/repos/' . WWA_GH_REPO . '/releases/latest',
		array(
			'timeout' => 15,
			'headers' => array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => 'warta-wa-updater/' . WWA_VER . '; ' . home_url(),
			),
		)
	);
	if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
		set_site_transient( $key, array(), 30 * MINUTE_IN_SECONDS ); // coba lagi nanti
		update_site_option( 'wwa_gh_error', is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $res ) );
		return null;
	}
	delete_site_option( 'wwa_gh_error' );
	$j       = json_decode( wp_remote_retrieve_body( $res ), true );
	$package = '';
	foreach ( (array) ( $j['assets'] ?? array() ) as $a ) {
		if ( preg_match( '/\.zip$/i', $a['name'] ?? '' ) ) {
			$package = $a['browser_download_url'];
			break;
		}
	}
	$info = array(
		'version'   => ltrim( (string) ( $j['tag_name'] ?? '' ), 'vV' ),
		'package'   => $package ? $package : (string) ( $j['zipball_url'] ?? '' ),
		'url'       => (string) ( $j['html_url'] ?? 'https://github.com/' . WWA_GH_REPO ),
		'notes'     => (string) ( $j['body'] ?? '' ),
		'published' => (string) ( $j['published_at'] ?? '' ),
	);
	if ( '' === $info['version'] ) {
		$info = array();
	}
	set_site_transient( $key, $info, 6 * HOUR_IN_SECONDS );
	return $info ? $info : null;
}

/* Sisipkan pembaruan ke daftar update WordPress. */
add_filter(
	'pre_set_site_transient_update_plugins',
	function ( $t ) {
		if ( ! is_object( $t ) ) {
			return $t;
		}
		$info = wwa_gh_latest();
		$base = wwa_plugin_basename();
		$item = (object) array(
			'id'          => 'github.com/' . WWA_GH_REPO,
			'slug'        => WWA_SLUG,
			'plugin'      => $base,
			'new_version' => $info ? $info['version'] : WWA_VER,
			'url'         => 'https://github.com/' . WWA_GH_REPO,
			'package'     => $info ? $info['package'] : '',
		);
		if ( $info && version_compare( $info['version'], WWA_VER, '>' ) && $info['package'] ) {
			$t->response[ $base ] = $item;
		} else {
			unset( $t->response[ $base ] );
			$t->no_update[ $base ] = $item; // juga mengaktifkan tombol "Aktifkan pembaruan otomatis"
		}
		return $t;
	}
);

/* Isi jendela "Lihat detail versi". */
add_filter(
	'plugins_api',
	function ( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || WWA_SLUG !== ( $args->slug ?? '' ) ) {
			return $res;
		}
		$info = wwa_gh_latest();
		return (object) array(
			'name'          => 'Warta dari WhatsApp',
			'slug'          => WWA_SLUG,
			'version'       => $info ? $info['version'] : WWA_VER,
			'author'        => 'GKKK Jayapura',
			'homepage'      => 'https://github.com/' . WWA_GH_REPO,
			'download_link' => $info ? $info['package'] : '',
			'last_updated'  => $info ? $info['published'] : '',
			'sections'      => array(
				'changelog' => $info && $info['notes'] ? wpautop( esc_html( $info['notes'] ) ) : 'Lihat <a href="https://github.com/' . WWA_GH_REPO . '/releases">GitHub Releases</a>.',
			),
		);
	},
	10,
	3
);

/* Zip dari zipball GitHub bernama "txdvil-warta-wa-abc123": ganti jadi "warta-wa". */
add_filter(
	'upgrader_source_selection',
	function ( $source, $remote_source, $upgrader, $extra = array() ) {
		global $wp_filesystem;
		if ( ( $extra['plugin'] ?? '' ) !== wwa_plugin_basename() ) {
			return $source;
		}
		$want = trailingslashit( $remote_source ) . WWA_SLUG . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $want ) ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( $source, $want, true ) ) {
			return $want;
		}
		return $source;
	},
	10,
	4
);

/* Tombol "Cek update": hapus cache, minta WordPress memeriksa ulang. */
function wwa_check_update_now() {
	wwa_gh_latest( true );
	delete_site_transient( 'update_plugins' );
	wp_update_plugins();
	$info = wwa_gh_latest();
	if ( ! $info ) {
		$err = get_site_option( 'wwa_gh_error' );
		return array( 'error', 'Tidak bisa menghubungi GitHub' . ( $err ? ' (' . $err . ')' : '' ) . '. Coba lagi nanti.' );
	}
	if ( version_compare( $info['version'], WWA_VER, '>' ) ) {
		return array( 'update', $info['version'] );
	}
	return array( 'ok', WWA_VER );
}

add_action(
	'admin_post_wwa_check_update',
	function () {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'wwa_check_update' );
		$r    = wwa_check_update_now();
		$back = wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' );
		wp_safe_redirect( add_query_arg( array( 'wwa_upd' => $r[0], 'wwa_ver' => rawurlencode( $r[0] === 'error' ? '' : $r[1] ) ), remove_query_arg( array( 'wwa_upd', 'wwa_ver' ), $back ) ) );
		exit;
	}
);

function wwa_check_update_url() {
	return wp_nonce_url( admin_url( 'admin-post.php?action=wwa_check_update' ), 'wwa_check_update' );
}

/* Tautan di baris plugin (halaman Plugin). */
add_filter(
	'plugin_action_links_' . plugin_basename( WWA_DIR . 'warta-wa.php' ),
	function ( $links ) {
		if ( current_user_can( 'update_plugins' ) ) {
			array_unshift( $links, '<a href="' . esc_url( wwa_check_update_url() ) . '">Cek update</a>' );
		}
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'edit.php?page=warta-wa' ) ) . '">Buka</a>' );
		return $links;
	}
);

/* Pesan hasil cek. */
add_action(
	'admin_notices',
	function () {
		if ( empty( $_GET['wwa_upd'] ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$s = sanitize_key( $_GET['wwa_upd'] );
		$v = sanitize_text_field( wp_unslash( $_GET['wwa_ver'] ?? '' ) );
		if ( 'update' === $s ) {
			$url = wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( wwa_plugin_basename() ) ), 'upgrade-plugin_' . wwa_plugin_basename() );
			echo '<div class="notice notice-warning"><p><strong>Warta dari WhatsApp ' . esc_html( $v ) . '</strong> tersedia (terpasang ' . esc_html( WWA_VER ) . '). <a class="button button-primary" href="' . esc_url( $url ) . '">Perbarui sekarang</a></p></div>';
		} elseif ( 'ok' === $s ) {
			echo '<div class="notice notice-success is-dismissible"><p>Warta dari WhatsApp sudah versi terbaru (' . esc_html( WWA_VER ) . ').</p></div>';
		} else {
			$err = get_site_option( 'wwa_gh_error' );
			echo '<div class="notice notice-error"><p>Gagal cek update: tidak bisa menghubungi GitHub' . ( $err ? ' (' . esc_html( $err ) . ')' : '' ) . '.</p></div>';
		}
	}
);

/* Bersihkan cache setelah plugin diperbarui. */
add_action(
	'upgrader_process_complete',
	function ( $upgrader, $opts ) {
		if ( 'plugin' === ( $opts['type'] ?? '' ) && in_array( wwa_plugin_basename(), (array) ( $opts['plugins'] ?? array() ), true ) ) {
			delete_site_transient( 'wwa_gh_latest' );
		}
	},
	10,
	2
);
