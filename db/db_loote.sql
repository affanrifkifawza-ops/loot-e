SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+07:00";
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS `db_loote` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `db_loote`;

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

-- ----------------------------------------------------------
-- Hapus tabel lama jika sudah ada (agar aman saat re-import)
-- ----------------------------------------------------------
DROP TABLE IF EXISTS `pesan`;
DROP TABLE IF EXISTS `percakapan`;
DROP TABLE IF EXISTS `pengembalian_bukti`;
DROP TABLE IF EXISTS `pengembalian`;
DROP TABLE IF EXISTS `ulasan`;
DROP TABLE IF EXISTS `detail_pesanan`;
DROP TABLE IF EXISTS `pesanan`;
DROP TABLE IF EXISTS `riwayat_barter`;
DROP TABLE IF EXISTS `barter_item`;
DROP TABLE IF EXISTS `barter`;
DROP TABLE IF EXISTS `riwayat_negosiasi`;
DROP TABLE IF EXISTS `negosiasi`;
DROP TABLE IF EXISTS `antrean`; -- legacy table (dihapus pada ADR-0002)
DROP TABLE IF EXISTS `keranjang`;
DROP TABLE IF EXISTS `produk_foto`;
DROP TABLE IF EXISTS `produk`;
DROP TABLE IF EXISTS `kategori`;
DROP TABLE IF EXISTS `pengguna`;

