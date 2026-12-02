<?php
/**
 * Plugin Name: Warta dari WhatsApp
 * Description: Tempel teks warta jemaat dari grup WhatsApp, langsung jadi halaman warta yang rapi. Termasuk konversi massal warta lama dan cover dari gambar unggulan.
 * Version: 1.5.1
 * Author: GKKK Jayapura
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Text Domain: warta-wa
 * Update URI: https://github.com/txdvil/warta-wa
 */

defined( 'ABSPATH' ) || exit;

define( 'WWA_VER', '1.5.1' );
define( 'WWA_URL', plugin_dir_url( __FILE__ ) );
define( 'WWA_DIR', plugin_dir_path( __FILE__ ) );

require_once WWA_DIR . 'includes/parser.php';
require_once WWA_DIR . 'includes/updater.php';

/* ---------------------------------------------------------------- */
/* Pengaturan                                                        */
/* ---------------------------------------------------------------- */

function wwa_opt( $key = null ) {
	static $o = null;
	if ( null === $o ) {
		$saved = get_option( 'wwa_settings', null );
		$o     = wp_parse_args(
			(array) $saved,
			array(
				'kategori'      => 0,
				'label_liturgi' => 1,
				'thumb'         => 0,
				'full'          => 1,
				'cover'         => 1,
				'tgl_warta'     => 1,
			)
		);
		if ( ! $o['kategori'] ) {
			$t = get_term_by( 'slug', 'warta-jemaat', 'category' );
			if ( ! $t ) {
				$found = get_terms( array( 'taxonomy' => 'category', 'search' => 'warta', 'hide_empty' => false, 'number' => 1 ) );
				$t     = $found && ! is_wp_error( $found ) ? $found[0] : null;
			}
			$o['kategori'] = $t ? (int) $t->term_id : 0;
		}
		// Belum diatur: pakai gambar "Warta-Jemaat.jpg" (Mei 2024) jika ada di Media.
		if ( ! $o['thumb'] ) {
			$o['thumb'] = (int) attachment_url_to_postid( content_url( 'uploads/2024/05/Warta-Jemaat.jpg' ) );
		}
	}
	return $key ? $o[ $key ] : $o;
}

function wwa_build_opts( $fallback = null ) {
	$o = wwa_opt();
	return array(
		'label_liturgi' => (bool) $o['label_liturgi'],
		'link_arsip'    => $o['kategori'] ? get_category_link( $o['kategori'] ) : '',
		'fallback_date' => $fallback,
	);
}

/* ---------------------------------------------------------------- */
/* Simpan / konversi                                                 */
/* ---------------------------------------------------------------- */

function wwa_find_existing( $ymd ) {
	$q = get_posts(
		array(
			'post_type'   => 'post',
			'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'meta_key'    => '_wwa_tanggal',
			'meta_value'  => $ymd,
			'numberposts' => 1,
			'fields'      => 'ids',
		)
	);
	if ( $q ) {
		return (int) $q[0];
	}
	// Cadangan: warta lama yang belum dikonversi, dicocokkan dari tanggal di judulnya.
	$want = array_map( 'intval', explode( '-', $ymd ) );
	foreach ( wwa_category_posts() as $p ) {
		if ( ! get_post_meta( $p->ID, '_wwa_tanggal', true ) && wwa_title_date( $p ) === $want ) {
			return (int) $p->ID;
		}
	}
	return 0;
}

function wwa_excerpt( $res ) {
	$lines   = array_slice( explode( "\n", $res['ringkasan'] ), 1, -1 );
	$excerpt = preg_replace( '/[\p{So}\x{FE0F}*]/u', '', implode( ' ', $lines ) );
	return wp_trim_words( trim( preg_replace( '/\s+/', ' ', $excerpt ) ), 40 );
}

/** Field tanggal terbit = tanggal warta (08.00 waktu situs), tidak pernah di masa depan. */
function wwa_date_fields( $tgl ) {
	if ( ! $tgl || ! wwa_opt( 'tgl_warta' ) ) {
		return array();
	}
	$tz  = wp_timezone();
	$dt  = new DateTimeImmutable( sprintf( '%04d-%02d-%02d 08:00:00', $tgl[0], $tgl[1], $tgl[2] ), $tz );
	$now = new DateTimeImmutable( 'now', $tz );
	if ( $dt > $now ) {
		$dt = $now;
	}
	return array(
		'post_date'     => $dt->format( 'Y-m-d H:i:s' ),
		'post_date_gmt' => $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
		'edit_date'     => true,
	);
}

