<?php
require_once "auth.php";

if (!isLoggedIn()) {
    header("Location: login.php?redirect=cart.php");
    exit;
}
blockAdminAccess();

$db = getDbConnection();
$userId = (int)$_SESSION['user_id'];

// Sinkronkan data pengguna terbaru dari database (termasuk alamat & no_hp)
$stmtUser = $db->prepare("
    SELECT id, nama, email, peran, no_hp, alamat, is_verified
    FROM pengguna
    WHERE id = ?
    LIMIT 1
");
$stmtUser->execute([$userId]);
$userRow = $stmtUser->fetch();

if (!$userRow) {
    header("Location: auth.php?action=logout");
    exit;
}

$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];

$currentUser = [
    'id'          => (int)$userRow['id'],
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'peran'       => (string)$userRow['peran'],
    'is_verified' => (int)$userRow['is_verified'],
];
$navActivePage = 'cart';

if (empty($_SESSION['csrf_checkout'])) {
    $_SESSION['csrf_checkout'] = bin2hex(random_bytes(32));
}
$csrfCheckout = $_SESSION['csrf_checkout'];

const CHECKOUT_SERVICE_FEE    = 5000;
const CHECKOUT_PROTECTION_FEE = 2000;

function formatHargaCheckout(int $nominal): string
{
    return 'Rp' . number_format($nominal, 0, ',', '.');
}

function renderPaymentProviderLogo(string $providerId): string
{
    return match ($providerId) {
        'bca' => '<svg width="48" height="20" viewBox="0 0 48 20" aria-hidden="true"><text x="24" y="14.5" text-anchor="middle" font-family="Plus Jakarta Sans, system-ui, sans-serif" font-size="13" font-weight="800" letter-spacing="0.4" fill="#0066AE">BCA</text></svg>',
        'mandiri' => '<svg width="48" height="20" viewBox="0 0 48 20" aria-hidden="true"><path d="M29 3.5C34 1.5 40 2 44 4.5C39 4.2 34 4.5 29 5.5Z" fill="#FDB913"/><text x="23" y="14.5" text-anchor="middle" font-family="Plus Jakarta Sans, system-ui, sans-serif" font-size="10.5" font-weight="800" fill="#003D79">mandiri</text></svg>',
        'bni' => '<svg width="48" height="20" viewBox="0 0 48 20" aria-hidden="true"><rect x="6" y="15.5" width="36" height="2" rx="1" fill="#F15A23"/><text x="24" y="13.5" text-anchor="middle" font-family="Plus Jakarta Sans, system-ui, sans-serif" font-size="12.5" font-weight="800" letter-spacing="0.5" fill="#005E6A">BNI</text></svg>',
        'bri' => '<svg width="48" height="20" viewBox="0 0 48 20" aria-hidden="true"><rect x="7" y="4" width="10" height="12" rx="2" fill="#00529C"/><text x="12" y="13" text-anchor="middle" font-family="Plus Jakarta Sans, system-ui, sans-serif" font-size="8.5" font-weight="800" fill="#FFFFFF">B</text><text x="31" y="14" text-anchor="middle" font-family="Plus Jakarta Sans, system-ui, sans-serif" font-size="12.5" font-weight="800" fill="#00529C">BRI</text></svg>',
        'gopay' => '<svg width="48" height="20" viewBox="0 0 48 20" aria-hidden="true"><circle cx="8" cy="10" r="4.5" fill="#00AED6"/><circle cx="8" cy="10" r="1.8" fill="#FFFFFF"/><text x="30" y="13.5" text-anchor="middle" font-family="Plus Jakarta Sans, system-ui, sans-serif" font-size="10.5" font-weight="800" fill="#00AED6">gopay</text></svg>',
        'ovo' => '<svg width="48" height="20" viewBox="0 0 48 20" aria-hidden="true"><text x="24" y="14.5" text-anchor="middle" font-family="Plus Jakarta Sans, system-ui, sans-serif" font-size="13" font-weight="800" letter-spacing="0.6" fill="#4C3494">OVO</text></svg>',
        'dana' => '<svg width="48" height="20" viewBox="0 0 48 20" aria-hidden="true"><rect x="3" y="4" width="12" height="12" rx="6" fill="#118EEA"/><path d="M6.5 9.8C8 8.5 10 8.5 11.5 9.8C10 11.1 8 11.1 6.5 9.8Z" fill="#FFFFFF"/><text x="31" y="13.5" text-anchor="middle" font-family="Plus Jakarta Sans, system-ui, sans-serif" font-size="11" font-weight="800" fill="#118EEA">DANA</text></svg>',
        default => '',
    };
}

