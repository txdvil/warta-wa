# Warta dari WhatsApp

Plugin WordPress untuk **gkkkjayapura.org**. Teks warta jemaat dari grup WhatsApp tinggal ditempel, lalu jadi halaman warta yang rapi: cover, ayat emas, kehadiran & persembahan, agenda, jadwal pelayanan, pengumuman, pokok doa, ulang tahun, dan tombol salin rekening / bagikan ke WA / cetak PDF.

## Fitur
- **Pos → Warta dari WA**: tempel teks WA → Pratinjau / Simpan draft / Terbitkan. Tanggal sama = postingan diperbarui, tidak dobel.
- Ringkasan + link siap kirim balik ke grup WA.
- Warna header mengikuti masa gerejawi (Adven, Natal, Prapaskah, Paskah, Pentakosta, biasa).
- **Konversi massal** warta lama di kategori Warta Jemaat (isi asli disimpan, bisa dikembalikan).
- Gambar unggulan tampil sebagai **cover**; warta tanpa gambar memakai `Warta-Jemaat.jpg`.
- **Tampilan penuh** di template Elementor (judul/breadcrumb template disembunyikan).
- **Update dari GitHub**: tombol *Cek update* di halaman plugin; mendukung pembaruan otomatis WordPress.

## Cara merilis versi baru
1. Ubah kode.
2. Naikkan versi di `warta-wa.php` — **dua tempat**: header `Version:` dan `define( 'WWA_VER', ... )`.
3. Push ke `main`. GitHub Actions membuat rilis `vX.Y.Z` berisi `warta-wa.zip`.
4. Di WordPress: Plugin → **Cek update** → *Perbarui sekarang* (atau tunggu, dicek otomatis tiap ~6–12 jam).

Push tanpa menaikkan versi tidak membuat rilis.

## Struktur
- `warta-wa.php` — admin, simpan/konversi, cover, front-end
- `includes/parser.php` — teks WA → HTML (tanpa ketergantungan WordPress)
- `includes/updater.php` — pembaruan dari GitHub Releases
- `assets/` — CSS & JS halaman warta