function wwa_apply_meta( $id, $raw, $res ) {
	update_post_meta( $id, '_wwa_raw', wp_slash( $raw ) );
	if ( $res['tanggal'] ) {
		update_post_meta( $id, '_wwa_tanggal', vsprintf( '%04d-%02d-%02d', $res['tanggal'] ) );
	}
	$thumb = (int) wwa_opt( 'thumb' );
	if ( $thumb && ! has_post_thumbnail( $id ) ) {
		set_post_thumbnail( $id, $thumb );
	}
}

/** Warta baru dari halaman "Warta dari WA". */
function wwa_save( $raw, $status ) {
	$o   = wwa_opt();
	$res = wwa_build( $raw, wwa_build_opts() );
	$ymd = $res['tanggal'] ? vsprintf( '%04d-%02d-%02d', $res['tanggal'] ) : '';
	$id  = $ymd ? wwa_find_existing( $ymd ) : 0;

	$post = array(
		'post_title'   => $res['judul'],
		'post_content' => "<!-- wp:html -->\n" . $res['html'] . "\n<!-- /wp:html -->",
		'post_excerpt' => wwa_excerpt( $res ),
		'post_type'    => 'post',
	) + wwa_date_fields( $res['tanggal'] );
	if ( $id ) {
		$lama = get_post( $id );
		if ( $lama && ! get_post_meta( $id, '_wwa_raw', true ) && '' === (string) get_post_meta( $id, '_wwa_original', true ) ) {
			update_post_meta( $id, '_wwa_original', wp_slash( $lama->post_content ) );
			update_post_meta( $id, '_wwa_original_title', wp_slash( $lama->post_title ) );
			update_post_meta( $id, '_wwa_original_date', $lama->post_date . '|' . $lama->post_date_gmt );
		}
		$post['ID'] = $id;
		if ( 'publish' === $status || 'publish' !== get_post_status( $id ) ) {
			$post['post_status'] = $status;
		}
		$id = wp_update_post( wp_slash( $post ), true );
	} else {
		$post['post_status'] = $status;
		if ( $o['kategori'] ) {
			$post['post_category'] = array( (int) $o['kategori'] );
		}
		$id = wp_insert_post( wp_slash( $post ), true );
	}
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	wwa_apply_meta( $id, $raw, $res );
	return array( 'id' => $id, 'res' => $res );
}

/** Ambil teks WA untuk sebuah post: dari meta (warta baru) atau dari isi HTML lama. */
function wwa_source_for( $post ) {
	$raw = (string) get_post_meta( $post->ID, '_wwa_raw', true );
	if ( '' !== $raw ) {
		return array( $raw, 'raw' );
	}
	return array( wwa_html_to_text( $post->post_content ), 'html' );
}

/** Tanggal cadangan dari judul post, mis. "Warta Jemaat Minggu 13 September 2026". */
function wwa_title_date( $post ) {
	return wwa_find_date( $post->post_title );
}

/**
 * Proses ulang satu post di tempat (tanggal terbit, status & slug tetap).
 * @return true|string  true bila berhasil, atau alasan dilewati.
 */
