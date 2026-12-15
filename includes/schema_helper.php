<?php
// includes/schema_helper.php - Guard migrasi skema idempoten lintas versi database lokal Loot-E

/**
 * Migrasi idempoten skema Barter Dua Arah, M-to-N Bundle, & Dual-Checkout agar database lokal tim
 * langsung kompatibel meskipun belum mengimpor ulang db_loote.sql.
 */
function ensureBarterSchemaColumns(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $barterCols = array_flip($db->query("SHOW COLUMNS FROM barter")->fetchAll(PDO::FETCH_COLUMN));
        $barterAlters = [
            'penanggung_dana_deal' => "ALTER TABLE barter ADD COLUMN penanggung_dana_deal ENUM('tidak_ada', 'pembeli', 'penjual') NOT NULL DEFAULT 'tidak_ada' AFTER tambah_dana_deal",
            'stok_ditahan'         => "ALTER TABLE barter ADD COLUMN stok_ditahan TINYINT(1) NOT NULL DEFAULT 0 AFTER penanggung_dana_deal",
            'ditolak_oleh'         => "ALTER TABLE barter ADD COLUMN ditolak_oleh ENUM('pembeli', 'penjual') DEFAULT NULL AFTER status",
            'alasan_tolak'         => "ALTER TABLE barter ADD COLUMN alasan_tolak VARCHAR(255) DEFAULT NULL AFTER ditolak_oleh",
        ];
        $barterMigrated = false;
        foreach ($barterAlters as $col => $sql) {
            if (!isset($barterCols[$col])) {
                $db->exec($sql);
                $barterMigrated = true;
            }
        }
        if ($barterMigrated) {
            $db->exec("UPDATE barter SET penanggung_dana_deal = 'pembeli' WHERE tambah_dana_deal > 0 AND penanggung_dana_deal = 'tidak_ada'");
        }

        $db->exec("
            CREATE TABLE IF NOT EXISTS `barter_item` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `id_barter` INT NOT NULL,
                `sisi` ENUM('diincar', 'ditawarkan') NOT NULL,
                `id_produk` INT NOT NULL,
                `kuantitas` INT NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_barter_item_sisi_produk` (`id_barter`, `sisi`, `id_produk`),
                KEY `idx_barter_item_barter_sisi` (`id_barter`, `sisi`),
                KEY `idx_barter_item_produk` (`id_produk`),
                CONSTRAINT `fk_barter_item_barter` FOREIGN KEY (`id_barter`) REFERENCES `barter` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk_barter_item_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            INSERT IGNORE INTO barter_item (id_barter, sisi, id_produk, kuantitas)
            SELECT b.id, 'diincar', b.id_produk_diincar, GREATEST(1, COALESCE(b.kuantitas_diincar, 1))
            FROM barter b
            WHERE NOT EXISTS (
                SELECT 1 FROM barter_item bi WHERE bi.id_barter = b.id AND bi.sisi = 'diincar'
            )
        ");
        $db->exec("
            INSERT IGNORE INTO barter_item (id_barter, sisi, id_produk, kuantitas)
            SELECT b.id, 'ditawarkan', b.id_produk_ditawarkan, 1
            FROM barter b
            WHERE NOT EXISTS (
                SELECT 1 FROM barter_item bi WHERE bi.id_barter = b.id AND bi.sisi = 'ditawarkan'
            )
        ");

        $riwayatCols = array_flip($db->query("SHOW COLUMNS FROM riwayat_barter")->fetchAll(PDO::FETCH_COLUMN));
        $riwayatAlters = [
            'id_produk_ditawarkan' => "ALTER TABLE riwayat_barter ADD COLUMN id_produk_ditawarkan INT DEFAULT NULL AFTER id_barter",
            'snapshot_items'       => "ALTER TABLE riwayat_barter ADD COLUMN snapshot_items TEXT DEFAULT NULL AFTER id_produk_ditawarkan",
            'penanggung_dana'      => "ALTER TABLE riwayat_barter ADD COLUMN penanggung_dana ENUM('tidak_ada', 'pembeli', 'penjual') NOT NULL DEFAULT 'tidak_ada' AFTER pengirim_tawaran",
            'catatan'              => "ALTER TABLE riwayat_barter ADD COLUMN catatan VARCHAR(300) DEFAULT NULL AFTER tambah_dana",
        ];
        $riwayatMigrated = false;
        foreach ($riwayatAlters as $col => $sql) {
            if (!isset($riwayatCols[$col])) {
                $db->exec($sql);
                $riwayatMigrated = true;
            }
        }
        if ($riwayatMigrated) {
            $db->exec("UPDATE riwayat_barter SET penanggung_dana = 'pembeli' WHERE tambah_dana > 0 AND penanggung_dana = 'tidak_ada'");
            $db->exec("UPDATE riwayat_barter rb INNER JOIN barter b ON b.id = rb.id_barter SET rb.id_produk_ditawarkan = b.id_produk_ditawarkan WHERE rb.id_produk_ditawarkan IS NULL");
        }

        $pesananCols = array_flip($db->query("SHOW COLUMNS FROM pesanan")->fetchAll(PDO::FETCH_COLUMN));
        if (!isset($pesananCols['id_barter'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN id_barter INT DEFAULT NULL AFTER id_pembeli");
            $db->exec("ALTER TABLE pesanan ADD INDEX idx_pesanan_barter (id_barter)");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}

/**
 * Migrasi idempoten kolom tambahan checkout pada tabel `pesanan`.
 */
function ensurePesananCheckoutColumns(PDO $db): void
{
    ensureBarterSchemaColumns($db);

    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $colSet = array_flip($db->query("SHOW COLUMNS FROM pesanan")->fetchAll(PDO::FETCH_COLUMN));
        $alterStatements = [
            'kurir'            => "ALTER TABLE pesanan ADD COLUMN kurir VARCHAR(50) DEFAULT NULL AFTER tipe_transaksi",
            'biaya_pengiriman' => "ALTER TABLE pesanan ADD COLUMN biaya_pengiriman INT NOT NULL DEFAULT 0 AFTER kurir",
            'biaya_proteksi'   => "ALTER TABLE pesanan ADD COLUMN biaya_proteksi INT NOT NULL DEFAULT 2000 AFTER biaya_layanan",
            'provider_bayar'   => "ALTER TABLE pesanan ADD COLUMN provider_bayar VARCHAR(50) DEFAULT NULL AFTER metode_bayar",
            'catatan_penjual'  => "ALTER TABLE pesanan ADD COLUMN catatan_penjual TEXT DEFAULT NULL AFTER alamat_kirim",
        ];

        foreach ($alterStatements as $colName => $sql) {
            if (!isset($colSet[$colName])) {
                $db->exec($sql);
            }
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}

/**
 * Migrasi idempoten tabel `pengembalian` & `pengembalian_bukti` (terpusat untuk pembeli & penjual).
 */
function ensurePengembalianSchema(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS `pengembalian` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `id_pesanan` INT NOT NULL,
              `id_pembeli` INT NOT NULL,
              `alasan` VARCHAR(150) NOT NULL,
              `deskripsi` TEXT NOT NULL,
              `estimasi_dana` INT NOT NULL DEFAULT 0,
              `status` ENUM('menunggu_tinjauan', 'disetujui', 'ditolak', 'selesai') NOT NULL DEFAULT 'menunggu_tinjauan',
              `alasan_tolak` VARCHAR(255) DEFAULT NULL,
              `batas_pemeriksaan` DATETIME NOT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_pengembalian_pesanan` (`id_pesanan`),
              KEY `idx_pengembalian_pembeli` (`id_pembeli`),
              CONSTRAINT `fk_pengembalian_pesanan` FOREIGN KEY (`id_pesanan`) REFERENCES `pesanan` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_pengembalian_pembeli` FOREIGN KEY (`id_pembeli`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `pengembalian_bukti` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `id_pengembalian` INT NOT NULL,
              `path_file` VARCHAR(255) NOT NULL,
              `nama_asli` VARCHAR(255) NOT NULL,
              `tipe_mime` VARCHAR(60) NOT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_pengembalian_bukti_parent` (`id_pengembalian`),
              CONSTRAINT `fk_pengembalian_bukti_parent` FOREIGN KEY (`id_pengembalian`) REFERENCES `pengembalian` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $colCheck = $db->query("SHOW COLUMNS FROM `pengembalian` LIKE 'alasan_tolak'")->fetch();
        if (!$colCheck) {
            $db->exec("ALTER TABLE `pengembalian` ADD COLUMN `alasan_tolak` VARCHAR(255) DEFAULT NULL AFTER `status`");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}

/**
 * Migrasi idempoten kolom profil (`deskripsi_toko`, `foto_profil`) pada tabel `pengguna`.
 */
function ensureProfileSchemaColumns(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $cols = array_flip($db->query("SHOW COLUMNS FROM pengguna")->fetchAll(PDO::FETCH_COLUMN));
        if (!isset($cols['deskripsi_toko'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN deskripsi_toko TEXT DEFAULT NULL COMMENT 'Bio / deskripsi singkat toko yang tampil di profil publik' AFTER alamat");
        }
        if (!isset($cols['foto_profil'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN foto_profil VARCHAR(255) DEFAULT NULL COMMENT 'Path relatif foto profil di uploads/profil/' AFTER deskripsi_toko");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}

/**
 * Migrasi idempoten unique index tabel `ulasan` dari `uq_ulasan_pesanan (id_pesanan)`
 * menjadi `uq_ulasan_pesanan_produk (id_pesanan, id_produk)`.
 */
function ensureUlasanMultiItemSchema(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $indexes = $db->query("SHOW INDEX FROM ulasan")->fetchAll();
        $keyNames = [];
        foreach ($indexes as $idx) {
            $keyNames[(string)($idx['Key_name'] ?? '')] = true;
        }

        if (!isset($keyNames['uq_ulasan_pesanan_produk'])) {
            $db->exec("ALTER TABLE ulasan ADD UNIQUE KEY `uq_ulasan_pesanan_produk` (`id_pesanan`, `id_produk`)");
        }
        if (isset($keyNames['uq_ulasan_pesanan'])) {
            $db->exec("ALTER TABLE ulasan DROP INDEX `uq_ulasan_pesanan`");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}

/**
 * Migrasi idempoten kolom pendukung Admin Panel pada tabel `pengguna`, `produk`, dan `pesanan`.
 */
function ensureAdminSchemaColumns(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $penggunaCols = array_flip($db->query("SHOW COLUMNS FROM pengguna")->fetchAll(PDO::FETCH_COLUMN));
        $addedStatusVerif = false;
        if (!isset($penggunaCols['status_verifikasi'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN status_verifikasi ENUM('belum', 'menunggu', 'disetujui', 'ditolak') NOT NULL DEFAULT 'belum' COMMENT 'Status alur approval verifikasi seller oleh admin' AFTER is_verified");
            $addedStatusVerif = true;
        }
        if (!isset($penggunaCols['catatan_verifikasi'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN catatan_verifikasi VARCHAR(255) DEFAULT NULL COMMENT 'Catatan/alasan admin saat menolak atau mencabut verifikasi seller' AFTER status_verifikasi");
        }
        if (!isset($penggunaCols['verifikasi_diajukan_at'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN verifikasi_diajukan_at DATETIME DEFAULT NULL COMMENT 'Waktu pengajuan verifikasi seller terakhir' AFTER catatan_verifikasi");
        }
        if (!isset($penggunaCols['status_akun'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN status_akun ENUM('aktif', 'nonaktif') NOT NULL DEFAULT 'aktif' COMMENT 'Status keaktifan akun (nonaktif = disuspend admin)' AFTER verifikasi_diajukan_at");
        }
        if (!isset($penggunaCols['alasan_suspend'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN alasan_suspend VARCHAR(255) DEFAULT NULL COMMENT 'Alasan penonaktifan akun oleh admin' AFTER status_akun");
        }
        if ($addedStatusVerif) {
            $db->exec("UPDATE pengguna SET status_verifikasi = 'disetujui' WHERE is_verified = 1 AND status_verifikasi = 'belum'");
        }

        $produkCols = array_flip($db->query("SHOW COLUMNS FROM produk")->fetchAll(PDO::FETCH_COLUMN));
        if (!isset($produkCols['dinonaktifkan_admin'])) {
            $db->exec("ALTER TABLE produk ADD COLUMN dinonaktifkan_admin TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Produk di-takedown oleh admin dan terkunci dari re-aktivasi seller' AFTER status_produk");
        }
        if (!isset($produkCols['alasan_moderasi'])) {
            $db->exec("ALTER TABLE produk ADD COLUMN alasan_moderasi VARCHAR(255) DEFAULT NULL COMMENT 'Alasan moderasi/takedown produk oleh admin' AFTER dinonaktifkan_admin");
        }

        $pesananCols = array_flip($db->query("SHOW COLUMNS FROM pesanan")->fetchAll(PDO::FETCH_COLUMN));
        $addedEscrow = false;
        if (!isset($pesananCols['status_escrow'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN status_escrow ENUM('ditahan', 'siap_dicairkan', 'dicairkan', 'dikembalikan') NOT NULL DEFAULT 'ditahan' COMMENT 'Status dana rekber/escrow yang dikelola admin' AFTER status_pesanan");
            $addedEscrow = true;
        }
        if (!isset($pesananCols['escrow_dicairkan_at'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN escrow_dicairkan_at DATETIME DEFAULT NULL COMMENT 'Waktu konfirmasi pencairan escrow oleh admin' AFTER status_escrow");
        }
        if (!isset($pesananCols['escrow_dicairkan_oleh'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN escrow_dicairkan_oleh INT DEFAULT NULL COMMENT 'ID admin yang mengonfirmasi pencairan escrow' AFTER escrow_dicairkan_at");
        }
        if (!isset($pesananCols['escrow_catatan'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN escrow_catatan VARCHAR(255) DEFAULT NULL COMMENT 'Referensi transfer atau catatan pencairan escrow' AFTER escrow_dicairkan_oleh");
        }
        if ($addedEscrow) {
            $db->exec("UPDATE pesanan SET status_escrow = 'siap_dicairkan' WHERE status_pesanan = 'selesai' AND status_escrow = 'ditahan'");
            $db->exec("UPDATE pesanan SET status_escrow = 'dikembalikan' WHERE status_pesanan = 'dibatalkan' AND status_escrow = 'ditahan'");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}
