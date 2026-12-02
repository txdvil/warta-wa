<?php
/**
 * Parser + renderer warta WhatsApp → HTML.
 * Murni PHP (tanpa fungsi WordPress) supaya bisa diuji di luar WP.
 */
if ( ! defined( 'WWA_PARSER' ) ) {
	define( 'WWA_PARSER', 1 );
}

function wwa_e( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}

const WWA_BULAN = array( 'januari' => 1, 'februari' => 2, 'maret' => 3, 'april' => 4, 'mei' => 5, 'juni' => 6, 'juli' => 7, 'agustus' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'desember' => 12 );
const WWA_BULAN_NAMA = array( 1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember' );
const WWA_HARI = 'MINGGU|SENIN|SELASA|RABU|KAMIS|JUMAT|JUM\'AT|SABTU';

/** Rapikan teks: tab → spasi, spasi ganda, karakter tak terlihat. */
function wwa_norm( $s ) {
	$s = str_replace( array( "\r\n", "\r", "\t", "\xC2\xA0", "\xE2\x80\x8B" ), array( "\n", "\n", ' ', ' ', '' ), $s );
	return $s;
}

function wwa_strip_marks( $s ) {
	$s = str_replace( array( '*', '_', '~' ), '', $s );
	return trim( preg_replace( '/\s+/u', ' ', $s ) );
}

/** "KEBAKTIAN UMUM I" → "Kebaktian Umum I" (angka romawi dipertahankan). */
function wwa_title( $s ) {
	$s = wwa_strip_marks( $s );
	if ( preg_match( '/\p{Ll}/u', $s ) ) {
		return $s; // sudah campuran huruf besar-kecil
	}
	$words = explode( ' ', mb_strtolower( $s, 'UTF-8' ) );
	foreach ( $words as &$w ) {
		if ( preg_match( '/^(i|ii|iii|iv|v|vi|vii|viii|ix|x|xi|xii)[\.,:]?$/', $w ) ) {
			$w = strtoupper( $w );
		} elseif ( in_array( $w, array( 'dan', '&', 'di', 'ke', 'dari' ), true ) ) {
			continue;
		} else {
			$w = mb_strtoupper( mb_substr( $w, 0, 1 ) ) . mb_substr( $w, 1 );
		}
	}
	return rtrim( implode( ' ', $words ), '.' );
}

/** Format inline ala WA: *tebal*, _miring_, nomor HP → link WA. */
function wwa_inline( $s ) {
	$s = wwa_e( trim( preg_replace( '/ {2,}/', ' ', $s ) ) );
	$s = preg_replace( '/\*([^*\n]+?)\*/u', '<strong>$1</strong>', $s );
	$s = preg_replace( '/(^|[\s(])_([^_\n]+?)_(?=$|[\s.,!?;:)])/u', '$1<em>$2</em>', $s );
	$s = preg_replace_callback(
		'/(?<![\d])(\+?62|0)(8\d{1,2})[\s\-]?(\d{3,4})[\s\-]?(\d{3,5})(?!\d)/',
		function ( $m ) {
			$num = '62' . $m[2] . $m[3] . $m[4];
			return '<a href="https://wa.me/' . $num . '">' . $m[0] . '</a>';
		},
		$s
	);
	return $s;
}

/** Render blok teks bebas: paragraf, daftar berpoin, daftar bernomor. */
function wwa_render_text( array $lines ) {
	$out  = '';
	$buf  = array();
	$list = null; // array('type'=>'ul'|'ol','items'=>[])
	$flush_p = function () use ( &$buf, &$out ) {
		if ( $buf ) {
			$out .= '<p>' . implode( '<br>', array_map( 'wwa_inline', $buf ) ) . "</p>\n";
			$buf  = array();
		}
	};
	$flush_l = function () use ( &$list, &$out ) {
		if ( $list ) {
			$out .= '<' . $list['type'] . '>';
			foreach ( $list['items'] as $it ) {
				$out .= '<li>' . wwa_inline( $it ) . '</li>';
			}
			$out .= '</' . $list['type'] . ">\n";
			$list = null;
		}
	};
	foreach ( $lines as $raw ) {
		$t = trim( $raw );
		if ( '' === $t ) {
			$flush_p();
			$flush_l();
			continue;
		}
		if ( ( preg_match( '/^(?:[-–—•·▪►➤✓✔]|\*(?=\s))\s*(\S.*)$/u', $t, $m ) || preg_match( '/^[\p{So}\p{Cs}][\x{FE0F}\x{200D}\p{So}]*\s*(\S.*)$/u', $t, $m ) ) && ! preg_match( '/^\*[^*\s][^*]*\*$/', $t ) ) {
			$flush_p();
			if ( ! $list || 'ul' !== $list['type'] ) {
				$flush_l();
				$list = array( 'type' => 'ul', 'items' => array() );
			}
			$list['items'][] = trim( $m[1] );
		} elseif ( preg_match( '/^(\d{1,2})[\.\)]\s+(.+)$/', $t, $m ) ) {
			$flush_p();
			if ( ! $list || 'ol' !== $list['type'] ) {
				$flush_l();
				$list = array( 'type' => 'ol', 'items' => array() );
			}
			$list['items'][] = trim( $m[2] );
		} elseif ( $list && preg_match( '/^\s{2,}/', $raw ) ) {
			$list['items'][ count( $list['items'] ) - 1 ] .= ' ' . $t; // lanjutan item
		} else {
			$flush_l();
			$buf[] = $t;
		}
	}
	$flush_p();
	$flush_l();
	return $out;
}

/** Cari tanggal "MINGGU, 29 NOVEMBER 2026" → [Y,m,d] */
function wwa_find_date( $s ) {
	if ( preg_match( '/(' . WWA_HARI . ')?\s*,?\s*(\d{1,2})\s+(' . implode( '|', array_keys( WWA_BULAN ) ) . ')\s+(\d{4})/iu', $s, $m ) ) {
		return array( (int) $m[4], WWA_BULAN[ mb_strtolower( $m[3] ) ], (int) $m[2] );
	}
	return null;
}

function wwa_fmt_date( $d, $with_day = true ) {
	$ts   = gmmktime( 0, 0, 0, $d[1], $d[2], $d[0] );
	$hari = array( 'Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu' )[ (int) gmdate( 'w', $ts ) ];
	return ( $with_day ? $hari . ', ' : '' ) . $d[2] . ' ' . WWA_BULAN_NAMA[ $d[1] ] . ' ' . $d[0];
}

/* ------------------------------------------------------------------ */
/* Kalender gerejawi (untuk warna & label)                             */
/* ------------------------------------------------------------------ */

function wwa_easter( $y ) {
	$a = $y % 19; $b = intdiv( $y, 100 ); $c = $y % 100; $d = intdiv( $b, 4 ); $e = $b % 4;
	$f = intdiv( $b + 8, 25 ); $g = intdiv( $b - $f + 1, 3 ); $h = ( 19 * $a + $b - $d - $g + 15 ) % 30;
	$i = intdiv( $c, 4 ); $k = $c % 4; $l = ( 32 + 2 * $e + 2 * $i - $h - $k ) % 7;
	$m = intdiv( $a + 11 * $h + 22 * $l, 451 );
	$mon = intdiv( $h + $l - 7 * $m + 114, 31 ); $day = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;
	return gmmktime( 0, 0, 0, $mon, $day, $y );
}

function wwa_roman( $n ) {
	return array( 1 => 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII' )[ $n ] ?? (string) $n;
}

/** @return array{0:string,1:string} [tema warna, label] */
function wwa_liturgi( $d ) {
	if ( ! $d ) {
		return array( 'ungu', '' );
	}
	$day = 86400;
	$ts  = gmmktime( 0, 0, 0, $d[1], $d[2], $d[0] );
	$y   = $d[0];
	$c24 = gmmktime( 0, 0, 0, 12, 24, $y );
	$adv1 = $c24 - (int) gmdate( 'w', $c24 ) * $day - 21 * $day;
	if ( $ts >= $adv1 && $ts <= $c24 ) {
		return array( 'ungu', 'Minggu Adven ' . wwa_roman( intdiv( $ts - $adv1, 7 * $day ) + 1 ) );
	}
	if ( $ts >= gmmktime( 0, 0, 0, 12, 25, $y ) || $ts <= gmmktime( 0, 0, 0, 1, 5, $y ) ) {
		return array( 'emas', 'Masa Natal' );
	}
	$easter = wwa_easter( $y );
	$ash    = $easter - 46 * $day;
	if ( $ts >= $ash && $ts < $easter ) {
		if ( $ts >= $easter - 7 * $day ) {
			return array( 'ungu', 'Minggu Palma' );
		}
		$n = intdiv( $ts - ( $ash + 4 * $day ), 7 * $day ) + 1;
		return array( 'ungu', $n >= 1 ? 'Minggu Prapaskah ' . wwa_roman( $n ) : 'Masa Prapaskah' );
	}
	$pent = $easter + 49 * $day;
	if ( $ts >= $easter && $ts < $pent ) {
		$n = intdiv( $ts - $easter, 7 * $day ) + 1;
		return array( 'emas', 1 === $n ? 'Minggu Paskah' : 'Minggu Paskah ' . wwa_roman( $n ) );
	}
	if ( $ts >= $pent && $ts < $pent + 7 * $day ) {
		return array( 'merah', 'Minggu Pentakosta' );
	}
	return array( 'hijau', '' );
}

/* ------------------------------------------------------------------ */
/* Pemecah bagian                                                      */
/* ------------------------------------------------------------------ */

function wwa_parse( $text ) {
	$lines = explode( "\n", wwa_norm( $text ) );
	$w     = array(
		'gereja'   => 'GKKK Jayapura',
		'alamat'   => '',
		'bank'     => '',
		'rekening' => '',
		'tanggal'  => null,
		'sections' => array(),
	);
	$cur = null;
	foreach ( $lines as $line ) {
		$t = trim( $line );
		$plain = wwa_strip_marks( $t );
		// Judul bagian: "*A. AYAT EMAS*" — huruf + titik + teks tanpa huruf kecil.
		if ( preg_match( '/^\*?\s*([A-Z])\s*\.\s+(.+?)\s*\*?\s*$/u', $t, $m ) && mb_strlen( $m[2] ) > 2
			&& ( ! preg_match( '/\p{Ll}/u', wwa_strip_marks( $m[2] ) ) || preg_match( '/^\p{Lu}{3,}(?:\s+\p{Lu}{2,}|,)/u', wwa_strip_marks( $m[2] ) ) ) ) {
			if ( $cur ) {
				$w['sections'][] = $cur;
			}
			$cur = array( 'huruf' => $m[1], 'judul' => wwa_strip_marks( $m[2] ), 'lines' => array() );
			continue;
		}
		if ( null === $cur ) {
			// Bagian pembuka (sebelum A.)
			if ( '' === $plain || preg_match( '/^[=\-_]{3,}$/', $plain ) ) {
				continue;
			}
			if ( preg_match( '/no\.?\s*rek(?:ening)?\.?\s*(?:([A-Za-z]{2,10})\s*)?[:.]?\s*([\d][\d .\-]{5,})/iu', $plain, $m ) ) {
				$w['bank']     = strtoupper( $m[1] ?? '' );
				$w['rekening'] = preg_replace( '/\D/', '', $m[2] );
			} elseif ( preg_match( '/^warta jemaat\s+(.+)$/iu', $plain, $m ) ) {
				$w['gereja'] = preg_replace_callback( '/\b(\w)(\w*)\b/u', function ( $x ) {
					return preg_match( '/^[A-Z]{2,5}$/', $x[0] ) && 'JAYAPURA' !== $x[0] ? $x[0] : mb_strtoupper( $x[1] ) . mb_strtolower( $x[2] );
				}, $m[1] );
			} elseif ( ! $w['tanggal'] && ( $d = wwa_find_date( $plain ) ) ) {
				$w['tanggal'] = $d;
			} elseif ( preg_match( '/^(jl|jln|jalan)\b/i', $plain ) ) {
				$w['alamat'] = $plain;
			}
			continue;
		}
		$cur['lines'][] = rtrim( $line );
	}
	if ( $cur ) {
		$w['sections'][] = $cur;
	}
	foreach ( $w['sections'] as &$s ) {
		$j = mb_strtoupper( $s['judul'] );
		if ( false !== strpos( $j, 'AYAT' ) ) {
			$s['tipe'] = 'ayat';
		} elseif ( false !== strpos( $j, 'KEHADIRAN' ) ) {
			$s['tipe'] = 'kehadiran';
		} elseif ( false !== strpos( $j, 'JADWAL' ) || false !== strpos( $j, 'PETUGAS' ) ) {
			$s['tipe'] = 'jadwal';
		} elseif ( false !== strpos( $j, 'POKOK DOA' ) ) {
			$s['tipe'] = 'doa';
		} elseif ( preg_match( '/\bHUT\b|ULANG TAHUN/', $j ) ) {
			$s['tipe'] = 'hut';
		} elseif ( preg_match( '/^(' . WWA_HARI . ')\b/u', $j ) && wwa_find_date( $j ) ) {
			$s['tipe'] = 'agenda';
		} else {
			$s['tipe'] = 'info';
		}
	}
	return $w;
}

/* ------------------------------------------------------------------ */
/* Renderer per tipe                                                   */
/* ------------------------------------------------------------------ */

function wwa_h2( $icon, $judul, $sub = '' ) {
	return '<h2>' . wwa_ic( $icon ) . '<span>' . wwa_e( $judul ) . '</span>' . ( $sub ? '<small>' . wwa_e( $sub ) . '</small>' : '' ) . "</h2>\n";
}

function wwa_ic( $t ) {
	return '<span class="ic ic-' . $t . '" aria-hidden="true"></span>';
}

/** "51 orang" atau "–". */
function wwa_jml( $n, $unit = 'orang' ) {
	return '' === (string) $n ? '–' : $n . ' ' . ( $unit ? $unit : 'orang' );
}

/** Angka rupiah tanpa "Rp" (ikon koin menggantikannya). */
function wwa_angka( $s ) {
	$n = preg_replace( '/\D/', '', $s );
	return '' === $n ? '–' : number_format( (int) $n, 0, ',', '.' );
}

/** "Kebaktian Umum I" → "KU I". */
function wwa_singkat( $s ) {
	return preg_replace( array( '/^Kebaktian Umum\s*/i', '/^Kebaktian\s*/i' ), array( 'KU ', '' ), $s );
}

function wwa_rupiah( $s ) {
	$n = preg_replace( '/\D/', '', $s );
	return '' === $n ? '–' : 'Rp ' . number_format( (int) $n, 0, ',', '.' );
}

function wwa_r_ayat( $s ) {
	$ref = '';
	$txt = array();
	$re  = '/^(.{2,40}?\d+\s*:\s*\d+(?:\s*[-–,]\s*\d+)*(?:\s*\([A-Za-z]{2,6}\))?)\s*(.*)$/u';
	foreach ( $s['lines'] as $l ) {
		$p = wwa_strip_marks( $l );
		if ( '' === $p ) {
			continue;
		}
		if ( ! $ref && ! $txt && preg_match( $re, $p, $m ) && ! preg_match( '/\p{Ll}{3,}\s+\p{Ll}{3,}\s+\p{Ll}{3,}.*\d+\s*:/u', $m[1] ) ) {
			$ref = trim( $m[1] );
			if ( '' !== trim( $m[2] ) ) {
				$txt[] = trim( $m[2] );
			}
		} else {
			$txt[] = $p;
		}
	}
	$kutip = trim( implode( ' ', $txt ), " \"“”'" );
	if ( '' !== $kutip ) {
		$kutip = mb_strtoupper( mb_substr( $kutip, 0, 1 ) ) . mb_substr( $kutip, 1 );
	}
	$label = wwa_title( $s['judul'] );
	return '<section class="gw-ayat">' . wwa_ic( 'book' ) . '<div><blockquote>&ldquo;' . wwa_e( $kutip ) . '&rdquo;</blockquote><cite>'
		. wwa_e( $ref ? $ref . ' · ' . $label : $label ) . "</cite></div></section>\n";
}

/** Ambil angka-angka dari satu potong teks kehadiran. @return bool dikenali */
function wwa_k_counts( $text, array &$g, $carry = '' ) {
	$ok = false;
	foreach ( preg_split( '/\s*,\s*(?![\d]{3})/', $text ) as $part ) {
		$part = trim( $part, " \t.,;" );
		if ( '' === $part ) {
			continue;
		}
		if ( preg_match( '/^hadir\s*:?\s*(\d*)\s*(orang|anak|jiwa)?$/i', $part, $m ) ) {
			$g['hadir'] = $m[1];
			if ( ! empty( $m[2] ) ) {
				$g['unit'] = strtolower( $m[2] );
			}
		} elseif ( preg_match( '/^(.*?)\s*:?\s*Rp\.?\s*([\d.,]+)\s*(?:,-)?$/i', $part, $m ) ) {
			$lbl = trim( trim( $carry . ' ' . $m[1] ), ' :' );
			$lbl = preg_replace( '/^kolekte\s*(\d)\s*\.?$/i', 'Kolekte $1', $lbl );
			$g['rows'][] = array( '' === $lbl ? 'Persembahan' : mb_strtoupper( mb_substr( $lbl, 0, 1 ) ) . mb_substr( $lbl, 1 ), $m[2] );
			$carry = '';
		} elseif ( preg_match( '/^(\d+)\s*(orang|anak|jiwa)$/i', $part, $m ) && '' === $g['hadir'] ) {
			$g['hadir'] = $m[1];
			$g['unit']  = strtolower( $m[2] );
		} elseif ( preg_match( '/^(\d+)\s+(\p{L}[\p{L}\s\/]*)$/u', $part, $m ) ) {
			$g['n'][] = array( mb_strtoupper( mb_substr( $m[2], 0, 1 ) ) . mb_substr( $m[2], 1 ), $m[1], 'orang' );
		} elseif ( preg_match( '/^(\p{L}[\p{L}\s\/\.]{0,30}?)\s*:?\s*(\d*)\s*(orang|anak|jiwa)?$/iu', $part, $m ) && mb_strlen( $m[1] ) <= 20
			&& ( '' !== $m[2] || ! preg_match( '/[\s\/]/', trim( $m[1] ) ) ) ) {
			$g['n'][] = array( mb_strtoupper( mb_substr( trim( $m[1] ), 0, 1 ) ) . mb_substr( trim( $m[1] ), 1 ), $m[2], strtolower( $m[3] ?? '' ) ?: 'orang' );
		} else {
			return false;
		}
		$ok = true;
	}
	return $ok;
}

function wwa_r_kehadiran( $s ) {
	$groups = array(); // urutan tampil: kebaktian dulu, lalu komisi/rayon per label
	$stat   = null;
	$mode   = 'normal';
	$label  = 'Komisi & Rayon';
	$cur    = -1;
	$carry  = '';
	$posBase = null;
	$new_group = function ( $nama, $kind ) use ( &$groups, &$cur, &$label ) {
		$groups[] = array( 'kind' => $kind, 'label' => $label, 'nama' => $nama, 'hadir' => '', 'unit' => 'orang', 'rows' => array(), 'n' => array(), 'notes' => array() );
		$cur      = count( $groups ) - 1;
	};
	foreach ( $s['lines'] as $l ) {
		$p = wwa_strip_marks( $l );
		if ( '' === $p ) {
			continue;
		}
		// "* Komisi Anak I" = poin (bukan teks tebal *...*).
		$bullet = (bool) preg_match( '/^\*\s+[^*]+$/u', trim( $l ) );
		if ( preg_match( '/^(?:[-–—•·▪►➤]|[\p{So}][\x{FE0F}]?)\s*(\S.*)$/u', $p, $m ) ) {
			$p      = trim( $m[1] );
			$bullet = true;
		}
		if ( preg_match( '/statistik/i', $p ) ) {
			$mode    = 'stat';
			$stat    = array( 'judul' => wwa_title( $p ), 'items' => array() );
			$posBase = null;
			continue;
		}
		if ( 'stat' === $mode ) {
			if ( preg_match( '/^\d+\s*[\.\)]\s*(.+?)\s*(?::\s*(.*))?$/', $p, $m ) ) {
				$raw = trim( $m[2] ?? '' );
				$stat['items'][] = array( 'nama' => trim( $m[1] ), 'n' => preg_match( '/(\d+)/', $raw, $x ) ? $x[1] : '', 'kosong' => '' === $raw );
				$posBase = trim( $m[1] );
				continue;
			}
			if ( $posBase && preg_match( '/^(\p{L}[\p{L}\s]*?\s*\d?)\s*:?\s+(\d+)\s*(orang|anak|jiwa)?\.?$/iu', $p, $m ) && ! $bullet ) {
				$last = end( $stat['items'] );
				if ( $last && $last['nama'] === $posBase && $last['kosong'] ) {
					array_pop( $stat['items'] );
				}
				$stat['items'][] = array( 'nama' => $posBase . ' ' . preg_replace( '/\bku\b/i', 'KU', trim( $m[1] ) ), 'n' => $m[2], 'kosong' => false );
				continue;
			}
			if ( preg_match( '/^(orang|anak|jiwa)\.?$/i', $p ) ) {
				continue;
			}
			$mode = 'normal'; // keluar dari statistik, proses baris ini seperti biasa
		}
		// Label grup, mis. "PERSEKUTUAN RAYON"
		if ( ! $bullet && ! preg_match( '/\d/', $p ) && ! preg_match( '/\p{Ll}/u', $p ) && ! preg_match( '/^KEBAKTIAN/i', $p ) && mb_strlen( $p ) > 3 ) {
			$label = wwa_title( $p );
			continue;
		}
		if ( ! $bullet && preg_match( '/^(komisi|rayon|kelas|persekutuan|doa)\b/iu', $p ) && ! preg_match( '/Rp/i', $p ) ) {
			$bullet = true; // nama komisi/rayon tanpa tanda poin
		}
		$is_kb = preg_match( '/^kebaktian\b/i', $p ) && ! preg_match( '/Rp/i', $p );
		if ( $bullet || $is_kb ) {
			$nama = $p;
			$rest = '';
			if ( preg_match( '/^(.+?)\s*:\s*(.*)$/u', $p, $m ) ) {
				$nama = $m[1];
				$rest = $m[2];
			} elseif ( preg_match( '/^(.+?)\s+(hadir\b.*)$/iu', $p, $m ) ) {
				$nama = $m[1];
				$rest = $m[2];
			}
			$new_group( trim( $nama, ' .:' ), preg_match( '/^kebaktian\b/i', $nama ) ? 'kebaktian' : 'komisi' );
			if ( '' !== trim( $rest ) && ! wwa_k_counts( $rest, $groups[ $cur ] ) ) {
				$groups[ $cur ]['notes'][] = $rest;
			}
			$carry = '';
			continue;
		}
		if ( $cur < 0 ) {
			$new_group( $label, 'komisi' );
		}
		if ( wwa_k_counts( $p, $groups[ $cur ], $carry ) ) {
			$carry = '';
		} elseif ( ! preg_match( '/\d/', $p ) && mb_strlen( $p ) < 40 && '' === $carry ) {
			$carry = $p; // label terpotong, mis. "Amplop u/Bencana" + "Alam Rp. 500.000"
		} else {
			$groups[ $cur ]['notes'][] = trim( $carry . ' ' . $p );
			$carry = '';
		}
	}
	if ( '' !== $carry && $cur >= 0 ) {
		$groups[ $cur ]['notes'][] = $carry;
	}

	$h  = '<section class="gw-s">' . wwa_h2( 'users', 'Kehadiran & Persembahan' );
	$kb = array_filter( $groups, function ( $g ) { return 'kebaktian' === $g['kind']; } );
	if ( $kb ) {
		$h .= '<div class="gw-kb">';
		foreach ( $kb as $k ) {
			$h .= '<div class="gw-kbc"><div class="t"><span>' . wwa_e( wwa_title( $k['nama'] ) ) . '</span><span class="pill">' . wwa_ic( 'org' )
				. '<b>' . wwa_e( '' === $k['hadir'] ? '–' : $k['hadir'] ) . '</b>' . wwa_e( $k['unit'] ) . '</span></div>';
			if ( $k['rows'] || $k['n'] || $k['notes'] ) {
				$h .= '<ul class="gw-mn">';
				foreach ( $k['n'] as $n ) {
					$h .= '<li><span>' . wwa_e( $n[0] ) . '</span><b>' . wwa_ic( 'org' ) . wwa_e( wwa_jml( $n[1], $n[2] ?? 'orang' ) ) . '</b></li>';
				}
				foreach ( $k['rows'] as $r ) {
					$h .= '<li><span>' . wwa_e( $r[0] ) . '</span><b>' . wwa_ic( 'koin' ) . wwa_e( wwa_angka( $r[1] ) ) . '</b></li>';
				}
				foreach ( $k['notes'] as $n ) {
					$h .= '<li><span>' . wwa_e( $n ) . '</span></li>';
				}
				$h .= '</ul>';
			}
			$h .= '</div>';
		}
		$h .= "</div>\n";
	}
	$open = null;
	foreach ( $groups as $k ) {
		if ( 'komisi' !== $k['kind'] ) {
			continue;
		}
		if ( $open !== $k['label'] ) {
			if ( null !== $open ) {
				$h .= "</div>\n";
			}
			$open = $k['label'];
			$h   .= '<div class="gw-sub">' . wwa_e( $open ) . '</div><div class="gw-kr">';
		}
		$h .= '<div class="r"><span class="nm">' . wwa_e( $k['nama'] ) . '</span><span class="c h">' . wwa_ic( 'org' ) . '<b>'
			. wwa_e( '' === $k['hadir'] ? '–' : $k['hadir'] ) . '</b>' . wwa_e( $k['unit'] ) . '</span>';
		foreach ( $k['n'] as $n ) {
			$h .= '<span class="c">' . wwa_ic( 'org' ) . wwa_e( $n[0] ) . ' <b>' . wwa_e( '' === (string) $n[1] ? '–' : $n[1] ) . '</b></span>';
		}
		foreach ( $k['rows'] as $r ) {
			$h .= '<span class="c">' . wwa_ic( 'koin' ) . wwa_e( $r[0] ) . ' <b>' . wwa_e( wwa_angka( $r[1] ) ) . '</b></span>';
		}
		foreach ( $k['notes'] as $n ) {
			$h .= '<span class="c">' . wwa_e( $n ) . '</span>';
		}
		$h .= '</div>';
	}
	if ( null !== $open ) {
		$h .= "</div>\n";
	}
	if ( $stat && $stat['items'] ) {
		$jud = $stat['judul'];
		$sub = '';
		if ( preg_match( '/^(.*?),\s*((?:' . WWA_HARI . ').*)$/iu', $jud, $m ) ) {
			$jud = $m[1];
			$d   = wwa_find_date( $m[2] );
			$sub = $d ? ' · ' . wwa_fmt_date( $d, false ) : ' · ' . $m[2];
		}
		$h .= '<div class="gw-sub">' . wwa_e( $jud . $sub ) . '</div><div class="gw-chips">';
		foreach ( $stat['items'] as $it ) {
			$h .= '<span>' . wwa_e( $it['nama'] ) . ' <b>' . wwa_e( '' === $it['n'] ? '–' : $it['n'] ) . '</b></span>';
		}
		$h .= "</div>\n";
	}
	return $h . "</section>\n";
}

/** Ikon untuk peran pelayanan. */
function wwa_role_icon( $role ) {
	$map = array(
		'khotbah|firman|pengkhotbah' => 'mic',
		'liturg'                     => 'book',
		'singer|song|vokal|paduan'   => 'sing',
		'musik|pemusik|organis'      => 'music',
		'majelis|penatua'            => 'shield',
		'sambut|usher|penerima'      => 'hand',
		'multimedia|mul-med|operator' => 'screen',
		'kolektan|persembahan'       => 'koin',
		'doa'                        => 'heart',
	);
	foreach ( $map as $re => $ic ) {
		if ( preg_match( '/' . $re . '/i', $role ) ) {
			return $ic;
		}
	}
	return 'org';
}

function wwa_r_jadwal( $s ) {
	$judul = $s['judul'];
	$tgl   = wwa_find_date( $judul );
	$jud   = 'Jadwal Pelayanan' . ( $tgl ? ' · ' . wwa_fmt_date( $tgl ) : '' );
	$cols  = array();
	$ci    = -1;
	$role  = null;
	foreach ( $s['lines'] as $l ) {
		$t = trim( $l );
		$p = wwa_strip_marks( $t );
		if ( '' === $p ) {
			continue;
		}
		$p = trim( preg_replace( '/^(?:[-–—•·▪►➤]|[\p{So}][\x{FE0F}]?)\s*/u', '', $p ) );
		if ( '' === $p ) {
			continue;
		}
		if ( preg_match( '/^\*[^*]+\*$/', $t ) || ( false === strpos( $p, ':' ) && preg_match( '/^(kebaktian|ibadah|ku\b|persekutuan|komisi)/i', $p ) ) || ( false === strpos( $p, ':' ) && ! preg_match( '/\p{Ll}/u', $p ) && mb_strlen( $p ) > 6 && ! preg_match( '/^(BPK|IBU|SDR|SDRI|KEL|EV|PDT)\b/', $p ) ) ) {
			$cols[] = array( 'nama' => wwa_title( $p ), 'rows' => array() );
			$ci     = count( $cols ) - 1;
			$role   = null;
			continue;
		}
		if ( $ci < 0 ) {
			$cols[] = array( 'nama' => 'Petugas', 'rows' => array() );
			$ci     = 0;
		}
		if ( preg_match( '/^([^:]{2,30}?)\s*:\s*(.*)$/u', $p, $m ) && ! preg_match( '/\d/', $m[1] ) ) {
			$role = trim( $m[1] );
			$cols[ $ci ]['rows'][ $role ] = array();
			if ( '' !== trim( $m[2] ) ) {
				$cols[ $ci ]['rows'][ $role ][] = trim( $m[2] );
			}
		} elseif ( $role ) {
			$cols[ $ci ]['rows'][ $role ][] = preg_replace( '/^(Bpk|Ibu|Sdr|Sdri|Kel|Ev|Pdt)\.(?=\S)/', '$1. ', $p );
		}
	}
	$roles = array();
	foreach ( $cols as $c ) {
		foreach ( array_keys( $c['rows'] ) as $r ) {
			$k = mb_strtolower( preg_replace( '/\s+jemaat$/i', '', $r ) );
			if ( ! isset( $roles[ $k ] ) ) {
				$roles[ $k ] = wwa_title( preg_replace( '/^Penyambutan Jemaat$/i', 'Penyambutan', $r ) );
			}
		}
	}
	$h  = '<section class="gw-s">' . wwa_h2( 'list', 'Petugas Pelayanan', $tgl ? wwa_fmt_date( $tgl ) : '' );
	$h .= '<div class="gw-tw"><table class="gw-jt"><thead><tr><th></th>';
	foreach ( $cols as $c ) {
		$h .= '<th>' . wwa_e( wwa_singkat( $c['nama'] ) ) . '</th>';
	}
	$h .= '</tr></thead><tbody>';
	foreach ( $roles as $k => $label ) {
		$h .= '<tr><td>' . wwa_ic( wwa_role_icon( $label ) ) . wwa_e( $label ) . '</td>';
		foreach ( $cols as $c ) {
			$v = null;
			foreach ( $c['rows'] as $r => $vals ) {
				if ( mb_strtolower( preg_replace( '/\s+jemaat$/i', '', $r ) ) === $k ) {
					$v = $vals;
				}
			}
			$h .= '<td>' . ( $v ? wwa_e( implode( ', ', $v ) ) : '–' ) . '</td>';
		}
		$h .= '</tr>';
	}
	return $h . "</tbody></table></div></section>\n";
}

function wwa_r_hut( $s, $tgl ) {
	$items = array();
	$rest  = array();
	foreach ( $s['lines'] as $l ) {
		$p = wwa_strip_marks( $l );
		if ( preg_match( '/^(\d{1,2})\s*[:.\-]\s*(.+)$/', $p, $m ) ) {
			$items[] = array( (int) $m[1], $m[2] );
		} else {
			$rest[] = $l;
		}
	}
	$h = '<section class="gw-s">' . wwa_h2( 'cake', 'Ulang Tahun' ) . '<ul class="gw-hut">';
	foreach ( $items as $it ) {
		$bln = '';
		if ( $tgl ) {
			$mon = $it[0] >= $tgl[2] ? $tgl[1] : ( $tgl[1] % 12 ) + 1;
			$bln = substr( WWA_BULAN_NAMA[ $mon ], 0, 3 );
		}
		$h .= '<li><span class="d">' . sprintf( '%02d', $it[0] ) . ( $bln ? ' ' . $bln : '' ) . '</span>' . wwa_e( $it[1] ) . '</li>';
	}
	$h .= '</ul>';
	$note = trim( wwa_render_text( $rest ) );
	if ( $note ) {
		$h .= '<div class="gw-kecil">' . $note . '</div>';
	}
	return $h . "</section>\n";
}

function wwa_r_doa( $s ) {
	return '<section class="gw-s gw-info">' . wwa_h2( 'heart', wwa_title( $s['judul'] ) ) . wwa_render_text( $s['lines'] ) . "</section>\n";
}

function wwa_r_agenda( array $list ) {
	if ( ! $list ) {
		return '';
	}
	$hari = array( 'Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab' );
	$h    = '<section class="gw-s">' . wwa_h2( 'cal', 'Agenda' ) . '<ol class="gw-ag">';
	foreach ( $list as $s ) {
		$d  = wwa_find_date( $s['judul'] );
		$dl = $d ? '<small>' . $hari[ (int) gmdate( 'w', gmmktime( 0, 0, 0, $d[1], $d[2], $d[0] ) ) ] . '</small><b>' . $d[2] . '</b><small>' . substr( WWA_BULAN_NAMA[ $d[1] ], 0, 3 ) . '</small>'
			: '<small>' . wwa_e( wwa_title( $s['judul'] ) ) . '</small>';
		$h .= '<li><span class="d">' . $dl . '</span><div class="gw-info">' . wwa_render_text( $s['lines'] ) . '</div></li>';
	}
	return $h . "</ol></section>\n";
}

function wwa_r_info( array $list ) {
	if ( ! $list ) {
		return '';
	}
	$h = '<section class="gw-s">' . wwa_h2( 'mega', 'Pengumuman' );
	foreach ( $list as $i => $s ) {
		$j     = mb_strtoupper( $s['judul'] );
		$judul = preg_replace( '/^Info\s+/i', 'Info ', wwa_title( $s['judul'] ) );
		$badge = '';
		$open  = false;
		$isi   = implode( ' ', $s['lines'] );
		if ( false !== strpos( $j, 'SELAMAT' ) ) {
			$badge = 'Kabar sukacita';
			$open  = true;
		} elseif ( false !== strpos( $j, 'DUKA' ) || preg_match( '/meninggal|berpulang/i', $isi ) ) {
			$badge = 'Berita duka';
			$open  = true;
		} elseif ( preg_match( '/\blibur\b/i', $isi ) ) {
			$badge = 'Libur';
		}
		$h .= '<details' . ( $open ? ' open' : '' ) . '><summary>' . wwa_e( $judul )
			. ( $badge ? '<span class="badge">' . wwa_e( $badge ) . '</span>' : '' ) . '</summary><div class="gw-info">'
			. wwa_render_text( $s['lines'] ) . "</div></details>\n";
	}
	return $h . "</section>\n";
}

/**
 * @param array $opt  keys: label_liturgi(bool), link_arsip(string), judul_share(string)
 * @return array{html:string,judul:string,tanggal:?array,ringkasan:string,tema:string}
 */
function wwa_build( $text, array $opt = array() ) {
	$w   = wwa_parse( $text );
	if ( ! $w['tanggal'] && ! empty( $opt['fallback_date'] ) ) {
		$w['tanggal'] = $opt['fallback_date'];
	}
	$tgl = $w['tanggal'];
	list( $tema, $label ) = wwa_liturgi( $tgl );
	if ( isset( $opt['label_liturgi'] ) && ! $opt['label_liturgi'] ) {
		$label = '';
	}
	$tgl_txt = $tgl ? wwa_fmt_date( $tgl ) : '';
	$judul   = 'Warta Jemaat – ' . ( $tgl_txt ? $tgl_txt : date( 'j F Y' ) );

	$by = array( 'ayat' => array(), 'kehadiran' => array(), 'jadwal' => array(), 'doa' => array(), 'hut' => array(), 'agenda' => array(), 'info' => array() );
	foreach ( $w['sections'] as $s ) {
		$by[ $s['tipe'] ][] = $s;
	}

	$h  = '<div id="wwa-warta" class="gw t-' . $tema . '">' . "\n";
	$h .= '<section class="gw-hero"><div><span class="lbl">Warta Jemaat' . ( $label ? ' · ' . wwa_e( $label ) : '' ) . '</span><h1>'
		. wwa_e( $tgl_txt ? $tgl_txt : 'Warta Minggu Ini' ) . '</h1></div><p class="sub">' . wwa_ic( 'pin' ) . wwa_e( $w['gereja'] . ( $w['alamat'] ? ' · ' . $w['alamat'] : '' ) ) . "</p></section>\n";
	foreach ( $by['ayat'] as $s ) {
		$h .= wwa_r_ayat( $s );
	}
	foreach ( $by['kehadiran'] as $s ) {
		$h .= wwa_r_kehadiran( $s );
	}
	foreach ( $by['jadwal'] as $s ) {
		$h .= wwa_r_jadwal( $s );
	}
	$h .= '<div class="gw-2">';
	$h .= '<div class="col">' . wwa_r_agenda( $by['agenda'] );
	foreach ( $by['doa'] as $s ) {
		$h .= wwa_r_doa( $s );
	}
	$h .= '</div><div class="col">' . wwa_r_info( $by['info'] );
	foreach ( $by['hut'] as $s ) {
		$h .= wwa_r_hut( $s, $tgl );
	}
	$h .= "</div></div>\n";

	$share = 'Warta Jemaat ' . $w['gereja'] . ( $tgl_txt ? ' – ' . $tgl_txt : '' );
	$h    .= '<div class="gw-foot">';
	if ( $w['rekening'] ) {
		$h .= '<div class="rek">' . wwa_ic( 'koin' ) . '<span>Persembahan' . ( $w['bank'] ? ' ' . wwa_e( $w['bank'] ) : '' ) . '</span><b>' . wwa_e( $w['rekening'] )
			. '</b><button class="gw-ib" type="button" data-wwa-copy="' . wwa_e( $w['rekening'] ) . '">' . wwa_ic( 'copy' ) . 'Salin</button></div>';
	}
	$h .= '<div class="act"><a class="gw-ib wa" href="#" data-wwa-share="' . wwa_e( $share ) . '">' . wwa_ic( 'wa' ) . 'Bagikan</a>'
		. '<button class="gw-ib" type="button" data-wwa-print="1">' . wwa_ic( 'print' ) . 'PDF</button>'
		. ( ! empty( $opt['link_arsip'] ) ? '<a class="gw-ib" href="' . wwa_e( $opt['link_arsip'] ) . '">' . wwa_ic( 'arsip' ) . 'Arsip</a>' : '' )
		. "</div></div>\n</div>";

	// Ringkasan pendek untuk dikirim balik ke grup WA.
	$r = array( '📖 *Warta Jemaat ' . $w['gereja'] . '*', $tgl_txt . ( $label ? ' (' . $label . ')' : '' ), '' );
	foreach ( $by['ayat'] as $s ) {
		foreach ( $s['lines'] as $l ) {
			$p = wwa_strip_marks( $l );
			if ( preg_match( '/\d+\s*:\s*\d+/', $p ) && mb_strlen( $p ) < 40 ) {
				$r[] = '✝️ Ayat emas: ' . $p;
				break;
			}
		}
	}
	foreach ( $by['agenda'] as $s ) {
		$d    = wwa_find_date( $s['judul'] );
		$first = '';
		foreach ( $s['lines'] as $l ) {
			$p = trim( preg_replace( '/^\d+[\.\)]\s*/', '', wwa_strip_marks( $l ) ) );
			if ( '' !== $p ) {
				$first = $p;
				break;
			}
		}
		if ( mb_strlen( $first ) > 90 ) {
			$first = rtrim( mb_substr( $first, 0, 87 ) ) . '…';
		}
		$r[] = '📅 ' . ( $d ? wwa_fmt_date( $d ) : wwa_title( $s['judul'] ) ) . ': ' . $first;
	}
	$r[] = '';
	$r[] = 'Jadwal pelayanan, pengumuman & pokok doa lengkap:';

	return array(
		'html'      => $h,
		'judul'     => $judul,
		'tanggal'   => $tgl,
		'ringkasan' => implode( "\n", $r ),
		'tema'      => $tema,
		'jumlah'    => count( $w['sections'] ),
	);
}

/** Ubah isi post lama (HTML hasil tempel WA) kembali menjadi teks bergaya WA. */
function wwa_html_to_text( $html ) {
	$h = preg_replace( '/<!--.*?-->/s', '', (string) $html );
	$h = preg_replace( '/<br\s*\/?>\s*/i', "\n", $h );
	$h = preg_replace( '/<\/(p|div|h[1-6]|ul|ol|blockquote|figure|table|tr)>\s*/i', "\n\n", $h );
	$h = preg_replace( '/<li[^>]*>\s*/i', '- ', $h );
	$h = preg_replace( '/<\/li>\s*/i', "\n", $h );
	$h = preg_replace( '/<\/t[dh]>\s*/i', ' ', $h );
	$h = preg_replace( '/<(strong|b)\b[^>]*>(\s*)(.*?)(\s*)<\/\1>/is', '$2*$3*$4', $h );
	$h = preg_replace( '/<(em|i)\b[^>]*>(\s*)(.*?)(\s*)<\/\1>/is', '$2_$3_$4', $h );
	$h = strip_tags( $h );
	$h = html_entity_decode( $h, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$h = str_replace( array( '**', '__' ), '', $h );
	$h = preg_replace( "/[ \t\x{00A0}]+\n/u", "\n", $h );
	$h = preg_replace( "/\n{3,}/", "\n\n", $h );
	return trim( $h );
}