function wwa_reprocess( $post ) {
	if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
		return 'dibuat dengan Elementor';
	}
	list( $raw, $src ) = wwa_source_for( $post );
	if ( '' === trim( $raw ) ) {
		return 'isi kosong';
	}
	$res = wwa_build( $raw, wwa_build_opts( wwa_title_date( $post ) ) );
	if ( $res['jumlah'] < 2 ) {
		return 'format tidak dikenali';
	}
	if ( 'html' === $src && '' === (string) get_post_meta( $post->ID, '_wwa_original', true ) ) {
		update_post_meta( $post->ID, '_wwa_original', wp_slash( $post->post_content ) );
		update_post_meta( $post->ID, '_wwa_original_title', wp_slash( $post->post_title ) );
	}
	if ( '' === (string) get_post_meta( $post->ID, '_wwa_original_date', true ) ) {
		update_post_meta( $post->ID, '_wwa_original_date', $post->post_date . '|' . $post->post_date_gmt );
	}
	$r = wp_update_post(
		wp_slash(
			array(
				'ID'           => $post->ID,
				'post_title'   => $res['judul'],
				'post_content' => "<!-- wp:html -->\n" . $res['html'] . "\n<!-- /wp:html -->",
				'post_excerpt' => wwa_excerpt( $res ),
			) + wwa_date_fields( $res['tanggal'] )
		),
		true
	);
	if ( is_wp_error( $r ) ) {
		return $r->get_error_message();
	}
	wwa_apply_meta( $post->ID, $raw, $res );
	return true;
}

function wwa_restore( $post ) {
	$orig = (string) get_post_meta( $post->ID, '_wwa_original', true );
	if ( '' === $orig ) {
		return false;
	}
	$upd = array(
		'ID'           => $post->ID,
		'post_content' => $orig,
		'post_title'   => (string) get_post_meta( $post->ID, '_wwa_original_title', true ),
		'post_excerpt' => '',
	);
	$od = explode( '|', (string) get_post_meta( $post->ID, '_wwa_original_date', true ) );
	if ( 2 === count( $od ) ) {
		$upd += array( 'post_date' => $od[0], 'post_date_gmt' => $od[1], 'edit_date' => true );
	}
	wp_update_post( wp_slash( $upd ) );
	foreach ( array( '_wwa_original', '_wwa_original_title', '_wwa_original_date', '_wwa_raw', '_wwa_tanggal' ) as $k ) {
		delete_post_meta( $post->ID, $k );
	}
	return true;
}

function wwa_category_posts() {
	$cat = (int) wwa_opt( 'kategori' );
	if ( ! $cat ) {
		return array();
	}
	return get_posts(
		array(
			'post_type'   => 'post',
			'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'cat'         => $cat,
			'numberposts' => -1,
			'orderby'     => 'date',
			'order'       => 'DESC',
		)
	);
}

/**
 * Setelah plugin diperbarui, render ulang otomatis semua warta yang sudah format baru
 * (yang punya teks WA tersimpan), supaya perbaikan tampilan langsung berlaku.
 */