/**
 * Pastikan kolom tambahan checkout (Opsi B) tersedia di tabel `pesanan` pada database lokal
 * agar langsung kompatibel meski user belum mengimpor ulang db_loote.sql.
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
        $cols = $db->query("SHOW COLUMNS FROM pesanan")->fetchAll(PDO::FETCH_COLUMN);
        $colSet = array_flip($cols);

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
        // Biarkan error muncul saat insert bila hak akses DDL dibatasi
    }
}

function formatAlamatLengkapCheckout(array $parsed): string
{
    if (!empty($parsed['is_structured'])) {
        $parts = array_values(array_filter([
            $parsed['alamat_lengkap'] ?? '',
            !empty($parsed['detail_tambahan']) ? '(' . $parsed['detail_tambahan'] . ')' : '',
            !empty($parsed['kelurahan']) ? 'Kel. ' . $parsed['kelurahan'] : '',
            !empty($parsed['kecamatan']) ? 'Kecamatan ' . $parsed['kecamatan'] : '',
            $parsed['kota'] ?? '',
            $parsed['provinsi'] ?? '',
            $parsed['kode_pos'] ?? '',
        ], static fn($v) => trim((string)$v) !== ''));

        return implode(', ', $parts);
    }

    return trim((string)($parsed['alamat_lengkap'] ?? ''));
}

function resolveCheckoutContext(PDO $db, int $userId, array $intent): array
{
    $source = (string)($intent['source'] ?? '');
    $result = [
        'ok'               => false,
        'error'            => 'Sesi checkout tidak valid.',
        'source'           => $source,
        'tipe_transaksi'   => 'beli_langsung',
        'items'            => [],
        'seller_groups'    => [],
        'cart_ids'         => [],
        'barter_meta'      => null,
        'nego_id'          => 0,
        'barter_id'        => 0,
        'total_qty'        => 0,
        'total_produk'     => 0,
    ];

    if ($source === 'cart') {
        $cartIds = array_values(array_unique(array_filter(array_map('intval', $intent['cart_ids'] ?? []), static fn($id) => $id > 0)));
        if (empty($cartIds)) {
            $result['error'] = 'Pilih minimal satu produk di keranjang untuk melanjutkan checkout.';
            return $result;
        }

        $placeholders = implode(',', array_fill(0, count($cartIds), '?'));
        $stmt = $db->prepare("
            SELECT k.id AS keranjang_id, k.kuantitas,
                   p.id AS produk_id, p.id_penjual, p.nama_produk, p.foto, p.harga, p.stok, p.status_produk, p.kondisi,
                   kt.nama_kategori,
                   u.nama AS nama_penjual
            FROM keranjang k
            JOIN produk p ON p.id = k.id_produk
            JOIN kategori kt ON kt.id = p.id_kategori
            JOIN pengguna u ON u.id = p.id_penjual
            WHERE k.id_pembeli = ? AND k.id IN ($placeholders)
            ORDER BY p.id_penjual ASC, k.id DESC
        ");
        $stmt->execute([$userId, ...$cartIds]);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            $result['error'] = 'Produk yang dipilih tidak ditemukan di keranjang.';
            return $result;
        }

        foreach ($rows as $row) {
            if ((int)$row['id_penjual'] === $userId) {
                $result['error'] = 'Anda tidak dapat membeli produk milik sendiri (BR-01).';
                return $result;
            }
            if ($row['status_produk'] !== 'tersedia' || (int)$row['stok'] < 1) {
                $result['error'] = 'Produk "' . $row['nama_produk'] . '" sedang tidak tersedia atau stok habis.';
                return $result;
            }
            $qty = max(1, (int)$row['kuantitas']);
            if ($qty > (int)$row['stok']) {
                $result['error'] = 'Stok "' . $row['nama_produk'] . '" tersisa ' . (int)$row['stok'] . ' unit. Sesuaikan jumlah di keranjang terlebih dahulu.';
                return $result;
            }

            $harga = (int)$row['harga'];
            $result['items'][] = [
                'keranjang_id'  => (int)$row['keranjang_id'],
                'produk_id'     => (int)$row['produk_id'],
                'id_penjual'    => (int)$row['id_penjual'],
                'nama_penjual'  => (string)$row['nama_penjual'],
                'nama_produk'   => (string)$row['nama_produk'],
                'nama_kategori' => (string)$row['nama_kategori'],
                'foto'          => (string)($row['foto'] ?? ''),
                'qty'           => $qty,
                'harga'         => $harga,
                'subtotal'      => $qty * $harga,
                'stok'          => (int)$row['stok'],
            ];
            $result['cart_ids'][] = (int)$row['keranjang_id'];
        }

        $result['tipe_transaksi'] = 'beli_langsung';
    } elseif ($source === 'buy_now') {
        $produkId = (int)($intent['produk_id'] ?? 0);
        $qty      = max(1, (int)($intent['qty'] ?? 1));

        if ($produkId <= 0) {
            $result['error'] = 'Produk untuk Beli Sekarang tidak valid.';
            return $result;
        }

        $stmt = $db->prepare("
            SELECT p.id AS produk_id, p.id_penjual, p.nama_produk, p.foto, p.harga, p.stok, p.status_produk, p.kondisi,
                   kt.nama_kategori,
                   u.nama AS nama_penjual
            FROM produk p
            JOIN kategori kt ON kt.id = p.id_kategori
            JOIN pengguna u ON u.id = p.id_penjual
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmt->execute([$produkId]);
        $row = $stmt->fetch();

        if (!$row) {
            $result['error'] = 'Produk tidak ditemukan.';
            return $result;
        }
        if ((int)$row['id_penjual'] === $userId) {
            $result['error'] = 'Anda tidak dapat membeli produk milik sendiri (BR-01).';
            return $result;
        }
        if ($row['status_produk'] !== 'tersedia' || (int)$row['stok'] < 1) {
            $result['error'] = 'Produk sedang tidak tersedia atau stok habis.';
            return $result;
        }
        if ($qty > (int)$row['stok']) {
            $result['error'] = 'Jumlah pembelian melebihi stok tersedia (' . (int)$row['stok'] . ' unit).';
            return $result;
        }

        $harga = (int)$row['harga'];
        $result['items'][] = [
            'keranjang_id'  => 0,
            'produk_id'     => (int)$row['produk_id'],
            'id_penjual'    => (int)$row['id_penjual'],
            'nama_penjual'  => (string)$row['nama_penjual'],
            'nama_produk'   => (string)$row['nama_produk'],
            'nama_kategori' => (string)$row['nama_kategori'],
            'foto'          => (string)($row['foto'] ?? ''),
            'qty'           => $qty,
            'harga'         => $harga,
            'subtotal'      => $qty * $harga,
            'stok'          => (int)$row['stok'],
        ];
        $result['tipe_transaksi'] = 'beli_langsung';
    } elseif ($source === 'nego') {
        $negoId = (int)($intent['nego_id'] ?? 0);
        if ($negoId <= 0) {
            $result['error'] = 'Data negosiasi tidak valid.';
            return $result;
        }

        $stmt = $db->prepare("
            SELECT n.id AS nego_id, n.kuantitas, n.harga_deal, n.status AS status_nego,
                   p.id AS produk_id, p.id_penjual, p.nama_produk, p.foto, p.harga, p.stok, p.status_produk,
                   kt.nama_kategori,
                   u.nama AS nama_penjual
            FROM negosiasi n
            JOIN produk p ON p.id = n.id_produk
            JOIN kategori kt ON kt.id = p.id_kategori
            JOIN pengguna u ON u.id = p.id_penjual
            WHERE n.id = ? AND n.id_pembeli = ?
            LIMIT 1
        ");
        $stmt->execute([$negoId, $userId]);
        $row = $stmt->fetch();

        if (!$row || $row['status_nego'] !== 'diterima') {
            $result['error'] = 'Sesi negosiasi belum disetujui atau tidak ditemukan.';
            return $result;
        }
        if ((int)$row['id_penjual'] === $userId) {
            $result['error'] = 'Anda tidak dapat membeli produk milik sendiri (BR-01).';
            return $result;
        }
        $qty = max(1, (int)$row['kuantitas']);
        if ($row['status_produk'] !== 'tersedia' || (int)$row['stok'] < $qty) {
            $result['error'] = 'Stok produk untuk kesepakatan negosiasi ini tidak mencukupi.';
            return $result;
        }

        $hargaDeal = max(1, (int)($row['harga_deal'] ?? $row['harga']));
        $result['items'][] = [
            'keranjang_id'  => 0,
            'produk_id'     => (int)$row['produk_id'],
            'id_penjual'    => (int)$row['id_penjual'],
            'nama_penjual'  => (string)$row['nama_penjual'],
            'nama_produk'   => (string)$row['nama_produk'],
            'nama_kategori' => (string)$row['nama_kategori'],
            'foto'          => (string)($row['foto'] ?? ''),
            'qty'           => $qty,
            'harga'         => $hargaDeal,
            'subtotal'      => $qty * $hargaDeal,
            'stok'          => (int)$row['stok'],
        ];
        $result['tipe_transaksi'] = 'hasil_nego';
        $result['nego_id'] = (int)$row['nego_id'];
    } elseif ($source === 'barter') {
        $barterId = (int)($intent['barter_id'] ?? 0);
        if ($barterId <= 0) {
            $result['error'] = 'Data barter tidak valid.';
            return $result;
        }

        ensureBarterSchemaColumns($db);
        sinkronkanKadaluarsaBarter($db, $barterId);

        $stmt = $db->prepare("
            SELECT b.id AS barter_id, b.id_pembeli, b.kuantitas_diincar,
                   b.tambah_dana_deal, b.penanggung_dana_deal, b.stok_ditahan,
                   b.status AS status_barter,
                   p_inc.id AS produk_id, p_inc.id_penjual, p_inc.nama_produk, p_inc.foto, p_inc.stok, p_inc.status_produk,
                   kt_inc.nama_kategori,
                   u_penj.nama AS nama_penjual,
                   p_taw.id AS produk_tawar_id, p_taw.id_penjual AS pemilik_tawar, p_taw.nama_produk AS nama_produk_tawar,
                   p_taw.foto AS foto_tawar, p_taw.stok AS stok_tawar, p_taw.status_produk AS status_tawar,
                   kt_taw.nama_kategori AS kategori_tawar,
                   u_pemb.nama AS nama_pembeli
            FROM barter b
            JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
            JOIN kategori kt_inc ON kt_inc.id = p_inc.id_kategori
            JOIN pengguna u_penj ON u_penj.id = p_inc.id_penjual
            JOIN produk p_taw ON p_taw.id = b.id_produk_ditawarkan
            JOIN kategori kt_taw ON kt_taw.id = p_taw.id_kategori
            JOIN pengguna u_pemb ON u_pemb.id = b.id_pembeli
            WHERE b.id = ? AND (b.id_pembeli = ? OR p_inc.id_penjual = ?)
            LIMIT 1
        ");
        $stmt->execute([$barterId, $userId, $userId]);
        $row = $stmt->fetch();

        if (!$row) {
            $result['error'] = 'Kesepakatan barter tidak ditemukan atau kamu bukan partisipan barter ini.';
            return $result;
        }
        if ($row['status_barter'] === 'expired') {
            $result['error'] = 'Batas waktu Dual-Checkout 1 jam telah berakhir sehingga sesi barter dibatalkan dan stok dipulihkan.';
            return $result;
        }
        if ($row['status_barter'] !== 'diterima') {
            $result['error'] = 'Kesepakatan barter belum disetujui.';
            return $result;
        }

        $buyerId  = (int)$row['id_pembeli'];
        $sellerId = (int)$row['id_penjual'];
        if ($buyerId === $sellerId) {
            $result['error'] = 'Transaksi barter dengan produk milik sendiri tidak diizinkan (BR-01).';
            return $result;
        }

        $isBuyerSide = ($userId === $buyerId);
        $barterRole  = $isBuyerSide ? 'pembeli' : 'penjual';
        $stokDitahan = (int)($row['stok_ditahan'] ?? 0) === 1;

        $chkStatus = ambilStatusCheckoutBarter($db, $barterId, $buyerId, $sellerId);
        if (($isBuyerSide && $chkStatus['buyer_paid']) || (!$isBuyerSide && $chkStatus['seller_paid'])) {
            $result['error'] = 'Kamu sudah menyelesaikan pembayaran Dual-Checkout untuk sesi barter ini.';
            return $result;
        }

        $qtyIncar     = max(1, (int)$row['kuantitas_diincar']);
        $bundleBarter = ambilItemBarterTunggal($db, $barterId);
        $incItems     = !empty($bundleBarter['diincar']) ? $bundleBarter['diincar'] : [[
            'id_produk'     => (int)$row['produk_id'],
            'kuantitas'     => $qtyIncar,
            'id_penjual'    => $sellerId,
            'nama_produk'   => (string)$row['nama_produk'],
            'nama_kategori' => (string)$row['nama_kategori'],
            'foto'          => (string)($row['foto'] ?? ''),
            'stok'          => (int)$row['stok'],
            'status_produk' => (string)$row['status_produk'],
        ]];
        $tawItems     = !empty($bundleBarter['ditawarkan']) ? $bundleBarter['ditawarkan'] : [[
            'id_produk'     => (int)$row['produk_tawar_id'],
            'kuantitas'     => 1,
            'id_penjual'    => $buyerId,
            'nama_produk'   => (string)$row['nama_produk_tawar'],
            'nama_kategori' => (string)$row['kategori_tawar'],
            'foto'          => (string)($row['foto_tawar'] ?? ''),
            'stok'          => (int)$row['stok_tawar'],
            'status_produk' => (string)$row['status_tawar'],
        ]];

        if (!$stokDitahan) {
            foreach ($incItems as $it) {
                if ((string)$it['status_produk'] !== 'tersedia' || (int)$it['stok'] < max(1, (int)$it['kuantitas'])) {
                    $result['error'] = 'Stok "' . $it['nama_produk'] . '" pada bundle penjual tidak mencukupi.';
                    return $result;
                }
            }
            foreach ($tawItems as $it) {
                if ((int)$it['id_penjual'] !== $buyerId || (string)$it['status_produk'] !== 'tersedia' || (int)$it['stok'] < max(1, (int)$it['kuantitas'])) {
                    $result['error'] = 'Stok "' . $it['nama_produk'] . '" pada bundle pembeli sudah tidak tersedia.';
                    return $result;
                }
            }
        }

        $tambahDanaDeal = max(0, (int)$row['tambah_dana_deal']);
        $penanggungDeal = (string)($row['penanggung_dana_deal'] ?? ($tambahDanaDeal > 0 ? 'pembeli' : 'tidak_ada'));
        if ($tambahDanaDeal <= 0) {
            $penanggungDeal = 'tidak_ada';
        }

        if ($isBuyerSide) {
            $myCashDue = $penanggungDeal === 'pembeli' ? $tambahDanaDeal : 0;
            foreach ($incItems as $idx => $it) {
                $itemSub = ($idx === 0) ? $myCashDue : 0;
                $itemQty = max(1, (int)$it['kuantitas']);
                $result['items'][] = [
                    'keranjang_id'  => 0,
                    'produk_id'     => (int)$it['id_produk'],
                    'id_penjual'    => $sellerId,
                    'nama_penjual'  => (string)$row['nama_penjual'],
                    'nama_produk'   => (string)$it['nama_produk'],
                    'nama_kategori' => (string)$it['nama_kategori'],
                    'foto'          => (string)($it['foto'] ?? ''),
                    'qty'           => $itemQty,
                    'harga'         => ($idx === 0 && $itemQty === 1) ? $myCashDue : 0,
                    'subtotal'      => $itemSub,
                    'stok'          => (int)$it['stok'],
                ];
            }
            $handedOverItems      = $tawItems;
            $namaBarangDiserahkan = formatRingkasanBundleBarter($tawItems, 48);
            $idBarangDiserahkan   = (int)$tawItems[0]['id_produk'];
            $partnerPaid          = $chkStatus['seller_paid'];
        } else {
            $myCashDue = $penanggungDeal === 'penjual' ? $tambahDanaDeal : 0;
            foreach ($tawItems as $idx => $it) {
                $itemSub = ($idx === 0) ? $myCashDue : 0;
                $itemQty = max(1, (int)$it['kuantitas']);
                $result['items'][] = [
                    'keranjang_id'  => 0,
                    'produk_id'     => (int)$it['id_produk'],
                    'id_penjual'    => $buyerId,
                    'nama_penjual'  => (string)$row['nama_pembeli'],
                    'nama_produk'   => (string)$it['nama_produk'],
                    'nama_kategori' => (string)$it['nama_kategori'],
                    'foto'          => (string)($it['foto'] ?? ''),
                    'qty'           => $itemQty,
                    'harga'         => ($idx === 0 && $itemQty === 1) ? $myCashDue : 0,
                    'subtotal'      => $itemSub,
                    'stok'          => (int)$it['stok'],
                ];
            }
            $handedOverItems      = $incItems;
            $namaBarangDiserahkan = formatRingkasanBundleBarter($incItems, 48);
            $idBarangDiserahkan   = (int)$incItems[0]['id_produk'];
            $partnerPaid          = $chkStatus['buyer_paid'];
        }

        $badgeMeta = formatBadgePenyesuaianBarter($penanggungDeal, $tambahDanaDeal, $barterRole);
        $result['tipe_transaksi'] = 'hasil_barter';
        $result['barter_id'] = (int)$row['barter_id'];
        $result['barter_meta'] = [
            'role'                 => $barterRole,
            'stok_ditahan'         => $stokDitahan,
            'produk_tawar_id'      => $idBarangDiserahkan,
            'items_diserahkan'     => array_map(
                static fn(array $it): array => ['id_produk' => (int)$it['id_produk'], 'kuantitas' => max(1, (int)$it['kuantitas'])],
                $handedOverItems
            ),
            'nama_produk_tawar'    => $namaBarangDiserahkan,
            'penanggung_dana_deal' => $penanggungDeal,
            'tambah_dana_deal'     => $tambahDanaDeal,
            'my_cash_due'          => $myCashDue,
            'badge_label'          => $badgeMeta['label'],
            'partner_paid'         => $partnerPaid,
        ];
    } else {
        $result['error'] = 'Silakan pilih produk melalui keranjang atau tombol Beli Sekarang sebelum menuju checkout.';
        return $result;
    }

    // Kelompokkan berdasarkan penjual (pecah otomatis per penjual saat pembuatan pesanan)
    foreach ($result['items'] as $item) {
        $sellerId = (int)$item['id_penjual'];
        if (!isset($result['seller_groups'][$sellerId])) {
            $result['seller_groups'][$sellerId] = [
                'id_penjual'   => $sellerId,
                'nama_penjual' => $item['nama_penjual'],
                'items'        => [],
                'subtotal'     => 0,
            ];
        }
        $result['seller_groups'][$sellerId]['items'][] = $item;
        $result['seller_groups'][$sellerId]['subtotal'] += (int)$item['subtotal'];
        $result['total_qty'] += (int)$item['qty'];
        $result['total_produk'] += (int)$item['subtotal'];
    }

    $result['ok'] = !empty($result['items']);
    return $result;
}

$shippingMethods = [
    [
        'id'       => 'jne_reg',
        'nama'     => 'JNE REG',
        'estimasi' => 'Estimasi 2-4 hari kerja',
        'tarif'    => 15000,
    ],
    [
        'id'       => 'jnt_ez',
        'nama'     => 'J&T EZ',
        'estimasi' => 'Estimasi 2-4 hari kerja',
        'tarif'    => 18000,
    ],
    [
        'id'       => 'sicepat_reg',
        'nama'     => 'SiCepat REG',
        'estimasi' => 'Estimasi 2-3 hari kerja',
        'tarif'    => 16000,
    ],
];
$shippingById = [];
foreach ($shippingMethods as $sm) {
    $shippingById[$sm['id']] = $sm;
}

$paymentMethods = [
    [
        'id'            => 'qris',
        'db_enum'       => 'qris',
        'nama'          => 'QRIS',
        'badge'         => 'INSTANT',
        'deskripsi'     => 'Scan cepat via GoPay, OVO, Dana, BCA Mobile & All Bank e-Wallet',
        'icon'          => 'ph-qr-code',
        'dropdownLabel' => '',
        'providers'     => [],
    ],
    [
        'id'            => 'va',
        'db_enum'       => 'transfer_bank',
        'nama'          => 'Transfer Bank (Virtual Account)',
        'badge'         => '',
        'deskripsi'     => 'BCA, Mandiri, BNI, BRI - Konfirmasi otomatis 24 Jam',
        'icon'          => 'ph-bank',
        'dropdownLabel' => 'Pilih Bank Virtual Account',
        'providers'     => [
            ['id' => 'bca', 'nama' => 'BCA Virtual Account', 'short' => 'BCA'],
            ['id' => 'mandiri', 'nama' => 'Mandiri Virtual Account', 'short' => 'Mandiri'],
            ['id' => 'bni', 'nama' => 'BNI Virtual Account', 'short' => 'BNI'],
            ['id' => 'bri', 'nama' => 'BRI Virtual Account', 'short' => 'BRI'],
        ],
    ],
    [
        'id'            => 'ewallet',
        'db_enum'       => 'ewallet',
        'nama'          => 'E-Wallet Direct',
        'badge'         => '',
        'deskripsi'     => 'Hubungkan langsung akun GoPay, OVO, atau DANA',
        'icon'          => 'ph-device-mobile',
        'dropdownLabel' => 'Pilih E-Wallet',
        'providers'     => [
            ['id' => 'gopay', 'nama' => 'GoPay', 'short' => 'GoPay'],
            ['id' => 'ovo', 'nama' => 'OVO', 'short' => 'OVO'],
            ['id' => 'dana', 'nama' => 'DANA', 'short' => 'DANA'],
        ],
    ],
];
$paymentById = [];
foreach ($paymentMethods as $pm) {
    $paymentById[$pm['id']] = $pm;
}

// Parse alamat pembeli dari kolom `pengguna.alamat`
$buyerAddressParsed = parseAlamatPengguna($userRow['alamat'] ?? null, [
    'nama'  => $userRow['nama'] ?? '',
    'no_hp' => $userRow['no_hp'] ?? '',
]);
$hasBuyerAddress = $buyerAddressParsed !== null;

// ==========================================================
// HANDLER POST: 1) Inisiasi Checkout  |  2) Buat Pesanan
// ==========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action      = trim((string)($_POST['action'] ?? ''));
    $postedToken = (string)($_POST['csrf_token'] ?? '');

    if ($action === 'init_checkout') {
        $source = trim((string)($_POST['source'] ?? ''));
        if ($source === 'buy_now' && ctype_digit((string)($_POST['produk_id'] ?? ''))) {
            $fallbackRedirect = 'detail_produk.php?id=' . (int)$_POST['produk_id'];
        } elseif ($source === 'barter' && ctype_digit((string)($_POST['barter_id'] ?? ''))) {
            $bIdCheck = (int)$_POST['barter_id'];
            $stmtRoleChk = $db->prepare("SELECT id_pembeli FROM barter WHERE id = ? LIMIT 1");
            $stmtRoleChk->execute([$bIdCheck]);
            $bBuyerId = (int)$stmtRoleChk->fetchColumn();
            $fallbackRedirect = ($bBuyerId === $userId) ? ('status_barter.php?id=' . $bIdCheck) : 'pengajuan_barter.php';
        } else {
            $fallbackRedirect = 'cart.php';
        }

        if (!hash_equals($csrfCheckout, $postedToken)) {
            $_SESSION['checkout_flash'] = [
                'type'    => 'error',
                'message' => 'Sesi formulir tidak valid. Silakan ulangi aksi checkout.',
            ];
            header("Location: " . $fallbackRedirect);
            exit;
        }

        $intent = ['source' => $source, 'created_at' => time()];
        if ($source === 'cart') {
            $rawIds = (string)($_POST['cart_ids'] ?? '');
            $intent['cart_ids'] = array_values(array_filter(array_map('intval', explode(',', $rawIds)), static fn($v) => $v > 0));
        } elseif ($source === 'buy_now') {
            $intent['produk_id'] = (int)($_POST['produk_id'] ?? 0);
            $intent['qty']       = max(1, (int)($_POST['qty'] ?? 1));
        } elseif ($source === 'nego') {
            $intent['nego_id'] = (int)($_POST['nego_id'] ?? 0);
        } elseif ($source === 'barter') {
            $intent['barter_id'] = (int)($_POST['barter_id'] ?? 0);
        }

        $check = resolveCheckoutContext($db, $userId, $intent);
        if (!$check['ok']) {
            $_SESSION['checkout_flash'] = [
                'type'    => 'error',
                'message' => $check['error'],
            ];
            header("Location: " . $fallbackRedirect);
            exit;
        }

        $_SESSION['checkout_intent'] = $intent;
        header("Location: checkout.php");
        exit;
    }

    if ($action === 'place_order') {
        header('Content-Type: application/json; charset=utf-8');

        if (!hash_equals($csrfCheckout, $postedToken)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.']);
            exit;
        }

        $intent = $_SESSION['checkout_intent'] ?? null;
        if (!is_array($intent)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Sesi checkout telah berakhir. Silakan ulangi dari keranjang.', 'redirect' => 'cart.php']);
            exit;
        }

        if (!$hasBuyerAddress) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Lengkapi alamat pengiriman terlebih dahulu sebelum membuat pesanan.']);
            exit;
        }

        $shipId   = trim((string)($_POST['shipping_method'] ?? ''));
        $payId    = trim((string)($_POST['payment_method'] ?? ''));
        $provId   = trim((string)($_POST['payment_provider'] ?? ''));
        $noteText = trim((string)($_POST['catatan_penjual'] ?? ''));

        if (!isset($shippingById[$shipId])) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Pilih metode pengiriman yang valid.']);
            exit;
        }
        if (!isset($paymentById[$payId])) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Pilih metode pembayaran yang valid.']);
            exit;
        }
        if (mb_strlen($noteText) > 500) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Catatan untuk penjual maksimal 500 karakter.']);
            exit;
        }

        $selectedShip = $shippingById[$shipId];
        $selectedPay  = $paymentById[$payId];
        $providerName = null;

        if (!empty($selectedPay['providers'])) {
            foreach ($selectedPay['providers'] as $p) {
                if ($p['id'] === $provId) {
                    $providerName = $p['nama'];
                    break;
                }
            }
            if ($providerName === null) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Pilih provider bank atau e-wallet terlebih dahulu.']);
                exit;
            }
        }

        $ctx = resolveCheckoutContext($db, $userId, $intent);
        if (!$ctx['ok']) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => $ctx['error']]);
            exit;
        }

        ensurePesananCheckoutColumns($db);

        $namaPenerimaSnapshot = trim((string)($buyerAddressParsed['nama_penerima'] ?? '')) ?: $currentUser['nama'];
        $telpSnapshot         = trim((string)($buyerAddressParsed['telepon'] ?? '')) ?: trim((string)($userRow['no_hp'] ?? ''));
        $alamatLengkapText    = formatAlamatLengkapCheckout($buyerAddressParsed);
        $alamatKirimSnapshot  = trim(implode(' | ', array_filter([
            $namaPenerimaSnapshot,
            $telpSnapshot,
            $alamatLengkapText,
        ], static fn($v) => $v !== '')));

        try {
            $db->beginTransaction();

            // Kunci semua baris produk terkait secara atomik (FOR UPDATE)
            $productIdsToLock = [];
            foreach ($ctx['items'] as $it) {
                $productIdsToLock[] = (int)$it['produk_id'];
            }
            if (!empty($ctx['barter_meta']['items_diserahkan']) && is_array($ctx['barter_meta']['items_diserahkan'])) {
                foreach ($ctx['barter_meta']['items_diserahkan'] as $hd) {
                    $productIdsToLock[] = (int)($hd['id_produk'] ?? 0);
                }
            } elseif (!empty($ctx['barter_meta']['produk_tawar_id'])) {
                $productIdsToLock[] = (int)$ctx['barter_meta']['produk_tawar_id'];
            }
            $productIdsToLock = array_values(array_unique(array_filter($productIdsToLock, static fn(int $id): bool => $id > 0)));
            sort($productIdsToLock, SORT_NUMERIC);
            $lockPlaceholders = implode(',', array_fill(0, count($productIdsToLock), '?'));

            $stmtLock = $db->prepare("
                SELECT id, id_penjual, nama_produk, harga, stok, status_produk
                FROM produk
                WHERE id IN ($lockPlaceholders)
                ORDER BY id ASC
                FOR UPDATE
            ");
            $stmtLock->execute($productIdsToLock);
            $lockedRows = $stmtLock->fetchAll();

            $lockedProducts = [];
            foreach ($lockedRows as $lr) {
                $lockedProducts[(int)$lr['id']] = $lr;
            }

            $isHeldBarterOrder = ($ctx['tipe_transaksi'] === 'hasil_barter')
                && ((int)$ctx['barter_id'] > 0)
                && !empty($ctx['barter_meta']['stok_ditahan']);

            if ($ctx['tipe_transaksi'] === 'hasil_barter' && (int)$ctx['barter_id'] > 0) {
                $stmtLockBarter = $db->prepare("
                    SELECT b.id, b.status, b.stok_ditahan,
                           TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_detik,
                           EXISTS (
                               SELECT 1 FROM pesanan ps
                               WHERE ps.id_barter = b.id
                                 AND ps.id_pembeli = ?
                                 AND ps.status_pesanan <> 'dibatalkan'
                           ) AS my_side_exists
                    FROM barter b
                    WHERE b.id = ?
                    FOR UPDATE
                ");
                $stmtLockBarter->execute([$userId, (int)$ctx['barter_id']]);
                $lockedBarter = $stmtLockBarter->fetch();

                if (!$lockedBarter || (string)$lockedBarter['status'] !== 'diterima') {
                    throw new RuntimeException('Sesi kesepakatan barter sudah tidak aktif atau telah kedaluwarsa.');
                }
                if ((int)$lockedBarter['sisa_detik'] <= 0) {
                    throw new RuntimeException('Batas waktu Dual-Checkout 1 jam untuk barter ini telah berakhir.');
                }
                if (!empty($lockedBarter['my_side_exists'])) {
                    throw new RuntimeException('Kamu sudah menyelesaikan pembayaran Dual-Checkout pada barter ini.');
                }
                $isHeldBarterOrder = (int)$lockedBarter['stok_ditahan'] === 1;
            }

            // Re-validasi BR-01 & ketersediaan stok di dalam lock
            foreach ($ctx['items'] as $it) {
                $pid = (int)$it['produk_id'];
                if (!isset($lockedProducts[$pid])) {
                    throw new RuntimeException('Salah satu produk tidak lagi ditemukan.');
                }
                $lp = $lockedProducts[$pid];
                if ((int)$lp['id_penjual'] === $userId) {
                    throw new RuntimeException('Anda tidak dapat membeli produk milik sendiri (BR-01).');
                }
                if (!$isHeldBarterOrder && ($lp['status_produk'] !== 'tersedia' || (int)$lp['stok'] < (int)$it['qty'])) {
                    throw new RuntimeException('Stok "' . $lp['nama_produk'] . '" tidak mencukupi atau baru saja habis.');
                }
            }

            if ($ctx['tipe_transaksi'] === 'hasil_barter' && !$isHeldBarterOrder && !empty($ctx['barter_meta']['items_diserahkan'])) {
                foreach ($ctx['barter_meta']['items_diserahkan'] as $hd) {
                    $hdId  = (int)($hd['id_produk'] ?? 0);
                    $hdQty = max(1, (int)($hd['kuantitas'] ?? 1));
                    if (!isset($lockedProducts[$hdId])) {
                        throw new RuntimeException('Produk barter yang diserahkan tidak ditemukan.');
                    }
                    $lt = $lockedProducts[$hdId];
                    if ($lt['status_produk'] !== 'tersedia' || (int)$lt['stok'] < $hdQty) {
                        throw new RuntimeException('Stok "' . $lt['nama_produk'] . '" yang diserahkan tidak mencukupi.');
                    }
                }
            }

            $stmtInsertPesanan = $db->prepare("
                INSERT INTO pesanan (
                    id_pembeli, id_barter, tipe_transaksi, kurir, biaya_pengiriman,
                    biaya_layanan, biaya_proteksi, total_harga,
                    metode_bayar, provider_bayar, alamat_kirim, catatan_penjual, status_pesanan
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'dibayar')
            ");
            $stmtInsertDetail = $db->prepare("
                INSERT INTO detail_pesanan (id_pesanan, id_produk, kuantitas, harga_satuan)
                VALUES (?, ?, ?, ?)
            ");
            $stmtUpdateStok = $db->prepare("
                UPDATE produk
                SET stok = stok - ?,
                    status_produk = CASE WHEN stok - ? <= 0 THEN 'habis' ELSE status_produk END
                WHERE id = ?
            ");
            $stmtFailNego = $db->prepare("
                UPDATE negosiasi
                SET status = 'gagal'
                WHERE id_produk = ?
                  AND status IN ('pending', 'counter_offer')
                  AND (? <= 0 OR kuantitas > ?)
            ");

            $createdOrderIds = [];
            $stockChanges = [];

            // Pecah otomatis 1 baris `pesanan` per penjual agar tiap toko punya nomor resi sendiri
            foreach ($ctx['seller_groups'] as $group) {
                $groupSubtotal = (int)$group['subtotal'];
                $groupOngkir   = (int)$selectedShip['tarif'];
                $groupLayanan  = CHECKOUT_SERVICE_FEE;
                $groupProteksi = CHECKOUT_PROTECTION_FEE;
                $groupTotal    = $groupSubtotal + $groupOngkir + $groupLayanan + $groupProteksi;

                $stmtInsertPesanan->execute([
                    $userId,
                    $ctx['tipe_transaksi'] === 'hasil_barter' && (int)$ctx['barter_id'] > 0 ? (int)$ctx['barter_id'] : null,
                    $ctx['tipe_transaksi'],
                    $selectedShip['nama'],
                    $groupOngkir,
                    $groupLayanan,
                    $groupProteksi,
                    $groupTotal,
                    $selectedPay['db_enum'],
                    $providerName,
                    $alamatKirimSnapshot,
                    $noteText !== '' ? $noteText : null,
                ]);
                $orderId = (int)$db->lastInsertId();
                $createdOrderIds[] = $orderId;

                foreach ($group['items'] as $item) {
                    $pid = (int)$item['produk_id'];
                    $qty = (int)$item['qty'];

                    $stmtInsertDetail->execute([
                        $orderId,
                        $pid,
                        $qty,
                        (int)$item['harga'],
                    ]);

                    // BR-02: Pengurangan stok atomik (dilewati bila stok barter sudah ditahan saat deal)
                    if (!$isHeldBarterOrder) {
                        $stmtUpdateStok->execute([$qty, $qty, $pid]);
                        $newStok = max(0, (int)$lockedProducts[$pid]['stok'] - $qty);
                        $lockedProducts[$pid]['stok'] = $newStok;
                        $stockChanges[$pid] = $newStok;
                    }
                }
            }

            // BR-02 Khusus Barter legacy (hanya jika stok belum ditahan saat deal)
            if ($ctx['tipe_transaksi'] === 'hasil_barter' && !$isHeldBarterOrder && !empty($ctx['barter_meta']['items_diserahkan'])) {
                foreach ($ctx['barter_meta']['items_diserahkan'] as $hd) {
                    $hdId  = (int)($hd['id_produk'] ?? 0);
                    $hdQty = max(1, (int)($hd['kuantitas'] ?? 1));
                    if ($hdId > 0 && isset($lockedProducts[$hdId])) {
                        $stmtUpdateStok->execute([$hdQty, $hdQty, $hdId]);
                        $newStokTawar = max(0, (int)$lockedProducts[$hdId]['stok'] - $hdQty);
                        $lockedProducts[$hdId]['stok'] = $newStokTawar;
                        $stockChanges[$hdId] = $newStokTawar;
                    }
                }
            }

            // BR-03: Auto-gagal penawaran nego & barter aktif lain (termasuk M-to-N barter_item) yang kuantitasnya melebihi sisa stok
            ensureBarterSchemaColumns($db);
            foreach ($stockChanges as $pid => $remainingStock) {
                $stmtFailNego->execute([$pid, $remainingStock, $remainingStock]);
                gugurkanPenawaranKenaStokBarter($db, (int)$pid, (int)$remainingStock);
            }

            // Hapus hanya item yang di-checkout dari tabel `keranjang` bila berasal dari keranjang
            if ($ctx['source'] === 'cart' && !empty($ctx['cart_ids'])) {
                $delPlaceholders = implode(',', array_fill(0, count($ctx['cart_ids']), '?'));
                $stmtDelCart = $db->prepare("DELETE FROM keranjang WHERE id_pembeli = ? AND id IN ($delPlaceholders)");
                $stmtDelCart->execute([$userId, ...$ctx['cart_ids']]);
            }

            $db->commit();

            $_SESSION['last_checkout_orders'] = [
                'order_ids'  => $createdOrderIds,
                'created_at' => time(),
            ];
            unset($_SESSION['checkout_intent']);

            echo json_encode([
                'success'   => true,
                'redirect'  => 'konfirmasi_order.php',
                'order_ids' => $createdOrderIds,
            ]);
            exit;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errMsg = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Terjadi kesalahan saat memproses pesanan. Silakan coba lagi.';
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => $errMsg]);
            exit;
        }
    }

    // Aksi POST tidak dikenal
    header("Location: cart.php");
    exit;
}

// ==========================================================
// GUARD AKSES GET: Dilarang buka checkout.php tanpa aksi beli
// ==========================================================
$checkoutIntent = $_SESSION['checkout_intent'] ?? null;
if (!is_array($checkoutIntent)) {
    $_SESSION['checkout_flash'] = [
        'type'    => 'error',
        'message' => 'Silakan pilih produk melalui keranjang atau tombol Beli Sekarang sebelum menuju checkout.',
    ];
    header("Location: cart.php");
    exit;
}

$checkoutCtx = resolveCheckoutContext($db, $userId, $checkoutIntent);
if (!$checkoutCtx['ok']) {
    unset($_SESSION['checkout_intent']);
    $_SESSION['checkout_flash'] = [
        'type'    => 'error',
        'message' => $checkoutCtx['error'],
    ];
    header("Location: cart.php");
    exit;
}

$checkoutItems       = $checkoutCtx['items'];
$sellerGroups        = $checkoutCtx['seller_groups'];
$sellerCount         = max(1, count($sellerGroups));
$tipeTransaksi       = $checkoutCtx['tipe_transaksi'];
$barterMeta          = $checkoutCtx['barter_meta'];
$uniqueProductsCount = count($checkoutItems);
$totalQty            = (int)$checkoutCtx['total_qty'];
$totalProduk         = (int)$checkoutCtx['total_produk'];
$checkoutSource      = (string)($checkoutIntent['source'] ?? '');
$backDetailProdukId  = !empty($checkoutItems[0]['produk_id']) ? (int)$checkoutItems[0]['produk_id'] : 0;
if ($checkoutSource === 'cart') {
    $backTargetUrl    = 'cart.php';
    $backTargetLabel  = 'Kembali ke Keranjang';
    $backModalTitle   = 'Kembali ke Keranjang?';
    $backModalMessage = 'Data pengiriman atau metode pembayaran yang dipilih di halaman checkout ini belum disimpan. Yakin ingin kembali ke keranjang?';
} elseif ($checkoutSource === 'nego') {
    $negoBackId       = (int)($checkoutCtx['nego_id'] ?? ($checkoutIntent['nego_id'] ?? 0));
    $backTargetUrl    = $negoBackId > 0 ? ('status_negosiasi.php?id=' . $negoBackId) : 'nego_buyer.php';
    $backTargetLabel  = 'Kembali ke Status Negosiasi';
    $backModalTitle   = 'Kembali ke Status Negosiasi?';
    $backModalMessage = 'Data pengiriman atau metode pembayaran yang dipilih di halaman checkout ini belum disimpan. Yakin ingin kembali ke halaman status negosiasi?';
} elseif ($checkoutSource === 'barter') {
    $barterBackId     = (int)($checkoutCtx['barter_id'] ?? ($checkoutIntent['barter_id'] ?? 0));
    $backTargetUrl    = $barterBackId > 0 ? ('status_barter.php?id=' . $barterBackId) : 'barter_buyer.php';
    $backTargetLabel  = 'Kembali ke Status Barter';
    $backModalTitle   = 'Kembali ke Status Barter?';
    $backModalMessage = 'Data pengiriman atau metode pembayaran yang dipilih di halaman checkout ini belum disimpan. Yakin ingin kembali ke halaman status barter?';
} else {
    $backTargetUrl    = $backDetailProdukId > 0 ? ('detail_produk.php?id=' . $backDetailProdukId) : 'index.php';
    $backTargetLabel  = 'Kembali ke Detail Produk';
    $backModalTitle   = 'Kembali ke Detail Produk?';
    $backModalMessage = 'Data pengiriman atau metode pembayaran yang dipilih di halaman checkout ini belum disimpan. Yakin ingin kembali ke halaman produk?';
}

$defaultShippingId      = $shippingMethods[0]['id'];
$defaultPaymentId       = $paymentMethods[0]['id'];
$biayaPengirimanAwal    = (int)$shippingMethods[0]['tarif'] * $sellerCount;
$biayaLayananTotal      = CHECKOUT_SERVICE_FEE * $sellerCount;
$biayaProteksiTotal     = CHECKOUT_PROTECTION_FEE * $sellerCount;
$totalTagihanAwal       = $totalProduk + $biayaPengirimanAwal + $biayaLayananTotal + $biayaProteksiTotal;

$shippingAddress = null;
if ($hasBuyerAddress) {
    $namaPenerimaDisplay = trim((string)($buyerAddressParsed['nama_penerima'] ?? '')) ?: $currentUser['nama'];
    $telpDisplay         = trim((string)($buyerAddressParsed['telepon'] ?? '')) ?: trim((string)($userRow['no_hp'] ?? ''));
    $shippingAddress = [
        'nama_penerima'      => $namaPenerimaDisplay,
        'telepon'            => $telpDisplay !== '' ? $telpDisplay : 'Nomor HP belum diisi',
        'label'              => 'ALAMAT ANDA',
        'alamat_lengkap'     => formatAlamatLengkapCheckout($buyerAddressParsed),
        'catatan_verifikasi' => 'Alamat tersimpan di akun Loot-E kamu',
    ];
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Checkout | Loot-E</title>

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />

    <script src="https://unpkg.com/@phosphor-icons/web" defer></script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        ye: '#FFC914',
                        ch: '#272727',
                        brand: {
                            yellow: '#FFC914',
                            dark: '#272727',
                            footer: '#272727',
                            bg: '#F4F5F7'
                        }
                    },
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif']
                    }
                }
            }
        };
    </script>

    <style>
        :root {
            --brand-yellow: #FFC914;
            --brand-dark: #272727;
        }

        a[href],
        button:not(:disabled),
        label[for],
        label:has(input[type="radio"]) {
            cursor: pointer;
        }

        button:disabled {
            cursor: not-allowed;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        textarea:focus-visible,
        label:has(input[type="radio"]:focus-visible) {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        dialog::backdrop {
            background: rgba(39, 39, 39, 0.58);
        }

        @media (prefers-reduced-motion: reduce) {
            * {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
            }
        }
    </style>
</head>

<body class="bg-[#F4F5F7] font-sans text-gray-800 antialiased min-h-screen flex flex-col">

    <!-- Header & Navigasi Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 md:px-12 py-6 sm:py-8">

        <!-- Tombol Kembali -->
        <div class="mb-2.5">
            <a href="<?= htmlspecialchars($backTargetUrl, ENT_QUOTES, 'UTF-8') ?>" id="btn-back-detail"
                data-confirm-title="<?= htmlspecialchars($backModalTitle, ENT_QUOTES, 'UTF-8') ?>"
                data-confirm-message="<?= htmlspecialchars($backModalMessage, ENT_QUOTES, 'UTF-8') ?>"
                class="inline-flex items-center gap-2 min-h-[40px] px-3 -ml-3 text-xs sm:text-[13px] font-semibold text-gray-600 hover:text-[#272727] rounded-[2px] transition">
                <i class="ph-bold ph-arrow-left text-sm" aria-hidden="true"></i>
                <span><?= htmlspecialchars($backTargetLabel, ENT_QUOTES, 'UTF-8') ?></span>
            </a>
        </div>

        <!-- Header Halaman & Indikator Tahap (Seragam dengan konfirmasi_order.php) -->
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
            <div>
                <h1 class="text-xl sm:text-2xl font-extrabold text-[#272727] tracking-tight">
                    Checkout
                </h1>
                <p class="text-xs sm:text-sm text-gray-600 mt-1">
                    Lengkapi informasi pengiriman dan pembayaran pesananmu secara aman.
                </p>
            </div>

            <nav aria-label="Tahap checkout"
                class="bg-white border border-gray-200/80 px-4 py-2.5 shadow-2xs inline-flex items-center gap-2 sm:gap-3 flex-wrap self-start md:self-auto">
                <!-- Tahap 1: Keranjang (Selesai) -->
                <a href="cart.php" class="inline-flex items-center gap-1.5 text-xs font-semibold text-[#272727] hover:underline">
                    <span class="w-5 h-5 rounded-full bg-[#272727] text-white inline-flex items-center justify-center shrink-0">
                        <i class="ph-bold ph-check text-[10px]" aria-hidden="true"></i>
                    </span>
                    <span>Keranjang</span>
                </a>

                <!-- Garis Progres 1 (Penuh, seragam dengan konfirmasi_order.php) -->
                <span class="w-5 sm:w-8 h-[2px] bg-[#272727] rounded-full" aria-hidden="true"></span>

                <!-- Tahap 2: Checkout (Aktif) -->
                <span id="stepper-step-2" class="inline-flex items-center gap-1.5 text-xs font-bold text-[#272727]" aria-current="step">
                    <span id="stepper-step-2-badge" class="w-5 h-5 rounded-full bg-brand-yellow text-[#272727] inline-flex items-center justify-center text-[11px] font-extrabold shrink-0">
                        2
                    </span>
                    <span>Checkout</span>
                </span>

                <!-- Garis Progres 2 (Menuju Pesanan Selesai) -->
                <span class="w-8 sm:w-12 h-[2px] bg-gray-200 rounded-full relative overflow-hidden" aria-hidden="true">
                    <span id="stepper-line-2-fill" class="block h-full bg-[#272727] rounded-full" style="width: 0%;"></span>
                </span>

                <!-- Tahap 3: Pesanan Selesai -->
                <span id="stepper-step-3" class="inline-flex items-center gap-1.5 text-xs font-medium text-gray-500">
                    <span id="stepper-step-3-badge" class="w-5 h-5 rounded-full bg-gray-200 text-gray-600 inline-flex items-center justify-center text-[11px] font-bold shrink-0">
                        3
                    </span>
                    <span>Pesanan Selesai</span>
                </span>
            </nav>
        </div>

        <!-- Grid Utama 2 Kolom -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 lg:gap-6 items-start">

            <!-- Kolom Kiri: Alamat, Pengiriman, Catatan, Pembayaran -->
            <div class="lg:col-span-8 space-y-5">

                <!-- Kartu 1: Alamat Pengiriman -->
                <section class="bg-white border border-gray-200/80 p-5 sm:p-6 shadow-2xs" aria-labelledby="heading-alamat">
                    <div class="flex items-center justify-between gap-3 mb-4">
                        <div class="flex items-center gap-2">
                            <i class="ph ph-map-pin text-lg text-[#272727]" aria-hidden="true"></i>
                            <h2 id="heading-alamat" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                Alamat Pengiriman
                            </h2>
                        </div>
                        <a href="alamat_user.php?redirect=checkout.php&amp;state=<?= $hasBuyerAddress ? 'edit' : 'tambah' ?>"
                            class="inline-flex items-center gap-1.5 text-xs font-semibold text-[#272727] hover:text-amber-700 transition min-h-[44px] -my-2 px-1">
                            <i class="ph ph-pencil-simple text-sm" aria-hidden="true"></i>
                            <span><?= $hasBuyerAddress ? 'Ubah Alamat' : 'Tambah Alamat' ?></span>
                        </a>
                    </div>

                    <?php if ($hasBuyerAddress && $shippingAddress): ?>
                        <div class="bg-[#F9FAFB] border border-gray-200/70 p-4">
                            <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5">
                                <span class="text-sm font-bold text-[#272727]">
                                    <?= htmlspecialchars($shippingAddress['nama_penerima'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <span class="text-gray-300" aria-hidden="true">|</span>
                                <span class="text-xs sm:text-[13px] font-medium text-gray-600 tabular-nums">
                                    <?= htmlspecialchars($shippingAddress['telepon'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <span class="bg-[#272727] text-white text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-[2px]">
                                    <?= htmlspecialchars($shippingAddress['label'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <p class="text-xs sm:text-[13px] text-gray-700 leading-relaxed mt-1.5">
                                <?= htmlspecialchars($shippingAddress['alamat_lengkap'], ENT_QUOTES, 'UTF-8') ?>
                            </p>

                            <p class="text-[11px] text-gray-600 mt-2.5 flex items-center gap-1.5">
                                <i class="ph ph-check-circle text-sm text-gray-600 shrink-0" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($shippingAddress['catatan_verifikasi'], ENT_QUOTES, 'UTF-8') ?></span>
                            </p>
                        </div>
                    <?php else: ?>
                        <div class="bg-amber-50 border border-amber-200 p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div class="flex items-start gap-2.5">
                                <i class="ph-fill ph-warning-circle text-amber-600 text-lg shrink-0 mt-0.5" aria-hidden="true"></i>
                                <div>
                                    <p class="text-xs sm:text-sm font-bold text-amber-900">Alamat pengiriman belum diisi</p>
                                    <p class="text-xs text-amber-800 mt-0.5 leading-relaxed">
                                        Lengkapi alamat pengirimanmu terlebih dahulu agar pesanan dapat diproses oleh penjual.
                                    </p>
                                </div>
                            </div>
                            <a href="alamat_user.php?redirect=checkout.php&amp;state=tambah"
                                class="inline-flex items-center justify-center gap-1.5 bg-[#272727] hover:bg-black text-white text-xs font-bold px-4 py-2.5 min-h-[44px] shrink-0 transition">
                                <i class="ph-bold ph-plus text-xs" aria-hidden="true"></i>
                                <span>Isi Alamat</span>
                            </a>
                        </div>
                    <?php endif; ?>
                </section>

                <!-- Kartu 2: Pilihan Pengiriman -->
                <section class="bg-white border border-gray-200/80 p-5 sm:p-6 shadow-2xs" aria-labelledby="heading-pengiriman">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                        <div class="flex items-center gap-2">
                            <i class="ph ph-truck text-lg text-[#272727]" aria-hidden="true"></i>
                            <h2 id="heading-pengiriman" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                Pilihan Pengiriman
                            </h2>
                        </div>
                        <span class="bg-[#FEF08A]/70 border border-[#FACC15]/70 text-[#272727] text-[10px] font-bold uppercase tracking-wide px-2.5 py-1 inline-flex items-center gap-1 rounded-[2px]">
                            <i class="ph ph-check-circle text-xs" aria-hidden="true"></i>
                            <span>Garansi Tepat Waktu</span>
                        </span>
                    </div>

                    <?php if ($sellerCount > 1): ?>
                        <p class="text-xs text-gray-600 bg-[#F9FAFB] border border-gray-200/80 px-3.5 py-2.5 mb-3.5 flex items-start gap-2">
                            <i class="ph ph-info text-sm text-[#272727] shrink-0 mt-0.5" aria-hidden="true"></i>
                            <span>Pesananmu berasal dari <strong class="text-[#272727]"><?= $sellerCount ?> toko berbeda</strong>. Sistem otomatis memisahkan resi pengiriman per toko sehingga tarif pengiriman dihitung per toko.</span>
                        </p>
                    <?php endif; ?>

                    <fieldset>
                        <legend class="sr-only">Pilih jasa pengiriman</legend>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3" id="shipping-options">
                            <?php foreach ($shippingMethods as $method):
                                $isSelected = ($method['id'] === $defaultShippingId);
                            ?>
                                <label class="shipping-option-card flex flex-col justify-between p-3.5 transition <?= $isSelected ? 'border-2 border-brand-yellow bg-[#FFFDF5]' : 'border border-gray-200 bg-white hover:border-gray-300' ?>">
                                    <input type="radio"
                                        name="shipping_method"
                                        value="<?= htmlspecialchars($method['id'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-label="<?= htmlspecialchars($method['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-cost="<?= (int)$method['tarif'] ?>"
                                        class="sr-only"
                                        <?= $isSelected ? 'checked' : '' ?> />

                                    <div class="flex items-start justify-between gap-2">
                                        <div>
                                            <span class="block text-xs sm:text-[13px] font-bold text-[#272727]">
                                                <?= htmlspecialchars($method['nama'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <span class="block text-[11px] text-gray-600 mt-0.5">
                                                <?= htmlspecialchars($method['estimasi'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </div>
                                        <span class="shipping-radio-dot w-4 h-4 rounded-full shrink-0 mt-0.5 flex items-center justify-center <?= $isSelected ? 'border-2 border-[#272727] bg-brand-yellow' : 'border border-gray-300 bg-white' ?>" aria-hidden="true">
                                            <span class="w-1.5 h-1.5 rounded-full bg-[#272727] <?= $isSelected ? '' : 'hidden' ?>"></span>
                                        </span>
                                    </div>

                                    <div class="border-t border-gray-100 mt-4 pt-2.5 flex items-baseline justify-between gap-2">
                                        <span class="text-[11px] text-gray-600"><?= $sellerCount > 1 ? 'Tarif / toko' : 'Tarif' ?></span>
                                        <span class="text-sm font-extrabold text-[#272727] tabular-nums">
                                            <?= htmlspecialchars(formatHargaCheckout((int)$method['tarif']), ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                </section>

                <!-- Kartu 3: Catatan untuk Penjual (Opsional) -->
                <section class="bg-white border border-gray-200/80 p-5 sm:p-6 shadow-2xs">
                    <div class="flex items-center gap-2 mb-3.5">
                        <i class="ph ph-note-pencil text-lg text-[#272727]" aria-hidden="true"></i>
                        <label for="seller-note" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                            Catatan untuk Penjual (Opsional)
                        </label>
                    </div>

                    <textarea id="seller-note"
                        name="catatan_penjual"
                        rows="3"
                        maxlength="500"
                        placeholder="Tulis catatan tambahan untuk penjual (misal: packaging ekstra tebal, jangan dibanting, cek segel garansi)..."
                        class="w-full bg-[#FAFAFA] border border-gray-200 px-3.5 py-2.5 text-xs sm:text-[13px] text-gray-800 placeholder-gray-500 focus:bg-white focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition resize-y"></textarea>

                    <p class="text-[11px] text-gray-600 mt-2">
                        Penjual akan menerima instruksi khusus ini saat memproses packing pesanan.
                    </p>
                </section>

                <!-- Kartu 4: Metode Pembayaran -->
                <section class="bg-white border border-gray-200/80 p-5 sm:p-6 shadow-2xs" aria-labelledby="heading-pembayaran">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                        <div class="flex items-center gap-2">
                            <i class="ph ph-wallet text-lg text-[#272727]" aria-hidden="true"></i>
                            <h2 id="heading-pembayaran" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                Metode Pembayaran
                            </h2>
                        </div>
                        <span class="bg-gray-100 border border-gray-200/80 text-gray-700 text-[11px] font-semibold px-2.5 py-1 inline-flex items-center gap-1.5 rounded-[2px]">
                            <i class="ph ph-lock-simple text-xs" aria-hidden="true"></i>
                            <span>Verifikasi Otomatis</span>
                        </span>
                    </div>

                    <fieldset>
                        <legend class="sr-only">Pilih metode pembayaran</legend>
                        <div class="space-y-2.5" id="payment-options">
                            <?php foreach ($paymentMethods as $method):
                                $isSelected   = ($method['id'] === $defaultPaymentId);
                                $hasProviders = !empty($method['providers']);
                            ?>
                                <div class="payment-method-group rounded-2xl transition overflow-hidden <?= $isSelected ? 'border-2 border-brand-yellow bg-[#FFFDF5]/60' : 'border border-transparent hover:border-gray-200 hover:bg-gray-50/70' ?>">
                                    <label class="payment-option-card flex items-center justify-between gap-3 px-4 py-3.5">
                                        <input type="radio"
                                            name="payment_method"
                                            value="<?= htmlspecialchars($method['id'], ENT_QUOTES, 'UTF-8') ?>"
                                            data-label="<?= htmlspecialchars($method['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                            class="sr-only"
                                            <?= $isSelected ? 'checked' : '' ?> />

                                        <div class="flex items-start gap-3 min-w-0">
                                            <span class="payment-radio-dot w-4 h-4 rounded-full shrink-0 mt-0.5 flex items-center justify-center <?= $isSelected ? 'border-2 border-[#272727] bg-brand-yellow' : 'border border-gray-300 bg-white' ?>" aria-hidden="true">
                                                <span class="w-1.5 h-1.5 rounded-full bg-[#272727] <?= $isSelected ? '' : 'hidden' ?>"></span>
                                            </span>
                                            <div class="min-w-0">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="text-xs sm:text-[13px] font-bold text-[#272727]">
                                                        <?= htmlspecialchars($method['nama'], ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                    <?php if ($method['badge'] !== ''): ?>
                                                        <span class="bg-brand-yellow text-[#272727] text-[10px] font-extrabold uppercase tracking-wide px-1.5 py-0.5 rounded-[2px]">
                                                            <?= htmlspecialchars($method['badge'], ENT_QUOTES, 'UTF-8') ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                                <p class="text-[11px] sm:text-xs text-gray-600 mt-0.5 leading-relaxed">
                                                    <?= htmlspecialchars($method['deskripsi'], ENT_QUOTES, 'UTF-8') ?>
                                                </p>
                                            </div>
                                        </div>

                                        <div class="flex items-center gap-2 shrink-0">
                                            <i class="ph <?= htmlspecialchars($method['icon'], ENT_QUOTES, 'UTF-8') ?> text-xl text-gray-500" aria-hidden="true"></i>
                                            <?php if ($hasProviders): ?>
                                                <i class="payment-caret ph-bold ph-caret-down text-sm text-gray-500 transition-transform duration-150 <?= $isSelected ? 'rotate-180' : '' ?>" aria-hidden="true"></i>
                                            <?php endif; ?>
                                        </div>
                                    </label>

                                    <?php if ($hasProviders): ?>
                                        <div class="payment-provider-panel px-4 pb-4 pt-3 border-t border-amber-200/70 <?= $isSelected ? '' : 'hidden' ?>"
                                            data-for="<?= htmlspecialchars($method['id'], ENT_QUOTES, 'UTF-8') ?>">
                                            <p class="text-[11px] font-semibold text-gray-600 mb-2.5">
                                                <?= htmlspecialchars($method['dropdownLabel'], ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                                <?php foreach ($method['providers'] as $pIndex => $prov):
                                                    $isProvFirst = ($pIndex === 0);
                                                ?>
                                                    <label class="provider-option-card flex items-center justify-between gap-2.5 p-2.5 rounded-xl border transition <?= $isProvFirst ? 'border-brand-yellow bg-white ring-1 ring-brand-yellow/40' : 'border-gray-200 bg-white/80 hover:border-gray-300' ?>">
                                                        <input type="radio"
                                                            name="payment_provider_<?= htmlspecialchars($method['id'], ENT_QUOTES, 'UTF-8') ?>"
                                                            value="<?= htmlspecialchars($prov['id'], ENT_QUOTES, 'UTF-8') ?>"
                                                            data-provider-label="<?= htmlspecialchars($prov['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                                            class="sr-only"
                                                            <?= $isProvFirst ? 'checked' : '' ?> />

                                                        <div class="flex items-center gap-2.5 min-w-0">
                                                            <span class="w-14 h-8 bg-white border border-gray-200/90 rounded-lg flex items-center justify-center px-1.5 shrink-0">
                                                                <?= renderPaymentProviderLogo($prov['id']) ?>
                                                            </span>
                                                            <span class="text-xs font-semibold text-[#272727] truncate">
                                                                <?= htmlspecialchars($prov['nama'], ENT_QUOTES, 'UTF-8') ?>
                                                            </span>
                                                        </div>

                                                        <span class="provider-radio-dot w-3.5 h-3.5 rounded-full shrink-0 flex items-center justify-center <?= $isProvFirst ? 'border-2 border-[#272727] bg-brand-yellow' : 'border border-gray-300 bg-white' ?>" aria-hidden="true">
                                                            <span class="w-1 h-1 rounded-full bg-[#272727] <?= $isProvFirst ? '' : 'hidden' ?>"></span>
                                                        </span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                </section>
            </div>

            <!-- Kolom Kanan: Ringkasan Pesanan & Rekber Loot-E Protection -->
            <aside class="lg:col-span-4 lg:sticky lg:top-24 space-y-4" aria-label="Ringkasan Pesanan dan Proteksi">

                <!-- Kartu Ringkasan Pesanan -->
                <div class="bg-white border border-gray-200/80 p-5 sm:p-6 shadow-2xs">
                    <div class="flex items-center justify-between gap-2 pb-3 border-b border-gray-100">
                        <h2 class="text-sm sm:text-[15px] font-bold text-[#272727]">
                            Ringkasan Pesanan
                        </h2>
                        <span class="bg-gray-100 text-gray-700 text-[11px] font-semibold px-2.5 py-1">
                            <?= $uniqueProductsCount ?> Produk Unik
                        </span>
                    </div>

                    <?php if ($tipeTransaksi === 'hasil_barter' && $barterMeta): ?>
                        <div class="mt-3 bg-[#FFFDF5] border border-amber-200 px-3 py-2.5 text-[11px] text-amber-950 space-y-1">
                            <p class="font-bold flex items-center gap-1.5">
                                <i class="ph-bold ph-arrows-left-right text-xs" aria-hidden="true"></i>
                                <span>Dual-Checkout Barter (<?= htmlspecialchars((string)($barterMeta['badge_label'] ?? 'Barter'), ENT_QUOTES, 'UTF-8') ?>)</span>
                            </p>
                            <p class="leading-relaxed">
                                Barang yang kamu serahkan: <strong class="font-semibold"><?= htmlspecialchars((string)$barterMeta['nama_produk_tawar'], ENT_QUOTES, 'UTF-8') ?></strong>
                            </p>
                            <p class="text-[10.5px] text-gray-600 leading-relaxed">
                                <?= !empty($barterMeta['partner_paid'])
                                    ? 'Lawan barter sudah melunasi bagiannya. Pengiriman otomatis berjalan setelah pembayaran ini.'
                                    : 'Pengiriman kedua paket otomatis dimulai setelah kamu dan lawan barter sama-sama menyelesaikan pembayaran Rekber.' ?>
                            </p>
                        </div>
                    <?php elseif ($tipeTransaksi === 'hasil_nego'): ?>
                        <div class="mt-3 bg-amber-50 border border-amber-200/80 px-3 py-2 text-[11px] font-semibold text-amber-900 flex items-center gap-1.5">
                            <i class="ph-bold ph-tag text-xs" aria-hidden="true"></i>
                            <span>Harga Kesepakatan Negosiasi</span>
                        </div>
                    <?php endif; ?>

                    <!-- Daftar Produk -->
                    <div class="divide-y divide-gray-100">
                        <?php foreach ($checkoutItems as $item):
                            $qty      = (int)$item['qty'];
                            $harga    = (int)$item['harga'];
                            $subtotal = (int)$item['subtotal'];
                        ?>
                            <div class="flex items-center justify-between gap-3 py-3.5">
                                <div class="flex items-center gap-3 min-w-0">
                                    <div class="w-12 h-12 bg-[#FAFAFA] border border-gray-200/80 p-1 flex items-center justify-center shrink-0 overflow-hidden">
                                        <?php if (!empty($item['foto'])): ?>
                                            <img src="<?= htmlspecialchars($item['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                alt="<?= htmlspecialchars($item['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                                                width="48"
                                                height="48"
                                                class="w-full h-full object-contain" />
                                        <?php else: ?>
                                            <i class="ph <?= htmlspecialchars(kategoriIcon($item['nama_kategori']), ENT_QUOTES, 'UTF-8') ?> text-xl text-gray-600" aria-hidden="true"></i>
                                        <?php endif; ?>
                                    </div>
                                    <div class="min-w-0">
                                        <p class="text-xs font-bold text-[#272727] truncate" title="<?= htmlspecialchars($item['nama_produk'], ENT_QUOTES, 'UTF-8') ?>">
                                            <?= htmlspecialchars($item['nama_produk'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                        <p class="text-[11px] text-gray-600 mt-0.5 tabular-nums">
                                            <?php if ($tipeTransaksi === 'hasil_barter'): ?>
                                                <?= $qty ?>x Barter<?= $subtotal > 0 ? ' + Tambah Dana' : ' (Rp0)' ?>
                                            <?php else: ?>
                                                <?= $qty ?>x <?= htmlspecialchars(formatHargaCheckout($harga), ENT_QUOTES, 'UTF-8') ?>
                                            <?php endif; ?>
                                        </p>
                                        <?php if ($sellerCount > 1): ?>
                                            <p class="text-[10px] text-gray-500 truncate mt-0.5">
                                                Toko: <?= htmlspecialchars($item['nama_penjual'], ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <span class="text-xs font-bold text-[#272727] shrink-0 tabular-nums">
                                    <?= htmlspecialchars(formatHargaCheckout($subtotal), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- Rincian Biaya -->
                    <div class="border-t border-gray-200/80 pt-4 space-y-2.5 text-xs">
                        <div class="flex items-center justify-between gap-2 text-gray-600">
                            <span>
                                <?= $tipeTransaksi === 'hasil_barter' ? 'Tambah Dana Barter' : 'Total Produk (' . $totalQty . ' item)' ?>
                            </span>
                            <span class="font-semibold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatHargaCheckout($totalProduk), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <div class="flex items-center justify-between gap-2 text-gray-600">
                            <span>
                                Biaya Pengiriman (<span id="summary-shipping-name"><?= htmlspecialchars($shippingMethods[0]['nama'], ENT_QUOTES, 'UTF-8') ?></span><?= $sellerCount > 1 ? ' × ' . $sellerCount . ' Toko' : '' ?>)
                            </span>
                            <span id="summary-shipping-cost" class="font-semibold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatHargaCheckout($biayaPengirimanAwal), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <div class="flex items-center justify-between gap-2 text-gray-600">
                            <span>Biaya Layanan<?= $sellerCount > 1 ? ' (' . $sellerCount . ' Pesanan)' : '' ?></span>
                            <span class="font-semibold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatHargaCheckout($biayaLayananTotal), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <div class="flex items-center justify-between gap-2 text-gray-600">
                            <span class="inline-flex items-center gap-1">
                                <span>Asuransi &amp; Proteksi<?= $sellerCount > 1 ? ' (' . $sellerCount . ' Pesanan)' : '' ?></span>
                                <button type="button"
                                    id="btn-info-proteksi"
                                    aria-expanded="false"
                                    aria-controls="proteksi-info-note"
                                    aria-label="Informasi Asuransi dan Proteksi"
                                    class="w-6 h-6 -my-1 inline-flex items-center justify-center rounded-full text-gray-500 hover:text-[#272727] hover:bg-gray-100 transition">
                                    <i class="ph ph-info text-xs" aria-hidden="true"></i>
                                </button>
                            </span>
                            <span class="font-semibold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatHargaCheckout($biayaProteksiTotal), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <p id="proteksi-info-note" class="hidden text-[11px] text-gray-600 bg-[#FAFAFA] border border-gray-200/80 p-2.5 leading-relaxed">
                            Perlindungan kerusakan atau kehilangan selama pengiriman serta jaminan pemeriksaan unit 2x24 jam sebelum dana diteruskan ke penjual.
                        </p>
                    </div>

                    <!-- Total Tagihan -->
                    <div class="border-t border-gray-200/80 pt-4 mt-4 mb-5">
                        <div class="flex items-baseline justify-between gap-2">
                            <span class="text-sm font-bold text-[#272727]">Total Tagihan</span>
                            <span id="summary-grand-total" class="text-lg sm:text-xl font-extrabold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatHargaCheckout($totalTagihanAwal), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>
                        <p class="text-[11px] text-gray-500 mt-0.5">
                            Termasuk PPN &amp; Biaya Penanganan
                        </p>
                    </div>

                    <!-- Alert Error Pemrosesan -->
                    <div id="checkout-error-box"
                        class="hidden mb-4 bg-red-50 border border-red-200 text-red-700 text-xs p-3 leading-relaxed"
                        role="alert"></div>

                    <!-- Tombol CTA Utama -->
                    <button type="button"
                        id="btn-buat-pesanan"
                        <?= !$hasBuyerAddress ? 'disabled title="Lengkapi alamat pengiriman terlebih dahulu"' : '' ?>
                        class="w-full min-h-[44px] bg-brand-yellow hover:bg-yellow-400 active:bg-yellow-500 disabled:opacity-50 disabled:hover:bg-brand-yellow text-[#272727] font-bold text-sm py-3 px-4 transition shadow-2xs">
                        Buat Pesanan
                    </button>

                    <?php if (!$hasBuyerAddress): ?>
                        <p class="text-[11px] text-amber-800 text-center mt-2 font-medium">
                            Isi alamat pengiriman terlebih dahulu untuk mengaktifkan tombol Buat Pesanan.
                        </p>
                    <?php endif; ?>

                    <p class="text-[11px] text-gray-500 text-center mt-3 leading-relaxed">
                        Dengan melanjutkan, kamu menyetujui
                        <a href="help.php" class="text-gray-700 font-medium hover:underline">
                            Syarat &amp; Ketentuan Transaksi Loot-E
                        </a>
                    </p>
                </div>

                <!-- Kartu Rekber Loot-E Protection -->
                <div class="bg-gradient-to-br from-[#FFFDF2] via-[#FFF9DB] to-[#FFF3B8]/80 border border-[#F5E08E] p-4 sm:p-5 shadow-2xs">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2 min-w-0">
                            <i class="ph ph-shield-check text-lg text-[#272727] shrink-0" aria-hidden="true"></i>
                            <h3 class="text-xs sm:text-[13px] font-bold text-[#272727]">
                                Rekber Loot-E Protection
                            </h3>
                        </div>
                        <span class="bg-brand-yellow text-[#272727] text-[10px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-[2px] shrink-0">
                            Aman
                        </span>
                    </div>

                    <p class="text-xs text-gray-700 leading-relaxed mt-2 mb-3.5">
                        Transaksi menggunakan sistem perlindungan Loot-E untuk membantu menjaga keamanan proses jual beli.
                    </p>

                    <div class="grid grid-cols-2 gap-2">
                        <div class="bg-white/90 border border-[#F3E2A2] px-2.5 py-2 flex items-center gap-1.5 text-[11px] font-semibold text-[#272727]">
                            <i class="ph ph-lock-simple text-xs text-gray-600 shrink-0" aria-hidden="true"></i>
                            <span>Garansi Uang Kembali</span>
                        </div>
                        <div class="bg-white/90 border border-[#F3E2A2] px-2.5 py-2 flex items-center gap-1.5 text-[11px] font-semibold text-[#272727]">
                            <i class="ph ph-calendar-check text-xs text-gray-600 shrink-0" aria-hidden="true"></i>
                            <span>Cek Fisik 2x24 Jam</span>
                        </div>
                    </div>
                </div>
            </aside>
        </div>
    </main>

    <!-- Modal Pembayaran QRIS (Khusus metode QRIS sebelum menyimpan pesanan & ke konfirmasi_order.php) -->
    <dialog id="qris-payment-modal"
        aria-labelledby="qris-modal-heading"
        class="bg-white border border-gray-200 p-0 max-w-md w-[calc(100%-2rem)] shadow-2xl m-auto overflow-hidden">
        <!-- Header Gelap Brand Loot-E -->
        <div class="bg-[#272727] text-white px-5 py-3.5 flex items-center justify-between gap-3">
            <div class="flex items-center gap-2.5">
                <img src="assets/logo.png" alt="Logo Loot-E" width="28" height="28" class="w-7 h-7 rounded-full object-cover shrink-0" />
                <span class="font-bold text-sm tracking-wide">Loot-<span class="text-brand-yellow">E</span></span>
                <span class="bg-brand-yellow text-[#272727] text-[10px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-[2px]">
                    QRIS
                </span>
            </div>
            <button type="button"
                id="btn-qris-close"
                aria-label="Batalkan dan tutup modal QRIS"
                class="w-9 h-9 rounded-full flex items-center justify-center text-gray-300 hover:text-white hover:bg-white/10 transition">
                <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
            </button>
        </div>

        <!-- Bar Total & Hitung Mundur Otomatis -->
        <div class="bg-[#FFFDF5] border-b border-amber-200/80 px-5 py-3 flex items-center justify-between gap-3">
            <div>
                <span class="block text-[11px] font-medium text-gray-600">Total Pembayaran</span>
                <span id="qris-total-amount" class="block text-lg font-extrabold text-[#272727] tabular-nums leading-tight">
                    <?= htmlspecialchars(formatHargaCheckout($totalTagihanAwal), ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
            <div class="bg-[#272727] text-white text-[11px] font-bold px-3 py-1.5 rounded-full inline-flex items-center gap-1.5 tabular-nums shrink-0">
                <i class="ph ph-timer text-brand-yellow text-sm" aria-hidden="true"></i>
                <span>Otomatis <span id="qris-countdown">8</span>d</span>
            </div>
        </div>

        <!-- Area Kode QRIS -->
        <div class="px-5 pt-5 pb-4 text-center">
            <h2 id="qris-modal-heading" class="text-[11px] font-bold uppercase tracking-wider text-gray-600 mb-3">
                Scan QRIS untuk Menyelesaikan Pembayaran
            </h2>

            <div class="relative inline-flex items-center justify-center p-4 bg-white border-2 border-[#272727] shadow-xs">
                <!-- 4 Sudut Aksen Industrial Kuning -->
                <span class="absolute -top-0.5 -left-0.5 w-4 h-4 border-t-[3px] border-l-[3px] border-brand-yellow pointer-events-none" aria-hidden="true"></span>
                <span class="absolute -top-0.5 -right-0.5 w-4 h-4 border-t-[3px] border-r-[3px] border-brand-yellow pointer-events-none" aria-hidden="true"></span>
                <span class="absolute -bottom-0.5 -left-0.5 w-4 h-4 border-b-[3px] border-l-[3px] border-brand-yellow pointer-events-none" aria-hidden="true"></span>
                <span class="absolute -bottom-0.5 -right-0.5 w-4 h-4 border-b-[3px] border-r-[3px] border-brand-yellow pointer-events-none" aria-hidden="true"></span>

                <img src="assets/qris.png"
                    alt="Kode QRIS Pembayaran Loot-E"
                    width="208"
                    height="208"
                    class="w-[196px] h-[196px] sm:w-[208px] sm:h-[208px] object-contain block" />
            </div>

            <p class="text-xs font-bold text-[#272727] mt-3">
                LOOT-E REKBER ESCROW
            </p>
            <p class="text-[11px] text-gray-600 mt-0.5">
                Mendukung pembayaran instan dari e-Wallet &amp; Mobile Banking
            </p>

            <!-- Baris Logo Pendukung -->
            <div class="flex flex-wrap items-center justify-center gap-1.5 mt-3">
                <span class="w-12 h-6 bg-[#FAFAFA] border border-gray-200/80 rounded flex items-center justify-center px-1">
                    <?= renderPaymentProviderLogo('gopay') ?>
                </span>
                <span class="w-12 h-6 bg-[#FAFAFA] border border-gray-200/80 rounded flex items-center justify-center px-1">
                    <?= renderPaymentProviderLogo('ovo') ?>
                </span>
                <span class="w-12 h-6 bg-[#FAFAFA] border border-gray-200/80 rounded flex items-center justify-center px-1">
                    <?= renderPaymentProviderLogo('dana') ?>
                </span>
                <span class="h-6 bg-[#FAFAFA] border border-gray-200/80 rounded px-2 inline-flex items-center text-[10px] font-bold text-gray-600">
                    + All Bank
                </span>
            </div>

            <!-- Bar Progres Hitung Mundur -->
            <div class="w-full h-1.5 bg-gray-100 rounded-full overflow-hidden mt-4" aria-hidden="true">
                <div id="qris-countdown-bar" class="h-full bg-brand-yellow transition-all duration-1000 ease-linear" style="width: 100%;"></div>
            </div>
        </div>

        <!-- Footer Tombol QRIS -->
        <div class="px-5 pb-5 pt-1 flex flex-col-reverse sm:flex-row gap-2.5">
            <button type="button"
                id="btn-qris-cancel"
                class="sm:w-28 min-h-[44px] border border-gray-300 hover:bg-gray-50 text-gray-700 font-semibold text-xs sm:text-sm py-2.5 px-4 transition">
                Batal
            </button>
            <button type="button"
                id="btn-qris-done"
                class="flex-1 min-h-[44px] bg-brand-yellow hover:bg-yellow-400 active:bg-yellow-500 disabled:opacity-60 text-[#272727] font-bold text-xs sm:text-sm py-2.5 px-4 transition shadow-2xs inline-flex items-center justify-center gap-2">
                <i class="ph-bold ph-check-circle text-base" aria-hidden="true"></i>
                <span id="btn-qris-done-label">Selesai Pembayaran</span>
            </button>
        </div>
    </dialog>

    <?php require_once 'components/confirm_modal.php'; ?>

    <!-- Footer Utama -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const csrfToken        = <?= json_encode($csrfCheckout, JSON_UNESCAPED_UNICODE) ?>;
            const hasBuyerAddress  = <?= $hasBuyerAddress ? 'true' : 'false' ?>;
            const sellerCount      = <?= (int)$sellerCount ?>;
            const baseProductTotal = <?= (int)$totalProduk ?>;
            const serviceFeeTotal  = <?= (int)$biayaLayananTotal ?>;
            const protectionTotal  = <?= (int)$biayaProteksiTotal ?>;

            const shippingRadios   = document.querySelectorAll('input[name="shipping_method"]');
            const paymentRadios    = document.querySelectorAll('input[name="payment_method"]');
            const providerRadios   = document.querySelectorAll('.provider-option-card input[type="radio"]');
            const summaryShipName  = document.getElementById('summary-shipping-name');
            const summaryShipCost  = document.getElementById('summary-shipping-cost');
            const summaryGrandTot  = document.getElementById('summary-grand-total');
            const errorBox         = document.getElementById('checkout-error-box');

            const btnInfoProteksi  = document.getElementById('btn-info-proteksi');
            const proteksiInfoNote = document.getElementById('proteksi-info-note');

            const sellerNoteInput  = document.getElementById('seller-note');
            const btnBuatPesanan   = document.getElementById('btn-buat-pesanan');

            const qrisModal        = document.getElementById('qris-payment-modal');
            const qrisTotalAmount  = document.getElementById('qris-total-amount');
            const qrisCountdown    = document.getElementById('qris-countdown');
            const qrisCountdownBar = document.getElementById('qris-countdown-bar');
            const btnQrisDone      = document.getElementById('btn-qris-done');
            const btnQrisDoneLabel = document.getElementById('btn-qris-done-label');
            const btnQrisCancel    = document.getElementById('btn-qris-cancel');
            const btnQrisClose     = document.getElementById('btn-qris-close');

            const QRIS_AUTO_SECONDS = 8;
            let qrisTimerId         = null;
            let isSubmittingOrder   = false;
            let activeOrderData     = null;

            function formatRp(amount) {
                return 'Rp' + Number(amount).toLocaleString('id-ID');
            }

            function showCheckoutError(msg) {
                if (!errorBox) return;
                errorBox.textContent = msg;
                errorBox.classList.remove('hidden');
            }

            function clearCheckoutError() {
                if (!errorBox) return;
                errorBox.textContent = '';
                errorBox.classList.add('hidden');
            }

            function syncShippingSelection() {
                let selectedLabel = '';
                let unitCost      = 0;

                shippingRadios.forEach(function(radio) {
                    const card     = radio.closest('.shipping-option-card');
                    const dot      = card ? card.querySelector('.shipping-radio-dot') : null;
                    const innerDot = dot ? dot.querySelector('span') : null;
                    const checked  = radio.checked;

                    if (card) {
                        card.classList.toggle('border-2', checked);
                        card.classList.toggle('border-brand-yellow', checked);
                        card.classList.toggle('bg-[#FFFDF5]', checked);
                        card.classList.toggle('border', !checked);
                        card.classList.toggle('border-gray-200', !checked);
                        card.classList.toggle('bg-white', !checked);
                        card.classList.toggle('hover:border-gray-300', !checked);
                    }
                    if (dot) {
                        dot.classList.toggle('border-2', checked);
                        dot.classList.toggle('border-[#272727]', checked);
                        dot.classList.toggle('bg-brand-yellow', checked);
                        dot.classList.toggle('border', !checked);
                        dot.classList.toggle('border-gray-300', !checked);
                        dot.classList.toggle('bg-white', !checked);
                    }
                    if (innerDot) {
                        innerDot.classList.toggle('hidden', !checked);
                    }

                    if (checked) {
                        selectedLabel = radio.getAttribute('data-label') || '';
                        unitCost      = parseInt(radio.getAttribute('data-cost') || '0', 10);
                    }
                });

                const totalShipping = unitCost * sellerCount;
                const grandTotal    = baseProductTotal + totalShipping + serviceFeeTotal + protectionTotal;

                if (summaryShipName && selectedLabel) {
                    summaryShipName.textContent = selectedLabel;
                }
                if (summaryShipCost) {
                    summaryShipCost.textContent = formatRp(totalShipping);
                }
                if (summaryGrandTot) {
                    summaryGrandTot.textContent = formatRp(grandTotal);
                }
            }

            function syncPaymentSelection() {
                paymentRadios.forEach(function(radio) {
                    const group    = radio.closest('.payment-method-group');
                    const dot      = group ? group.querySelector('.payment-radio-dot') : null;
                    const innerDot = dot ? dot.querySelector('span') : null;
                    const panel    = group ? group.querySelector('.payment-provider-panel') : null;
                    const caret    = group ? group.querySelector('.payment-caret') : null;
                    const checked  = radio.checked;

                    if (group) {
                        group.classList.toggle('border-2', checked);
                        group.classList.toggle('border-brand-yellow', checked);
                        group.classList.toggle('bg-[#FFFDF5]/60', checked);
                        group.classList.toggle('border', !checked);
                        group.classList.toggle('border-transparent', !checked);
                        group.classList.toggle('hover:border-gray-200', !checked);
                        group.classList.toggle('hover:bg-gray-50/70', !checked);
                    }
                    if (dot) {
                        dot.classList.toggle('border-2', checked);
                        dot.classList.toggle('border-[#272727]', checked);
                        dot.classList.toggle('bg-brand-yellow', checked);
                        dot.classList.toggle('border', !checked);
                        dot.classList.toggle('border-gray-300', !checked);
                        dot.classList.toggle('bg-white', !checked);
                    }
                    if (innerDot) {
                        innerDot.classList.toggle('hidden', !checked);
                    }
                    if (panel) {
                        panel.classList.toggle('hidden', !checked);
                    }
                    if (caret) {
                        caret.classList.toggle('rotate-180', checked);
                    }
                });
            }

            function syncProviderSelection() {
                providerRadios.forEach(function(radio) {
                    const card     = radio.closest('.provider-option-card');
                    const dot      = card ? card.querySelector('.provider-radio-dot') : null;
                    const innerDot = dot ? dot.querySelector('span') : null;
                    const checked  = radio.checked;

                    if (card) {
                        card.classList.toggle('border-brand-yellow', checked);
                        card.classList.toggle('bg-white', checked);
                        card.classList.toggle('ring-1', checked);
                        card.classList.toggle('ring-brand-yellow/40', checked);
                        card.classList.toggle('border-gray-200', !checked);
                        card.classList.toggle('bg-white/80', !checked);
                        card.classList.toggle('hover:border-gray-300', !checked);
                    }
                    if (dot) {
                        dot.classList.toggle('border-2', checked);
                        dot.classList.toggle('border-[#272727]', checked);
                        dot.classList.toggle('bg-brand-yellow', checked);
                        dot.classList.toggle('border', !checked);
                        dot.classList.toggle('border-gray-300', !checked);
                        dot.classList.toggle('bg-white', !checked);
                    }
                    if (innerDot) {
                        innerDot.classList.toggle('hidden', !checked);
                    }
                });
            }

            shippingRadios.forEach(function(radio) {
                radio.addEventListener('change', syncShippingSelection);
            });
            paymentRadios.forEach(function(radio) {
                radio.addEventListener('change', syncPaymentSelection);
            });
            providerRadios.forEach(function(radio) {
                radio.addEventListener('change', syncProviderSelection);
            });

            if (btnInfoProteksi && proteksiInfoNote) {
                btnInfoProteksi.addEventListener('click', function() {
                    const willShow = proteksiInfoNote.classList.toggle('hidden') === false;
                    btnInfoProteksi.setAttribute('aria-expanded', willShow ? 'true' : 'false');
                });
            }

            function clearQrisTimer() {
                if (qrisTimerId !== null) {
                    clearInterval(qrisTimerId);
                    qrisTimerId = null;
                }
            }

            function closeQrisModal() {
                clearQrisTimer();
                if (qrisModal && qrisModal.open) {
                    qrisModal.close();
                }
            }

            function collectOrderPayload() {
                const selectedShip = document.querySelector('input[name="shipping_method"]:checked');
                const selectedPay  = document.querySelector('input[name="payment_method"]:checked');
                const shipId       = selectedShip ? selectedShip.value : 'jne_reg';
                const unitShipCost = selectedShip ? parseInt(selectedShip.getAttribute('data-cost') || '0', 10) : 0;
                const payId        = selectedPay ? selectedPay.value : 'qris';
                let provId         = '';

                if (payId && payId !== 'qris') {
                    const selectedProvider = document.querySelector('input[name="payment_provider_' + payId + '"]:checked');
                    if (selectedProvider) {
                        provId = selectedProvider.value;
                    }
                }

                return {
                    shipId: shipId,
                    payId: payId,
                    provId: provId,
                    grandTotal: baseProductTotal + (unitShipCost * sellerCount) + serviceFeeTotal + protectionTotal,
                    noteText: sellerNoteInput ? sellerNoteInput.value.trim() : ''
                };
            }

            function submitOrderToBackend(payload) {
                if (isSubmittingOrder) return;
                isSubmittingOrder = true;
                clearQrisTimer();
                clearCheckoutError();

                if (btnBuatPesanan) {
                    btnBuatPesanan.disabled = true;
                    btnBuatPesanan.textContent = 'Memproses Pesanan...';
                }
                if (btnQrisDone) {
                    btnQrisDone.disabled = true;
                }
                if (btnQrisDoneLabel) {
                    btnQrisDoneLabel.textContent = 'Menyimpan Pesanan...';
                }

                const formData = new FormData();
                formData.append('csrf_token', csrfToken);
                formData.append('action', 'place_order');
                formData.append('shipping_method', payload.shipId);
                formData.append('payment_method', payload.payId);
                formData.append('payment_provider', payload.provId);
                formData.append('catatan_penjual', payload.noteText);

                fetch('checkout.php', {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: formData
                })
                    .then(function(res) {
                        return res.json().catch(function() {
                            return { success: false, message: 'Respons server tidak valid.' };
                        });
                    })
                    .then(function(data) {
                        if (data && data.success && data.redirect) {
                            window.location.href = data.redirect;
                            return;
                        }
                        closeQrisModal();
                        showCheckoutError((data && data.message) ? data.message : 'Gagal membuat pesanan. Silakan coba lagi.');
                        if (data && data.redirect) {
                            setTimeout(function() {
                                window.location.href = data.redirect;
                            }, 1600);
                        }
                    })
                    .catch(function() {
                        closeQrisModal();
                        showCheckoutError('Terjadi kendala jaringan saat memproses pesanan. Silakan coba lagi.');
                    })
                    .finally(function() {
                        isSubmittingOrder = false;
                        if (btnBuatPesanan && hasBuyerAddress) {
                            btnBuatPesanan.disabled = false;
                            btnBuatPesanan.textContent = 'Buat Pesanan';
                        }
                        if (btnQrisDone) {
                            btnQrisDone.disabled = false;
                        }
                        if (btnQrisDoneLabel) {
                            btnQrisDoneLabel.textContent = 'Selesai Pembayaran';
                        }
                    });
            }

            function openQrisModal(payload) {
                clearQrisTimer();
                let remaining = QRIS_AUTO_SECONDS;

                if (qrisTotalAmount) qrisTotalAmount.textContent = formatRp(payload.grandTotal);
                if (qrisCountdown) qrisCountdown.textContent = String(remaining);
                if (qrisCountdownBar) {
                    qrisCountdownBar.style.transition = 'none';
                    qrisCountdownBar.style.width = '100%';
                    void qrisCountdownBar.offsetWidth;
                    qrisCountdownBar.style.transition = 'width 1000ms linear';
                }

                if (qrisModal && typeof qrisModal.showModal === 'function' && !qrisModal.open) {
                    qrisModal.showModal();
                }

                qrisTimerId = setInterval(function() {
                    remaining -= 1;
                    if (remaining <= 0) {
                        if (qrisCountdown) qrisCountdown.textContent = '0';
                        if (qrisCountdownBar) qrisCountdownBar.style.width = '0%';
                        submitOrderToBackend(payload);
                        return;
                    }
                    if (qrisCountdown) qrisCountdown.textContent = String(remaining);
                    if (qrisCountdownBar) {
                        qrisCountdownBar.style.width = ((remaining / QRIS_AUTO_SECONDS) * 100).toFixed(1) + '%';
                    }
                }, 1000);
            }

            if (btnBuatPesanan) {
                btnBuatPesanan.addEventListener('click', function() {
                    if (!hasBuyerAddress) {
                        showCheckoutError('Lengkapi alamat pengiriman terlebih dahulu sebelum membuat pesanan.');
                        return;
                    }
                    clearCheckoutError();
                    activeOrderData = collectOrderPayload();

                    if (activeOrderData.payId === 'qris') {
                        openQrisModal(activeOrderData);
                    } else {
                        submitOrderToBackend(activeOrderData);
                    }
                });
            }

            if (btnQrisDone) {
                btnQrisDone.addEventListener('click', function() {
                    if (activeOrderData) {
                        submitOrderToBackend(activeOrderData);
                    }
                });
            }

            if (btnQrisCancel) {
                btnQrisCancel.addEventListener('click', closeQrisModal);
            }
            if (btnQrisClose) {
                btnQrisClose.addEventListener('click', closeQrisModal);
            }

            if (qrisModal) {
                qrisModal.addEventListener('cancel', function(e) {
                    if (isSubmittingOrder) {
                        e.preventDefault();
                        return;
                    }
                    clearQrisTimer();
                });

                qrisModal.addEventListener('click', function(e) {
                    if (e.target === qrisModal && !isSubmittingOrder) {
                        closeQrisModal();
                    }
                });
            }

            syncShippingSelection();
            syncPaymentSelection();
            syncProviderSelection();

            const backDetailBtn = document.getElementById('btn-back-detail');
            if (backDetailBtn) {
                backDetailBtn.addEventListener('click', function(e) {
                    const targetHref = backDetailBtn.getAttribute('href') || 'index.php';
                    if (typeof window.looteConfirm === 'function') {
                        e.preventDefault();
                        window.looteConfirm({
                            title: backDetailBtn.getAttribute('data-confirm-title') || 'Kembali ke Halaman Sebelumnya?',
                            message: backDetailBtn.getAttribute('data-confirm-message') || 'Data pengiriman atau metode pembayaran yang dipilih di halaman checkout ini belum disimpan. Yakin ingin kembali?',
                            confirmText: 'Ya, Kembali',
                            variant: 'warning',
                            onConfirm: function() {
                                window.location.href = targetHref;
                            }
                        });
                    }
                });
            }
        })();
    </script>
</body>

</html>