-- ----------------------------------------------------------
-- 1. Table `pengguna`
-- ----------------------------------------------------------
CREATE TABLE `pengguna` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama` VARCHAR(100) NOT NULL,
  `email` VARCHAR(100) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `peran` ENUM('user', 'admin') NOT NULL DEFAULT 'user',
  `nik` CHAR(16) DEFAULT NULL COMMENT '16 digit NIK KTP (Diisi saat verifikasi seller)',
  `no_hp` VARCHAR(20) DEFAULT NULL COMMENT 'Opsional, dapat diisi mandiri melalui halaman profil',
  `alamat` TEXT DEFAULT NULL COMMENT 'Opsional, JSON terstruktur dari halaman alamat pengguna',
  `deskripsi_toko` TEXT DEFAULT NULL COMMENT 'Bio / deskripsi singkat toko yang tampil di profil publik',
  `foto_profil` VARCHAR(255) DEFAULT NULL COMMENT 'Path relatif foto profil di uploads/profil/',
  `info_rekening` TEXT DEFAULT NULL COMMENT 'JSON terstruktur rekening pencairan Escrow (Diisi saat verifikasi seller)',
  `is_verified` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Boleh upload produk',
  `status_verifikasi` ENUM('belum', 'menunggu', 'disetujui', 'ditolak') NOT NULL DEFAULT 'belum' COMMENT 'Status alur approval verifikasi seller oleh admin',
  `catatan_verifikasi` VARCHAR(255) DEFAULT NULL COMMENT 'Catatan/alasan admin saat menolak atau mencabut verifikasi seller',
  `verifikasi_diajukan_at` DATETIME DEFAULT NULL COMMENT 'Waktu pengajuan verifikasi seller terakhir',
  `status_akun` ENUM('aktif', 'nonaktif') NOT NULL DEFAULT 'aktif' COMMENT 'Status keaktifan akun (nonaktif = disuspend admin)',
  `alasan_suspend` VARCHAR(255) DEFAULT NULL COMMENT 'Alasan penonaktifan akun oleh admin',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pengguna_email` (`email`),
  UNIQUE KEY `uq_pengguna_nik` (`nik`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 2. Table `kategori`
-- ----------------------------------------------------------
CREATE TABLE `kategori` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama_kategori` VARCHAR(100) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 3. Table `produk`
-- ----------------------------------------------------------
CREATE TABLE `produk` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_penjual` INT NOT NULL,
  `id_kategori` INT NOT NULL,
  `nama_produk` VARCHAR(255) NOT NULL,
  `foto` VARCHAR(255) DEFAULT NULL,
  `harga` INT NOT NULL,
  `stok` INT NOT NULL DEFAULT 1,
  `kondisi` VARCHAR(100) NOT NULL COMMENT 'Contoh: Bekas - Mulus / Bekas - Ada Minus',
  `deskripsi` TEXT DEFAULT NULL COMMENT 'Hasil gabungan form kondisi fisik, fungsi, pakai, servis, minus & kelengkapan',
  `bisa_nego` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Centang Bisa Nego, 0 = Tidak',
  `bisa_barter` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Centang Bisa Barter, 0 = Tidak',
  `status_produk` ENUM('tersedia', 'draft', 'nonaktif', 'habis') NOT NULL DEFAULT 'tersedia' COMMENT 'tersedia=tayang, draft=konsep, nonaktif=disembunyikan seller, habis=stok 0',
  `dinonaktifkan_admin` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Produk di-takedown oleh admin dan terkunci dari re-aktivasi seller',
  `alasan_moderasi` VARCHAR(255) DEFAULT NULL COMMENT 'Alasan moderasi/takedown produk oleh admin',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_produk_penjual` (`id_penjual`),
  KEY `idx_produk_kategori` (`id_kategori`),
  CONSTRAINT `fk_produk_penjual` FOREIGN KEY (`id_penjual`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_produk_kategori` FOREIGN KEY (`id_kategori`) REFERENCES `kategori` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 3b. Table `produk_foto`
-- ----------------------------------------------------------
CREATE TABLE `produk_foto` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_produk` INT NOT NULL,
  `path_foto` VARCHAR(255) NOT NULL,
  `urutan` INT NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_produk_foto_produk` (`id_produk`, `urutan`),
  CONSTRAINT `fk_produk_foto_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 4. Table `keranjang`
-- ----------------------------------------------------------
CREATE TABLE `keranjang` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembeli` INT NOT NULL,
  `id_produk` INT NOT NULL,
  `kuantitas` INT NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_keranjang_user_produk` (`id_pembeli`, `id_produk`),
  KEY `idx_keranjang_pembeli` (`id_pembeli`),
  KEY `idx_keranjang_produk` (`id_produk`),
  CONSTRAINT `fk_keranjang_pembeli` FOREIGN KEY (`id_pembeli`) REFERENCES `pengguna` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_keranjang_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 5. Table `negosiasi`
-- ----------------------------------------------------------
CREATE TABLE `negosiasi` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembeli` INT NOT NULL,
  `id_produk` INT NOT NULL,
  `kuantitas` INT NOT NULL DEFAULT 1,
  `harga_deal` INT DEFAULT NULL,
  `status` ENUM('pending', 'counter_offer', 'diterima', 'ditolak', 'expired', 'gagal') NOT NULL DEFAULT 'pending' COMMENT 'gagal=ditutup otomatis saat stok habis/tidak cukup/produk nonaktif',
  `ditolak_oleh` ENUM('pembeli', 'penjual') DEFAULT NULL COMMENT 'Pihak yang menolak sesi negosiasi',
  `alasan_tolak` VARCHAR(255) DEFAULT NULL COMMENT 'Alasan opsional saat menolak penawaran',
  `batas_waktu` DATETIME NOT NULL COMMENT 'Timer 30 menit, reset saat counter_offer',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_negosiasi_pembeli` (`id_pembeli`),
  KEY `idx_negosiasi_produk` (`id_produk`),
  CONSTRAINT `fk_negosiasi_pembeli` FOREIGN KEY (`id_pembeli`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_negosiasi_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 6. Table `riwayat_negosiasi`
-- ----------------------------------------------------------
CREATE TABLE `riwayat_negosiasi` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_negosiasi` INT NOT NULL,
  `pengirim_tawaran` ENUM('pembeli', 'penjual') NOT NULL,
  `harga` INT NOT NULL,
  `catatan` VARCHAR(255) DEFAULT NULL COMMENT 'Catatan opsional pengirim saat mengajukan atau counter harga',
  `waktu` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_riwayat_negosiasi` (`id_negosiasi`),
  CONSTRAINT `fk_riwayat_negosiasi` FOREIGN KEY (`id_negosiasi`) REFERENCES `negosiasi` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 7. Table `barter`
-- ----------------------------------------------------------
CREATE TABLE `barter` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembeli` INT NOT NULL,
  `id_produk_diincar` INT NOT NULL,
  `id_produk_ditawarkan` INT NOT NULL,
  `kuantitas_diincar` INT NOT NULL DEFAULT 1,
  `tambah_dana_deal` INT NOT NULL DEFAULT 0,
  `penanggung_dana_deal` ENUM('tidak_ada', 'pembeli', 'penjual') NOT NULL DEFAULT 'tidak_ada' COMMENT 'Pihak penambah dana tunai yang disepakati saat deal',
  `stok_ditahan` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Stok kedua produk sedang ditahan sejak status diterima',
  `status` ENUM('pending', 'counter_offer', 'diterima', 'ditolak', 'expired', 'gagal') NOT NULL DEFAULT 'pending' COMMENT 'gagal=ditutup otomatis saat stok habis/tidak cukup/produk nonaktif',
  `ditolak_oleh` ENUM('pembeli', 'penjual') DEFAULT NULL COMMENT 'Pihak yang menolak sesi barter',
  `alasan_tolak` VARCHAR(255) DEFAULT NULL COMMENT 'Alasan opsional saat menolak penawaran barter',
  `batas_waktu` DATETIME NOT NULL COMMENT 'Timer 30 menit saat tawar-menawar, menjadi 1 jam batas Dual-Checkout saat diterima',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_barter_pembeli` (`id_pembeli`),
  KEY `idx_barter_produk_diincar` (`id_produk_diincar`),
  KEY `idx_barter_produk_ditawarkan` (`id_produk_ditawarkan`),
  CONSTRAINT `fk_barter_pembeli` FOREIGN KEY (`id_pembeli`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_barter_produk_diincar` FOREIGN KEY (`id_produk_diincar`) REFERENCES `produk` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_barter_produk_ditawarkan` FOREIGN KEY (`id_produk_ditawarkan`) REFERENCES `produk` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 7b. Table `barter_item` (Bundle Multi-Item M-to-N per sisi)
-- ----------------------------------------------------------
CREATE TABLE `barter_item` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_barter` INT NOT NULL,
  `sisi` ENUM('diincar', 'ditawarkan') NOT NULL COMMENT 'diincar=barang milik penjual, ditawarkan=barang milik pembeli',
  `id_produk` INT NOT NULL,
  `kuantitas` INT NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_barter_item_sisi_produk` (`id_barter`, `sisi`, `id_produk`),
  KEY `idx_barter_item_barter_sisi` (`id_barter`, `sisi`),
  KEY `idx_barter_item_produk` (`id_produk`),
  CONSTRAINT `fk_barter_item_barter` FOREIGN KEY (`id_barter`) REFERENCES `barter` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_barter_item_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 8. Table `riwayat_barter`
-- ----------------------------------------------------------
CREATE TABLE `riwayat_barter` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_barter` INT NOT NULL,
  `id_produk_ditawarkan` INT DEFAULT NULL COMMENT 'Snapshot produk utama yang ditawarkan pembeli pada putaran ini',
  `snapshot_items` TEXT DEFAULT NULL COMMENT 'JSON snapshot bundle kedua sisi (diincar & ditawarkan) beserta qty & fingerprint pada putaran ini',
  `pengirim_tawaran` ENUM('pembeli', 'penjual') NOT NULL,
  `penanggung_dana` ENUM('tidak_ada', 'pembeli', 'penjual') NOT NULL DEFAULT 'tidak_ada' COMMENT 'Pihak yang diusulkan menambah dana pada putaran ini',
  `tambah_dana` INT NOT NULL DEFAULT 0,
  `catatan` VARCHAR(300) DEFAULT NULL COMMENT 'Catatan opsional pengirim saat mengajukan atau counter barter',
  `waktu` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_riwayat_barter` (`id_barter`),
  KEY `idx_riwayat_barter_produk` (`id_produk_ditawarkan`),
  CONSTRAINT `fk_riwayat_barter` FOREIGN KEY (`id_barter`) REFERENCES `barter` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_riwayat_barter_produk` FOREIGN KEY (`id_produk_ditawarkan`) REFERENCES `produk` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 9. Table `pesanan`
-- ----------------------------------------------------------
CREATE TABLE `pesanan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembeli` INT NOT NULL,
  `id_barter` INT DEFAULT NULL COMMENT 'Pengikat pasangan pesanan Dual-Checkout pada transaksi hasil_barter',
  `tipe_transaksi` ENUM('beli_langsung', 'hasil_nego', 'hasil_barter') NOT NULL,
  `kurir` VARCHAR(50) DEFAULT NULL COMMENT 'Nama layanan kurir pilihan pembeli (misal: JNE REG)',
  `biaya_pengiriman` INT NOT NULL DEFAULT 0 COMMENT 'Tarif ongkos kirim per pesanan/toko',
  `biaya_layanan` INT NOT NULL DEFAULT 5000 COMMENT 'Keuntungan platform / biaya layanan rekber',
  `biaya_proteksi` INT NOT NULL DEFAULT 2000 COMMENT 'Biaya asuransi & proteksi pengiriman',
  `total_harga` INT NOT NULL COMMENT 'Harga barang (atau tambah dana) + ongkir + biaya_layanan + biaya_proteksi',
  `metode_bayar` ENUM('qris', 'transfer_bank', 'ewallet', 'tanpa_pembayaran') NOT NULL,
  `provider_bayar` VARCHAR(50) DEFAULT NULL COMMENT 'Detail provider bank/e-wallet (misal: BCA Virtual Account, GoPay)',
  `alamat_kirim` TEXT NOT NULL,
  `catatan_penjual` TEXT DEFAULT NULL COMMENT 'Catatan opsional pembeli untuk penjual',
  `nomor_resi` VARCHAR(100) DEFAULT NULL COMMENT 'Diisi seller saat kirim barang',
  `status_pesanan` ENUM('menunggu_pembayaran', 'dibayar', 'dikirim', 'selesai', 'dibatalkan') NOT NULL DEFAULT 'menunggu_pembayaran',
  `status_escrow` ENUM('ditahan', 'siap_dicairkan', 'dicairkan', 'dikembalikan') NOT NULL DEFAULT 'ditahan' COMMENT 'Status dana rekber/escrow yang dikelola admin',
  `escrow_dicairkan_at` DATETIME DEFAULT NULL COMMENT 'Waktu konfirmasi pencairan escrow oleh admin',
  `escrow_dicairkan_oleh` INT DEFAULT NULL COMMENT 'ID admin yang mengonfirmasi pencairan escrow',
  `escrow_catatan` VARCHAR(255) DEFAULT NULL COMMENT 'Referensi transfer atau catatan pencairan escrow',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pesanan_pembeli` (`id_pembeli`),
  KEY `idx_pesanan_barter` (`id_barter`),
  CONSTRAINT `fk_pesanan_pembeli` FOREIGN KEY (`id_pembeli`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_pesanan_barter` FOREIGN KEY (`id_barter`) REFERENCES `barter` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 10. Table `detail_pesanan`
-- ----------------------------------------------------------
CREATE TABLE `detail_pesanan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pesanan` INT NOT NULL,
  `id_produk` INT NOT NULL,
  `kuantitas` INT NOT NULL DEFAULT 1,
  `harga_satuan` INT NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_detail_pesanan` (`id_pesanan`),
  KEY `idx_detail_produk` (`id_produk`),
  CONSTRAINT `fk_detail_pesanan` FOREIGN KEY (`id_pesanan`) REFERENCES `pesanan` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_detail_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 11. Table `ulasan`
-- ----------------------------------------------------------
CREATE TABLE `ulasan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pesanan` INT NOT NULL,
  `id_produk` INT NOT NULL,
  `rating` TINYINT NOT NULL COMMENT '1 sampai 5',
  `komentar` TEXT DEFAULT NULL,
  `foto_ulasan` TEXT DEFAULT NULL COMMENT 'JSON array path foto ulasan (maks 3)',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ulasan_pesanan_produk` (`id_pesanan`, `id_produk`),
  KEY `idx_ulasan_produk` (`id_produk`),
  CONSTRAINT `fk_ulasan_pesanan` FOREIGN KEY (`id_pesanan`) REFERENCES `pesanan` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_ulasan_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 12. Table `pengembalian`
-- ----------------------------------------------------------
CREATE TABLE `pengembalian` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pesanan` INT NOT NULL,
  `id_pembeli` INT NOT NULL,
  `alasan` VARCHAR(150) NOT NULL,
  `deskripsi` TEXT NOT NULL,
  `estimasi_dana` INT NOT NULL DEFAULT 0,
  `status` ENUM('menunggu_tinjauan', 'disetujui', 'ditolak', 'selesai') NOT NULL DEFAULT 'menunggu_tinjauan',
  `alasan_tolak` VARCHAR(255) DEFAULT NULL COMMENT 'Alasan penjual saat menolak klaim pengembalian',
  `batas_pemeriksaan` DATETIME NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pengembalian_pesanan` (`id_pesanan`),
  KEY `idx_pengembalian_pembeli` (`id_pembeli`),
  CONSTRAINT `fk_pengembalian_pesanan` FOREIGN KEY (`id_pesanan`) REFERENCES `pesanan` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pengembalian_pembeli` FOREIGN KEY (`id_pembeli`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 13. Table `pengembalian_bukti`
-- ----------------------------------------------------------
CREATE TABLE `pengembalian_bukti` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pengembalian` INT NOT NULL,
  `path_file` VARCHAR(255) NOT NULL,
  `nama_asli` VARCHAR(255) NOT NULL,
  `tipe_mime` VARCHAR(60) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pengembalian_bukti_parent` (`id_pengembalian`),
  CONSTRAINT `fk_pengembalian_bukti_parent` FOREIGN KEY (`id_pengembalian`) REFERENCES `pengembalian` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 14. Table `percakapan` (Chat Buyer & Seller)
-- ----------------------------------------------------------
CREATE TABLE `percakapan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembeli` INT NOT NULL,
  `id_penjual` INT NOT NULL,
  `id_produk` INT DEFAULT NULL COMMENT 'Konteks produk terakhir yang dibicarakan',
  `last_message` VARCHAR(500) DEFAULT NULL,
  `last_message_at` TIMESTAMP NULL DEFAULT NULL,
  `last_seen_pembeli` DATETIME DEFAULT NULL,
  `last_seen_penjual` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_percakapan_pair` (`id_pembeli`, `id_penjual`),
  KEY `idx_percakapan_pembeli` (`id_pembeli`, `last_message_at`),
  KEY `idx_percakapan_penjual` (`id_penjual`, `last_message_at`),
  KEY `idx_percakapan_produk` (`id_produk`),
  CONSTRAINT `fk_percakapan_pembeli` FOREIGN KEY (`id_pembeli`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_percakapan_penjual` FOREIGN KEY (`id_penjual`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_percakapan_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
-- 15. Table `pesan` (Detail Pesan Percakapan)
-- ----------------------------------------------------------
CREATE TABLE `pesan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_percakapan` INT NOT NULL,
  `id_pengirim` INT NOT NULL,
  `isi_pesan` TEXT NOT NULL,
  `lampiran_path` VARCHAR(255) DEFAULT NULL,
  `lampiran_nama` VARCHAR(255) DEFAULT NULL,
  `lampiran_tipe` ENUM('gambar', 'file') DEFAULT NULL,
  `is_bot` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Pesan otomatis dari Asisten Toko / Chatbot',
  `dibaca_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pesan_percakapan_id` (`id_percakapan`, `id`),
  KEY `idx_pesan_unread` (`id_percakapan`, `id_pengirim`, `dibaca_at`),
  CONSTRAINT `fk_pesan_percakapan` FOREIGN KEY (`id_percakapan`) REFERENCES `percakapan` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pesan_pengirim` FOREIGN KEY (`id_pengirim`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================
-- DATA AWAL (SEEDER) SIAP TEST DI LOCALHOST
-- ==========================================================

-- Kategori awal
INSERT INTO `kategori` (`id`, `nama_kategori`) VALUES
(1, 'GPU'),
(2, 'CPU'),
(3, 'RAM'),
(4, 'Laptop'),
(5, 'Phone'),
(6, 'Monitor'),
(7, 'Headphones'),
(8, 'Aksesoris');

-- Akun awal (Semua akun dummy menggunakan password: "password")
-- Hash bcrypt $2y$10$ kompatibel langsung dengan PHP password_verify()
-- 1. Admin          : admin@loote.com      | pass: password
-- 2. Verified User  : seller@loote.com     | pass: password (is_verified = 1, bisa jual barang)
-- 3. Regular User   : rizky@gmail.com      | pass: password (is_verified = 0, wajib verifikasi dulu untuk jual)
-- 4. Verified User  : ujang@gmail.com      | pass: password (is_verified = 1, seller uji coba barter M-to-N)
-- 5. Verified Store : toko.demo@loote.com  | pass: password (is_verified = 1, siap jual-beli, katalog 20 produk)
INSERT INTO `pengguna` (`id`, `nama`, `email`, `password`, `peran`, `nik`, `no_hp`, `alamat`, `deskripsi_toko`, `info_rekening`, `is_verified`, `status_verifikasi`) VALUES
(1, 'Admin Loot-E', 'admin@loote.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin', NULL, NULL, NULL, NULL, NULL, 0, 'belum'),
(2, 'Loot-E Official Store', 'seller@loote.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'user', '3174011505000001', '081234567890', 'Jl. Teknologi No. 10, Jakarta Selatan', NULL, '{"nama_bank":"BCA","nama_pemilik":"Loot-E Official Store","nomor_rekening":"1234567890"}', 1, 'disetujui'),
(3, 'Rizky', 'rizky@gmail.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'user', NULL, NULL, NULL, NULL, NULL, 0, 'belum'),
(4, 'ujang', 'ujang@gmail.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'user', '3273011208980002', '081398765432', 'Jl. Dago No. 45, Bandung', NULL, '{"nama_bank":"Mandiri","nama_pemilik":"ujang","nomor_rekening":"1300012345678"}', 1, 'disetujui'),
(5, 'PixelForge Tech Store', 'toko.demo@loote.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'user', '3275011405980007', '081298765432', '{"nama_penerima":"PixelForge Tech Store","provinsi":"Jawa Barat","kota":"Kota Bekasi","kecamatan":"Pondok Gede","kelurahan":"Jatibening Baru","kode_pos":"17412","alamat_lengkap":"Jl. Caman Raya No. 48, RT 04/RW 02","detail_tambahan":"Ruko warna abu-abu sebelah minimarket"}', 'Toko komponen PC, laptop, smartphone, dan aksesoris gaming pilihan. Semua barang sudah lolos cek fungsi, siap beli langsung, nego, maupun barter via Rekber Loot-E.', '{"nama_bank":"BCA","nama_pemilik":"PixelForge Tech Store","nomor_rekening":"8870123456"}', 1, 'disetujui');

-- Produk contoh (milik user id = 2 / Loot-E Official Store, id = 4 / ujang, & id = 5 / PixelForge Tech Store)
INSERT INTO `produk` (`id`, `id_penjual`, `id_kategori`, `nama_produk`, `foto`, `harga`, `stok`, `kondisi`, `deskripsi`, `bisa_nego`, `bisa_barter`, `status_produk`) VALUES
(1, 2, 1, 'GTX 1660 Super 6GB GDDR6', NULL, 2400000, 5, 'Bekas - Seperti Baru', '{"ringkasan":"GTX 1660 Super 6GB GDDR6 bekas pemakaian gaming ringan, suhu adem dan siap langsung pakai.","spesifikasi":[{"label":"Graphics Engine","nilai":"NVIDIA GeForce GTX 1660 Super"},{"label":"Video Memory","nilai":"6GB GDDR6 192-bit"},{"label":"Bus Standard","nilai":"PCI Express 3.0"},{"label":"Min. PSU","nilai":"450 W"}],"riwayat":{"fisik":"Mulus terawat","fungsi":"Normal 100%, suhu adem","lama_pakai":"1 tahun pemakaian gaming ringan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset Box Original"}}', 1, 1, 'tersedia'),
(2, 2, 2, 'AMD Ryzen 5 5600X 6-Core 12-Thread', NULL, 2100000, 7, 'Baru', '{"ringkasan":"Prosesor AMD Ryzen 5 5600X kondisi baru segel resmi, cocok untuk gaming dan produktivitas.","spesifikasi":[{"label":"Socket","nilai":"AM4"},{"label":"Cores / Threads","nilai":"6 Cores / 12 Threads"},{"label":"Base / Boost Clock","nilai":"3.7 GHz / 4.6 GHz"},{"label":"TDP","nilai":"65 W"}],"riwayat":{"fisik":"Baru segel","fungsi":"Normal 100%","lama_pakai":"Baru","servis":"Tidak pernah","minus":"Tidak ada","kelengkapan":"Fullset dengan Wraith Stealth cooler bawaan"}}', 1, 0, 'tersedia'),
(3, 2, 3, 'Team T-Force Delta RGB 16GB (2x8GB) DDR4 3200MHz', NULL, 850000, 10, 'Baru', '{"ringkasan":"RAM DDR4 dual channel 16GB dengan pencahayaan RGB, kondisi baru segel dan garansi resmi.","spesifikasi":[{"label":"Kapasitas","nilai":"16GB (2x8GB)"},{"label":"Tipe","nilai":"DDR4 3200MHz"},{"label":"Garansi","nilai":"Garansi Resmi Lifetime Warranty"}],"riwayat":{"fisik":"Baru segel","fungsi":"Normal 100%","lama_pakai":"Baru","servis":"Tidak pernah","minus":"Tidak ada","kelengkapan":"Fullset, garansi resmi lifetime warranty"}}', 0, 0, 'tersedia'),
(4, 2, 4, 'Lenovo Ideapad S145-15AST', NULL, 1725000, 3, 'Bekas - Mulus', '{"ringkasan":"Laptop harian ringan untuk kerja, kuliah, dan browsing. Kondisi terawat siap pakai.","spesifikasi":[{"label":"Layar","nilai":"15.6 inch HD"},{"label":"Storage","nilai":"SSD 256GB"},{"label":"RAM","nilai":"8GB DDR4"}],"riwayat":{"fisik":"Mulus 95%, lecet halus wajar","fungsi":"Normal, baterai tahan 3-4 jam","lama_pakai":"2 tahun","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Unit + Charger Original"}}', 1, 1, 'tersedia'),
(5, 2, 5, 'iPhone 11 128GB Black iBox', NULL, 3150000, 4, 'Bekas - Mulus', '{"ringkasan":"iPhone 11 resmi iBox 128GB warna hitam, layar bening dan seluruh fitur biometrik aktif normal.","spesifikasi":[{"label":"Kapasitas","nilai":"128GB"},{"label":"Garansi / Asal","nilai":"Resmi iBox Indonesia"},{"label":"Battery Health","nilai":"85%"}],"riwayat":{"fisik":"Mulus, layar bening","fungsi":"True Tone dan Face ID normal lancar, BH 85%","lama_pakai":"2 tahun","servis":"Belum pernah bongkar","minus":"Tidak ada","kelengkapan":"Fullset resmi iBox"}}', 1, 1, 'tersedia'),
(6, 2, 6, 'ASUS ROG Strix XG27AQM 270Hz', NULL, 6441000, 2, 'Baru', '{"ringkasan":"Monitor gaming kompetitif 27 inch WQHD dengan refresh rate 270Hz dan panel Fast IPS.","spesifikasi":[{"label":"Ukuran Layar","nilai":"27 inch WQHD (2560x1440)"},{"label":"Panel","nilai":"Fast IPS"},{"label":"Refresh Rate","nilai":"270Hz"},{"label":"Response Time","nilai":"0.5ms (GTG)"}],"riwayat":{"fisik":"Baru segel","fungsi":"27 inch Fast IPS 2K WQHD 270Hz 0.5ms, no dead pixel","lama_pakai":"Baru","servis":"Tidak pernah","minus":"Tidak ada","kelengkapan":"Fullset Box Original"}}', 0, 0, 'tersedia'),
(7, 2, 7, 'Sony WH-1000XM4 Wireless Noise Cancelling', NULL, 3200000, 3, 'Bekas - Seperti Baru', '{"ringkasan":"Headphone wireless flagship dengan Active Noise Cancelling, nyaman dipakai lama dan suara jernih.","spesifikasi":[{"label":"Konektivitas","nilai":"Bluetooth 5.0 / Aux 3.5mm"},{"label":"Fitur Utama","nilai":"Active Noise Cancelling (ANC)"},{"label":"Port Pengisian","nilai":"USB Type-C"}],"riwayat":{"fisik":"Earpad mulus tidak mengelupas","fungsi":"Active Noise Cancelling normal 100%","lama_pakai":"8 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Unit, Carrying Case, Kabel USB-C & Aux"}}', 1, 0, 'tersedia'),
(8, 2, 8, 'Logitech G Pro X Superlight Wireless', NULL, 1450000, 6, 'Bekas - Mulus', '{"ringkasan":"Mouse gaming wireless ultra-ringan dengan sensor HERO 25K, responsif untuk FPS kompetitif.","spesifikasi":[{"label":"Sensor","nilai":"HERO 25K"},{"label":"Konektivitas","nilai":"LIGHTSPEED Wireless"},{"label":"Bobot","nilai":"< 63 gram"}],"riwayat":{"fisik":"Mulus, grip bersih","fungsi":"Sensor Hero 25K normal, baterai tahan hingga 70 jam","lama_pakai":"6 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset Dongle + Kabel + Box"}}', 1, 1, 'tersedia'),
-- Produk contoh milik user id = 4 / ujang (untuk uji coba transaksi & barter M-to-N)
(9, 4, 1, 'RTX 3060 12GB GDDR6 Dual Fan', NULL, 3850000, 2, 'Bekas - Seperti Baru', '{"ringkasan":"VGA RTX 3060 12GB GDDR6 pemakaian pribadi ringan, suhu stabil dan segel utuh.","spesifikasi":[{"label":"Graphics Engine","nilai":"NVIDIA GeForce RTX 3060"},{"label":"Video Memory","nilai":"12GB GDDR6 192-bit"},{"label":"Min. PSU","nilai":"550 W"}],"riwayat":{"fisik":"Mulus, segel baut utuh","fungsi":"Normal 100%, suhu full load 66C","lama_pakai":"10 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset Box Original"}}', 1, 1, 'tersedia'),
(10, 4, 3, 'Corsair Vengeance LPX 16GB (2x8GB) DDR4 3200MHz', NULL, 750000, 4, 'Bekas - Mulus', '{"ringkasan":"RAM DDR4 low-profile 16GB dual channel 3200MHz, cocok untuk casing ringkas dan build harian.","spesifikasi":[{"label":"Kapasitas","nilai":"16GB (2x8GB)"},{"label":"Tipe","nilai":"DDR4 3200MHz"},{"label":"Profil","nilai":"Low-Profile Heatspreader"}],"riwayat":{"fisik":"Mulus tanpa lecet","fungsi":"Normal, XMP 3200MHz stabil","lama_pakai":"1 tahun","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Box + Unit RAM"}}', 1, 1, 'tersedia'),
(11, 4, 8, 'Keychron K2 V2 Mechanical Keyboard Wireless', NULL, 950000, 3, 'Bekas - Mulus', '{"ringkasan":"Keyboard mekanikal 75% wireless Bluetooth & kabel USB-C dengan switch Gateron Brown.","spesifikasi":[{"label":"Layout","nilai":"75% (84 Keys)"},{"label":"Switch","nilai":"Gateron Brown"},{"label":"Konektivitas","nilai":"Bluetooth 5.1 / USB Type-C"}],"riwayat":{"fisik":"Mulus, keycaps tidak mengkilap","fungsi":"Semua tombol & backlight normal 100%","lama_pakai":"8 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset Box, Kabel USB-C, Keycap Puller"}}', 1, 0, 'tersedia'),
-- Produk contoh milik user id = 5 / PixelForge Tech Store (katalog 20 produk demo)
(12, 5, 1, 'NVIDIA GeForce RTX 3060 12GB GDDR6 Dual Fan', NULL, 3850000, 3, 'Bekas - Mulus', '{"ringkasan":"RTX 3060 12GB Dual Fan bekas pemakaian gaming ringan, suhu adem di bawah 70C dan segel utuh.","spesifikasi":[{"label":"Graphics Engine","nilai":"NVIDIA GeForce RTX 3060"},{"label":"Video Memory","nilai":"12GB GDDR6 192-bit"},{"label":"Min. PSU","nilai":"550 W"}],"riwayat":{"fisik":"Mulus terawat, segel utuh","fungsi":"Normal 100%, suhu adem","lama_pakai":"1 tahun","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset dus & buku"}}', 1, 1, 'tersedia'),
(13, 5, 1, 'AMD Radeon RX 6600 XT 8GB GDDR6 Gaming OC', NULL, 3250000, 2, 'Bekas - Seperti Baru', '{"ringkasan":"RX 6600 XT 8GB Gaming OC bekas gaming harian, bukan bekas mining, kipas senyap.","spesifikasi":[{"label":"Graphics Engine","nilai":"AMD Radeon RX 6600 XT"},{"label":"Video Memory","nilai":"8GB GDDR6 128-bit"},{"label":"Min. PSU","nilai":"500 W"}],"riwayat":{"fisik":"Seperti baru","fungsi":"Normal 100%, kipas senyap","lama_pakai":"8 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Unit + Box Original"}}', 1, 1, 'tersedia'),
(14, 5, 1, 'MSI GeForce RTX 4060 Ventus 2X 8GB OC', NULL, 4950000, 4, 'Baru', '{"ringkasan":"MSI RTX 4060 Ventus 2X 8GB OC baru segel resmi distributor Indonesia, hemat daya dan mendukung DLSS 3.","spesifikasi":[{"label":"Graphics Engine","nilai":"NVIDIA GeForce RTX 4060"},{"label":"Video Memory","nilai":"8GB GDDR6"},{"label":"Garansi","nilai":"Resmi 3 Tahun"}],"riwayat":{"fisik":"Baru segel BNIB","fungsi":"Normal 100%","lama_pakai":"Baru","servis":"Tidak pernah","minus":"Tidak ada","kelengkapan":"Fullset BNIB"}}', 1, 0, 'tersedia'),
(15, 5, 2, 'Intel Core i5-12400F 6-Core 12-Thread LGA1700', NULL, 1750000, 5, 'Bekas - Mulus', '{"ringkasan":"Prosesor Intel Core i5-12400F normal 100%, tidak pernah overclock, cocok untuk rakitan PC gaming.","spesifikasi":[{"label":"Socket","nilai":"LGA1700"},{"label":"Cores / Threads","nilai":"6 Cores / 12 Threads"},{"label":"TDP","nilai":"65 W"}],"riwayat":{"fisik":"Mulus","fungsi":"Normal 100%","lama_pakai":"10 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset heatsink fan bawaan & box"}}', 1, 1, 'tersedia'),
(16, 5, 2, 'AMD Ryzen 7 5700X 8-Core 16-Thread AM4', NULL, 2450000, 3, 'Bekas - Seperti Baru', '{"ringkasan":"Ryzen 7 5700X 8-Core kencang untuk editing dan gaming, pin lurus aman semua.","spesifikasi":[{"label":"Socket","nilai":"AM4"},{"label":"Cores / Threads","nilai":"8 Cores / 16 Threads"},{"label":"TDP","nilai":"65 W"}],"riwayat":{"fisik":"Pin lurus mulus","fungsi":"Normal 100%","lama_pakai":"7 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Tray + bonus thermal paste"}}', 1, 1, 'tersedia'),
(17, 5, 2, 'Intel Core i7-13700K 16-Core LGA1700 Box', NULL, 5400000, 2, 'Bekas - Mulus', '{"ringkasan":"Core i7-13700K bekas workstation berpendingin AIO 360mm, suhu terjaga dan stabil.","spesifikasi":[{"label":"Socket","nilai":"LGA1700"},{"label":"Cores / Threads","nilai":"16 Cores / 24 Threads"},{"label":"Boost Clock","nilai":"Up to 5.4 GHz"}],"riwayat":{"fisik":"Mulus terawat","fungsi":"Normal 100%","lama_pakai":"1 tahun","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset Box Resmi"}}', 1, 1, 'tersedia'),
(18, 5, 3, 'Corsair Vengeance LPX 16GB (2x8GB) DDR4 3200MHz', NULL, 680000, 6, 'Bekas - Mulus', '{"ringkasan":"RAM DDR4 Corsair Vengeance LPX 16GB dual channel, XMP 3200MHz stabil bebas error.","spesifikasi":[{"label":"Kapasitas","nilai":"16GB (2x8GB)"},{"label":"Tipe","nilai":"DDR4 3200MHz"},{"label":"Garansi","nilai":"Lifetime Warranty"}],"riwayat":{"fisik":"Mulus","fungsi":"Lolos MemTest86 100%","lama_pakai":"1 tahun","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Unit + blister bawaan"}}', 1, 1, 'tersedia'),
(19, 5, 3, 'Kingston Fury Beast 32GB (2x16GB) DDR5 5600MHz', NULL, 1850000, 4, 'Baru', '{"ringkasan":"RAM DDR5 32GB Kingston Fury Beast kondisi baru segel, siap untuk platform Intel Gen 13/14 dan AMD AM5.","spesifikasi":[{"label":"Kapasitas","nilai":"32GB (2x16GB)"},{"label":"Tipe","nilai":"DDR5 5600MHz"},{"label":"Garansi","nilai":"Resmi Lifetime"}],"riwayat":{"fisik":"Baru segel","fungsi":"Normal 100%","lama_pakai":"Baru","servis":"Tidak pernah","minus":"Tidak ada","kelengkapan":"Fullset segel"}}', 1, 0, 'tersedia'),
(20, 5, 4, 'ASUS ROG Zephyrus G14 Ryzen 7 5800HS RTX 3050 16GB/512GB', NULL, 11800000, 2, 'Bekas - Mulus', '{"ringkasan":"Laptop gaming ringkas 14 inci 144Hz dengan Ryzen 7 dan RTX 3050, fisik mulus 95%.","spesifikasi":[{"label":"CPU / GPU","nilai":"Ryzen 7 5800HS / RTX 3050"},{"label":"RAM / Storage","nilai":"16GB / 512GB NVMe"},{"label":"Layar","nilai":"14 inch FHD 144Hz"}],"riwayat":{"fisik":"Mulus 95%","fungsi":"Normal, baterai health 88%","lama_pakai":"1.5 tahun","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Unit + Charger Ori + Dus"}}', 1, 1, 'tersedia'),
(21, 5, 4, 'Apple MacBook Air M1 8GB/256GB Space Gray Resmi iBox', NULL, 8950000, 2, 'Bekas - Seperti Baru', '{"ringkasan":"MacBook Air M1 resmi iBox cycle count rendah (62), baterai health 96%, bodi mulus tanpa penyok.","spesifikasi":[{"label":"Chip","nilai":"Apple M1"},{"label":"RAM / Storage","nilai":"8GB / 256GB SSD"},{"label":"Battery Health","nilai":"96% (CC 62)"}],"riwayat":{"fisik":"Seperti baru, tanpa penyok","fungsi":"Normal 100%","lama_pakai":"9 bulan","servis":"Belum pernah bongkar","minus":"Tidak ada","kelengkapan":"Fullset Charger & Box iBox"}}', 1, 1, 'tersedia'),
(22, 5, 4, 'Lenovo ThinkPad X1 Carbon Gen 9 i5-1135G7 16GB/512GB', NULL, 9400000, 3, 'Bekas - Mulus', '{"ringkasan":"Ultrabook bisnis ringan dan kokoh dengan RAM 16GB dan port Thunderbolt normal.","spesifikasi":[{"label":"CPU","nilai":"Intel Core i5-1135G7"},{"label":"RAM / Storage","nilai":"16GB / 512GB NVMe"},{"label":"Layar","nilai":"14 inch FHD+ IPS"}],"riwayat":{"fisik":"Mulus terawat","fungsi":"Keyboard backlight & semua port normal","lama_pakai":"1.5 tahun","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Unit + Charger Type-C Ori"}}', 1, 1, 'tersedia'),
(23, 5, 5, 'iPhone 13 128GB Midnight Resmi iBox', NULL, 7650000, 3, 'Bekas - Mulus', '{"ringkasan":"iPhone 13 128GB Midnight resmi iBox, Battery Health 91%, Face ID dan True Tone aktif.","spesifikasi":[{"label":"Kapasitas","nilai":"128GB"},{"label":"Garansi / Asal","nilai":"Resmi iBox"},{"label":"Battery Health","nilai":"91%"}],"riwayat":{"fisik":"Mulus, layar bebas baret","fungsi":"Face ID & True Tone normal","lama_pakai":"1 tahun","servis":"Belum pernah bongkar","minus":"Tidak ada","kelengkapan":"Fullset kabel & dus"}}', 1, 1, 'tersedia'),
(24, 5, 5, 'Samsung Galaxy S23 8/256GB Phantom Black SEIN', NULL, 8350000, 2, 'Bekas - Seperti Baru', '{"ringkasan":"Galaxy S23 resmi SEIN 8/256GB, layar AMOLED jernih tanpa shadow atau burn-in.","spesifikasi":[{"label":"RAM / Storage","nilai":"8GB / 256GB"},{"label":"Chipset","nilai":"Snapdragon 8 Gen 2"},{"label":"Garansi / Asal","nilai":"Resmi SEIN"}],"riwayat":{"fisik":"Seperti baru","fungsi":"Normal 100%, kamera jernih","lama_pakai":"8 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset Box SEIN"}}', 1, 1, 'tersedia'),
(25, 5, 5, 'Xiaomi 13T 12/256GB Leica Resmi Indonesia', NULL, 5650000, 3, 'Bekas - Mulus', '{"ringkasan":"Xiaomi 13T kamera Leica 12/256GB resmi Indonesia, charger 67W original tersedia.","spesifikasi":[{"label":"RAM / Storage","nilai":"12GB / 256GB"},{"label":"Kamera","nilai":"Leica 50MP + Telephoto"},{"label":"Charging","nilai":"67W Turbo Charge"}],"riwayat":{"fisik":"Mulus","fungsi":"Normal 100%","lama_pakai":"6 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset + charger 67W ori + softcase"}}', 1, 1, 'tersedia'),
(26, 5, 6, 'LG UltraGear 24GN60R 24 Inci IPS 144Hz 1ms', NULL, 1790000, 4, 'Bekas - Mulus', '{"ringkasan":"Monitor gaming LG UltraGear 24 inci IPS 144Hz bebas dead pixel, siap pakai.","spesifikasi":[{"label":"Ukuran Layar","nilai":"24 inch FHD IPS"},{"label":"Refresh Rate","nilai":"144Hz"},{"label":"Response Time","nilai":"1ms (GtG)"}],"riwayat":{"fisik":"Mulus","fungsi":"No dead pixel, warna akurat","lama_pakai":"1 tahun","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Kabel DisplayPort + Adaptor + Box"}}', 1, 1, 'tersedia'),
(27, 5, 6, 'Xiaomi Gaming Monitor G27Qi 27 Inci QHD 180Hz IPS', NULL, 2690000, 3, 'Baru', '{"ringkasan":"Monitor 27 inci QHD 180Hz IPS baru segel resmi, tajam untuk gaming dan produktivitas.","spesifikasi":[{"label":"Ukuran Layar","nilai":"27 inch QHD (2560x1440)"},{"label":"Panel","nilai":"Fast IPS"},{"label":"Refresh Rate","nilai":"180Hz"}],"riwayat":{"fisik":"Baru segel","fungsi":"Normal 100%","lama_pakai":"Baru","servis":"Tidak pernah","minus":"Tidak ada","kelengkapan":"Fullset segel garansi resmi"}}', 1, 0, 'tersedia'),
(28, 5, 7, 'HyperX Cloud II Wireless Gaming Headset', NULL, 1350000, 3, 'Bekas - Mulus', '{"ringkasan":"Headset gaming wireless 2.4GHz baterai awet hingga 25+ jam, earpad bersih baru diganti.","spesifikasi":[{"label":"Konektivitas","nilai":"Wireless 2.4GHz USB Dongle"},{"label":"Daya Tahan Baterai","nilai":"Hingga 30 jam"},{"label":"Mikrofon","nilai":"Detachable Noise-Cancelling"}],"riwayat":{"fisik":"Mulus, earpad baru","fungsi":"Dongle & mic normal 100%","lama_pakai":"10 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Unit, Dongle, Mic, Kabel Charge"}}', 1, 1, 'tersedia'),
(29, 5, 7, 'Apple AirPods Pro Gen 2 USB-C MagSafe', NULL, 2950000, 2, 'Bekas - Seperti Baru', '{"ringkasan":"AirPods Pro Gen 2 USB-C kondisi seperti baru, ANC & Transparency Mode normal 100%.","spesifikasi":[{"label":"Port Charging","nilai":"USB-C MagSafe Case"},{"label":"Fitur Utama","nilai":"Active Noise Cancellation"},{"label":"Serial Number","nilai":"Valid resmi"}],"riwayat":{"fisik":"Seperti baru","fungsi":"ANC & Transparency normal","lama_pakai":"5 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset Box + Eartips cadangan"}}', 1, 1, 'tersedia'),
(30, 5, 8, 'Keychron K2 V2 Hot-Swappable Mechanical Keyboard Brown Switch', NULL, 1050000, 5, 'Bekas - Mulus', '{"ringkasan":"Mechanical keyboard 75% wireless Bluetooth & kabel Type-C, hot-swappable dengan Brown Switch.","spesifikasi":[{"label":"Layout","nilai":"75% Compact (84 Keys)"},{"label":"Switch","nilai":"Gateron Brown (Hot-Swappable)"},{"label":"Konektivitas","nilai":"Bluetooth 5.1 & USB-C"}],"riwayat":{"fisik":"Mulus, keycaps bersih","fungsi":"Semua tombol & RGB normal","lama_pakai":"9 bulan","servis":"Belum pernah servis","minus":"Tidak ada","kelengkapan":"Fullset Puller + Kabel + Box"}}', 1, 1, 'tersedia'),
(31, 5, 8, 'Samsung 980 Pro 1TB NVMe M.2 PCIe 4.0 SSD', NULL, 1420000, 6, 'Baru', '{"ringkasan":"SSD NVMe PCIe 4.0 kecepatan baca hingga 7000 MB/s, cocok untuk PC gaming maupun PS5.","spesifikasi":[{"label":"Kapasitas","nilai":"1TB"},{"label":"Interface","nilai":"PCIe Gen 4.0 x4 NVMe M.2"},{"label":"Read Speed","nilai":"Up to 7,000 MB/s"}],"riwayat":{"fisik":"Baru segel","fungsi":"Normal 100%","lama_pakai":"Baru","servis":"Tidak pernah","minus":"Tidak ada","kelengkapan":"Fullset BNIB"}}', 1, 1, 'tersedia');


SET FOREIGN_KEY_CHECKS = 1;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