add_action(
	'admin_init',
	function () {
		if ( get_option( 'wwa_rendered_ver' ) === WWA_VER || get_transient( 'wwa_rerender_lock' ) || ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		set_transient( 'wwa_rerender_lock', 1, 5 * MINUTE_IN_SECONDS );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$ids = get_posts(
			array(
				'post_type'   => 'post',
				'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'meta_key'    => '_wwa_raw',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			if ( true === wwa_reprocess( get_post( $id ) ) ) {
				++$n;
			}
		}
		update_option( 'wwa_rendered_ver', WWA_VER, false );
		delete_transient( 'wwa_rerender_lock' );
		if ( $n ) {
			set_transient( 'wwa_rerender_done', $n, 10 * MINUTE_IN_SECONDS );
		}
	}
);

add_action(
	'admin_notices',
	function () {
		$n = get_transient( 'wwa_rerender_done' );
		if ( $n && current_user_can( 'edit_others_posts' ) ) {
			delete_transient( 'wwa_rerender_done' );
			echo '<div class="notice notice-success is-dismissible"><p>Warta dari WhatsApp ' . esc_html( WWA_VER ) . ': ' . (int) $n . ' warta otomatis diperbarui ke tampilan terbaru.</p></div>';
		}
	}
);

/* ---------------------------------------------------------------- */
/* Menu admin                                                        */
/* ---------------------------------------------------------------- */

add_action(
	'admin_menu',
	function () {
		$hook = add_posts_page( 'Warta dari WhatsApp', 'Warta dari WA', 'edit_posts', 'warta-wa', 'wwa_page' );
		add_action(
			'admin_enqueue_scripts',
			function ( $h ) use ( $hook ) {
				if ( $h === $hook ) {
					wp_enqueue_style( 'wwa', WWA_URL . 'assets/warta.css', array(), WWA_VER );
					wp_enqueue_script( 'wwa', WWA_URL . 'assets/warta.js', array(), WWA_VER, true );
				}
			}
		);
	}
);

add_filter(
	'post_row_actions',
	function ( $actions, $post ) {
		if ( get_post_meta( $post->ID, '_wwa_raw', true ) && current_user_can( 'edit_post', $post->ID ) ) {
			$actions['wwa'] = '<a href="' . esc_url( admin_url( 'edit.php?page=warta-wa&edit=' . $post->ID ) ) . '">Edit dari teks WA</a>';
		}
		return $actions;
	},
	10,
	2
);

function wwa_page() {
	$raw     = '';
	$notice  = '';
	$preview = null;
	$saved   = null;
	$can_all = current_user_can( 'edit_others_posts' );

	// Pengaturan.
	if ( isset( $_POST['wwa_settings_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['wwa_settings_nonce'] ), 'wwa_settings' ) && current_user_can( 'manage_options' ) ) {
		update_option(
			'wwa_settings',
			array(
				'kategori'      => absint( $_POST['kategori'] ?? 0 ),
				'label_liturgi' => empty( $_POST['label_liturgi'] ) ? 0 : 1,
				'thumb'         => absint( $_POST['thumb'] ?? 0 ),
				'full'          => empty( $_POST['full'] ) ? 0 : 1,
				'cover'         => empty( $_POST['cover'] ) ? 0 : 1,
				'tgl_warta'     => empty( $_POST['tgl_warta'] ) ? 0 : 1,
			)
		);
		wp_safe_redirect( admin_url( 'edit.php?page=warta-wa&saved_settings=1' ) );
		exit;
	}
	if ( ! empty( $_GET['saved_settings'] ) ) {
		$notice = '<div class="notice notice-success"><p>Pengaturan disimpan.</p></div>';
	}

	// Konversi / proses ulang / kembalikan massal.
	if ( $can_all && isset( $_POST['wwa_bulk_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['wwa_bulk_nonce'] ), 'wwa_bulk' ) ) {
		$mode = sanitize_key( $_POST['wwa_bulk'] ?? '' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$ok   = 0;
		$skip = array();
		foreach ( wwa_category_posts() as $p ) {
			if ( 'restore' === $mode ) {
				$ok += wwa_restore( $p ) ? 1 : 0;
				continue;
			}
			$r = wwa_reprocess( $p );
			if ( true === $r ) {
				++$ok;
			} else {
				$skip[] = '<a href="' . esc_url( get_edit_post_link( $p->ID ) ) . '">' . esc_html( $p->post_title ) . '</a> (' . esc_html( $r ) . ')';
			}
		}
		$notice = '<div class="notice notice-success"><p>' . ( 'restore' === $mode ? 'Dikembalikan ke versi lama: ' : 'Diproses: ' ) . $ok . ' warta.</p>'
			. ( $skip ? '<p>Dilewati (' . count( $skip ) . '): ' . implode( ', ', $skip ) . '</p>' : '' ) . '</div>';
	}

	// Pratinjau konversi satu post lama.
	$conv_preview = null;
	if ( ! empty( $_GET['cek'] ) && current_user_can( 'edit_post', absint( $_GET['cek'] ) ) ) {
		$p = get_post( absint( $_GET['cek'] ) );
		if ( $p ) {
			list( $src_text ) = wwa_source_for( $p );
			$conv_preview     = array( 'post' => $p, 'res' => wwa_build( $src_text, wwa_build_opts( wwa_title_date( $p ) ) ), 'text' => $src_text );
		}
	}

	if ( ! empty( $_GET['edit'] ) && current_user_can( 'edit_post', absint( $_GET['edit'] ) ) ) {
		$raw = (string) get_post_meta( absint( $_GET['edit'] ), '_wwa_raw', true );
	}

	if ( isset( $_POST['wwa_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['wwa_nonce'] ), 'wwa_go' ) ) {
		$raw    = sanitize_textarea_field( wp_unslash( $_POST['wwa_raw'] ?? '' ) );
		$action = sanitize_key( $_POST['wwa_action'] ?? 'preview' );
		if ( '' === trim( $raw ) ) {
			$notice = '<div class="notice notice-error"><p>Teks warta masih kosong. Tempel dulu pesan dari WhatsApp.</p></div>';
		} elseif ( 'preview' === $action ) {
			$preview = wwa_build( $raw, wwa_build_opts() );
		} else {
			$status = ( 'publish' === $action && current_user_can( 'publish_posts' ) ) ? 'publish' : 'draft';
			$saved  = wwa_save( $raw, $status );
			if ( is_wp_error( $saved ) ) {
				$notice = '<div class="notice notice-error"><p>Gagal menyimpan: ' . esc_html( $saved->get_error_message() ) . '</p></div>';
				$saved  = null;
			}
		}
	}
	?>
	<div class="wrap">
		<h1 style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">Warta dari WhatsApp
			<span style="font-size:13px;font-weight:400;color:#646970">versi <?php echo esc_html( WWA_VER ); ?></span>
			<?php if ( current_user_can( 'update_plugins' ) ) : ?>
				<a class="page-title-action" href="<?php echo esc_url( wwa_check_update_url() ); ?>">Cek update</a>
			<?php endif; ?>
		</h1>
		<?php echo $notice; // phpcs:ignore ?>

		<?php if ( $saved ) : ?>
			<?php
			$st   = get_post_status( $saved['id'] );
			$link = get_permalink( $saved['id'] );
			$wa   = $saved['res']['ringkasan'] . "\n" . $link;
			?>
			<div class="notice notice-success" style="padding:14px 16px">
				<p style="font-size:15px;margin:0 0 10px"><strong><?php echo 'publish' === $st ? 'Warta terbit.' : 'Draft tersimpan.'; ?></strong>
					<a href="<?php echo esc_url( $link ); ?>" target="_blank"><?php echo 'publish' === $st ? 'Lihat halaman' : 'Pratinjau'; ?></a> ·
					<a href="<?php echo esc_url( get_edit_post_link( $saved['id'] ) ); ?>">Buka di editor</a></p>
				<?php if ( 'publish' === $st ) : ?>
					<p style="margin:0 0 6px">Ringkasan untuk dikirim ke grup WA:</p>
					<textarea rows="9" style="width:100%;max-width:640px;font-family:monospace"><?php echo esc_textarea( $wa ); ?></textarea>
					<p style="margin:8px 0 0">
						<button type="button" class="button button-primary" data-wwa-copy="<?php echo esc_attr( $wa ); ?>">Salin ringkasan</button>
						<a class="button" target="_blank" href="https://wa.me/?text=<?php echo rawurlencode( $wa ); ?>">Kirim lewat WhatsApp</a>
					</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<form method="post" style="max-width:900px">
			<?php wp_nonce_field( 'wwa_go', 'wwa_nonce' ); ?>
			<p>Di WhatsApp: tekan lama pesan warta → <em>Salin</em>. Lalu tempel di sini. Kalau warta dengan tanggal yang sama sudah ada, postingannya akan diperbarui (tidak dobel).</p>
			<textarea name="wwa_raw" rows="16" style="width:100%;font-family:monospace;font-size:13px" placeholder="WARTA JEMAAT GKKK JAYAPURA&#10;...&#10;*MINGGU, 29 NOVEMBER 2026*&#10;&#10;*A. AYAT EMAS MINGGU INI*&#10;..."><?php echo esc_textarea( $raw ); ?></textarea>
			<p>
				<button class="button button-large" name="wwa_action" value="preview">Pratinjau</button>
				<button class="button button-large" name="wwa_action" value="draft">Simpan draft</button>
				<?php if ( current_user_can( 'publish_posts' ) ) : ?>
					<button class="button button-primary button-large" name="wwa_action" value="publish">Terbitkan</button>
				<?php endif; ?>
			</p>
		</form>

		<?php if ( $preview ) : ?>
			<h2>Pratinjau: <?php echo esc_html( $preview['judul'] ); ?></h2>
			<div style="background:#f0f0f1;padding:16px;border-radius:12px;max-width:920px"><?php echo $preview['html']; // phpcs:ignore -- HTML sudah di-escape di parser ?></div>
		<?php endif; ?>

		<?php if ( $can_all ) : ?>
			<?php
			$all   = wwa_category_posts();
			$lama  = array_filter( $all, function ( $p ) { return ! get_post_meta( $p->ID, '_wwa_raw', true ); } );
			$baru  = count( $all ) - count( $lama );
			$bisa_kembali = array_filter( $all, function ( $p ) { return get_post_meta( $p->ID, '_wwa_original', true ); } );
			?>
			<hr style="margin:32px 0 20px">
			<h2>Warta lama di kategori</h2>
			<p>Total <strong><?php echo count( $all ); ?></strong> warta: <strong><?php echo $baru; ?></strong> sudah format baru, <strong><?php echo count( $lama ); ?></strong> masih format lama.
				Isi asli warta lama disimpan, jadi semuanya bisa dikembalikan.</p>

			<form method="get" style="margin:0 0 14px">
				<input type="hidden" name="page" value="warta-wa">
				<label>Cek dulu satu warta:
					<select name="cek">
						<?php foreach ( $all as $p ) : ?>
							<option value="<?php echo (int) $p->ID; ?>" <?php selected( $conv_preview && $conv_preview['post']->ID === $p->ID ); ?>><?php echo esc_html( get_the_date( 'Y-m-d', $p ) . ' · ' . $p->post_title . ( get_post_meta( $p->ID, '_wwa_raw', true ) ? ' ✓' : '' ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button class="button">Lihat hasil konversi</button>
			</form>

			<form method="post" style="display:inline-block;margin-right:8px">
				<?php wp_nonce_field( 'wwa_bulk', 'wwa_bulk_nonce' ); ?>
				<button class="button button-primary" name="wwa_bulk" value="all" onclick="return confirm('Ubah semua <?php echo count( $all ); ?> warta di kategori ke desain baru? Isi asli tetap disimpan dan bisa dikembalikan.')">Ubah semua ke desain baru (<?php echo count( $all ); ?>)</button>
			</form>
			<?php if ( $bisa_kembali ) : ?>
				<form method="post" style="display:inline-block">
					<?php wp_nonce_field( 'wwa_bulk', 'wwa_bulk_nonce' ); ?>
					<button class="button" name="wwa_bulk" value="restore" onclick="return confirm('Kembalikan <?php echo count( $bisa_kembali ); ?> warta ke isi aslinya?')">Kembalikan ke versi lama (<?php echo count( $bisa_kembali ); ?>)</button>
				</form>
			<?php endif; ?>
			<p class="description">"Ubah semua" juga memproses ulang warta yang sudah format baru, misalnya setelah plugin diperbarui. Tanggal terbit, alamat (slug) dan status tidak berubah.</p>

			<?php if ( $conv_preview ) : ?>
				<h3>Hasil konversi: <?php echo esc_html( $conv_preview['post']->post_title ); ?></h3>
				<?php if ( $conv_preview['res']['jumlah'] < 2 ) : ?>
					<div class="notice notice-warning inline"><p>Formatnya tidak dikenali, jadi warta ini akan dilewati saat konversi massal.</p></div>
				<?php endif; ?>
				<div style="display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap">
					<div style="flex:2 1 600px;background:#f0f0f1;padding:16px;border-radius:12px"><?php echo $conv_preview['res']['html']; // phpcs:ignore ?></div>
					<details style="flex:1 1 280px"><summary style="cursor:pointer">Teks sumber yang terbaca</summary><pre style="white-space:pre-wrap;font-size:12px;background:#fff;padding:10px;max-height:900px;overflow:auto"><?php echo esc_html( $conv_preview['text'] ); ?></pre></details>
				</div>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( current_user_can( 'manage_options' ) ) : $o = wwa_opt(); ?>
			<details style="margin-top:28px;max-width:900px">
				<summary style="cursor:pointer;font-weight:600">Pengaturan</summary>
				<form method="post" style="margin-top:10px">
					<?php wp_nonce_field( 'wwa_settings', 'wwa_settings_nonce' ); ?>
					<table class="form-table" role="presentation">
						<tr><th>Kategori warta</th><td>
							<?php wp_dropdown_categories( array( 'name' => 'kategori', 'selected' => $o['kategori'], 'hide_empty' => 0, 'show_option_none' => '— pilih —', 'option_none_value' => 0 ) ); ?>
						</td></tr>
						<tr><th>Label kalender gerejawi</th><td>
							<label><input type="checkbox" name="label_liturgi" value="1" <?php checked( $o['label_liturgi'] ); ?>> Tampilkan nama minggu (mis. "Minggu Adven I"). Warna header tetap mengikuti masa gerejawi.</label>
						</td></tr>
						<tr><th>Tampilan penuh</th><td>
							<label><input type="checkbox" name="full" value="1" <?php checked( $o['full'] ); ?>> Di halaman warta, sembunyikan judul/breadcrumb bawaan template dan lebarkan area isi (maks. 1200px).</label>
						</td></tr>
						<tr><th>Tanggal terbit</th><td>
							<label><input type="checkbox" name="tgl_warta" value="1" <?php checked( $o['tgl_warta'] ); ?>> Samakan tanggal terbit dengan tanggal warta (pukul 08.00). Berlaku saat menerbitkan dan saat "Ubah semua". Warta untuk tanggal yang belum tiba memakai waktu sekarang supaya tidak terjadwal.</label>
						</td></tr>
						<tr><th>Cover</th><td>
							<label><input type="checkbox" name="cover" value="1" <?php checked( $o['cover'] ); ?>> Tampilkan gambar unggulan sebagai cover di paling atas warta.</label>
						</td></tr>
						<tr><th>Gambar unggulan default</th><td>
							<input type="number" name="thumb" value="<?php echo esc_attr( $o['thumb'] ); ?>" class="small-text"> ID gambar di Media.
							<?php if ( $o['thumb'] ) : ?><br><?php echo wp_get_attachment_image( $o['thumb'], 'medium', false, array( 'style' => 'margin-top:8px;border-radius:8px;max-width:240px;height:auto' ) ); ?><?php endif; ?>
							<p class="description">Dipasang otomatis ke warta yang belum punya gambar unggulan. Kosong/0 = pakai Warta-Jemaat.jpg (Mei 2024).</p>
						</td></tr>
					</table>
					<?php submit_button( 'Simpan pengaturan' ); ?>
				</form>
			</details>
		<?php endif; ?>
	</div>
	<?php
}

/* ---------------------------------------------------------------- */
/* Front-end                                                         */
/* ---------------------------------------------------------------- */

function wwa_is_warta_page() {
	return is_singular() && get_post_meta( get_queried_object_id(), '_wwa_raw', true );
}

add_filter(
	'body_class',
	function ( $c ) {
		if ( wwa_is_warta_page() ) {
			$c[] = 'wwa-warta-page';
			if ( wwa_opt( 'full' ) ) {
				$c[] = 'wwa-full';
			}
		}
		return $c;
	}
);

/* Cover: gambar unggulan disisipkan di awal blok warta (ikut berubah bila gambar unggulan diganti). */
add_filter(
	'the_content',
	function ( $content ) {
		if ( ! wwa_opt( 'cover' ) || false === strpos( $content, 'id="wwa-warta"' ) || false !== strpos( $content, 'gw-cover' ) ) {
			return $content;
		}
		$id = get_the_ID();
		if ( ! $id || ! has_post_thumbnail( $id ) ) {
			return $content;
		}
		$img = get_the_post_thumbnail(
			$id,
			'full',
			array(
				'loading'       => 'eager',
				'fetchpriority' => 'high',
				'alt'           => esc_attr( get_the_title( $id ) ),
				'sizes'         => '(max-width: 1240px) 100vw, 1200px',
			)
		);
		return preg_replace( '/(<div id="wwa-warta"[^>]*>)/', '$1<figure class="gw-cover">' . str_replace( '$', '\$', $img ) . '</figure>', $content, 1 );
	},
	20
);

add_action(
	'wp_enqueue_scripts',
	function () {
		if ( wwa_is_warta_page() ) {
			wp_enqueue_style( 'wwa', WWA_URL . 'assets/warta.css', array(), WWA_VER );
			wp_enqueue_script( 'wwa', WWA_URL . 'assets/warta.js', array(), WWA_VER, true );
		}
	}
);
