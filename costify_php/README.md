# Costify PHP Prototype

Implementasi PHP 8.1 + MySQL 8.0 berdasarkan PRD Prototype Kostify v0.1 dan dump `costify.sql`.

## Kebutuhan
- PHP 8.1 atau lebih baru
- MySQL 8.0
- Ekstensi PHP: PDO MySQL, fileinfo
- Web server Apache/Nginx atau PHP built-in server

## Instalasi
1. Buat database bernama `costify` dan import file `costify (1).sql` yang diberikan.
2. Buka `config.php`, sesuaikan `DB_HOST`, `DB_NAME`, `DB_USER`, dan `DB_PASS`.
3. Pastikan folder `uploads/` dapat ditulis oleh PHP.
4. Jalankan dari direktori proyek:
   ```bash
   php -S localhost:8000
   ```
5. Buka `http://localhost:8000`.

## Akun demo dari SQL
Password seed mengikuti nilai teks biasa di dump:
- Ibu Kos: `ibusari@gmail.com` / `dummy_ibu`
- Anak Kos: `andi@gmail.com` / `dummy_andi`
- Anak Kos: `budi@gmail.com` / `dummy_budi`
- Anak Kos: `citra@gmail.com` / `dummy_citra`

Akun baru menggunakan `password_hash()`. Jalur password teks biasa hanya untuk kompatibilitas data seed PRD dan sebaiknya dihapus setelah data demo diganti dengan hash.

## Fitur
- Lobby publik, status warna kamar hijau/biru/merah/kuning
- Registrasi dan login berbasis role
- Reservasi, persetujuan/penolakan, pembatalan, kedaluwarsa lazy
- Simulasi pembayaran awal dengan pilihan durasi 1–3 bulan
- Kamar Saya, perpanjangan, laporan, pemutusan kontrak
- Dashboard Ibu Kos, tambah kamar, ubah status kamar, kelola laporan
- PDO prepared statements, session regeneration, CSRF token, output escaping, validasi upload JPG/PNG maksimal 2 MB

## Catatan implementasi
- Database tidak ditambah tabel/kolom.
- Pembayaran adalah simulasi prototype, bukan transfer/QRIS aktual.
- Jalankan `SHOW CREATE TABLE pembayaran;` pada database lokal jika ingin memeriksa definisi CHECK dari dump. Aplikasi melakukan validasi jenis pembayaran dan relasi FK di sisi PHP.
- Zona waktu aplikasi `Asia/Makassar`; timestamp transaksi disimpan dengan `UTC_TIMESTAMP()`.
- Untuk deployment, gunakan HTTPS, konfigurasi kredensial database khusus, batasi akses folder uploads, dan aktifkan logging error server.

## Batasan prototype
Belum ada payment gateway nyata, upload bukti transfer, notifikasi email/WhatsApp, lupa password, pengelolaan metode pembayaran, edit/hapus kamar, refund, denda, dan cron job.
