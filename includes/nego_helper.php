<?php
// includes/nego_helper.php - Mesin aturan harga negosiasi & koridor counter-offer Loot-E

/**
 * Menghitung kelipatan (step), rentang nominal valid, kenaikan minimal pasca-ditolak,
 * dan daftar opsi penawaran untuk fitur negosiasi (Single Source of Truth frontend & backend).
 */
function hitungAturanNego(int $hargaProduk, int $lastRejectedOffer = 0): array
{
    $harga = max(1000, $hargaProduk);

    if ($harga < 20000) {
        $step = 1000;
    } elseif ($harga < 100000) {
        $step = 5000;
    } elseif ($harga < 500000) {
        $step = 10000;
    } elseif ($harga < 2000000) {
        $step = 25000;
    } elseif ($harga < 10000000) {
        $step = 50000;
    } else {
        $step = 100000;
    }

    $baseMin  = (int)(ceil(max($step, $harga * 0.5) / $step) * $step);
    $maxValid = (int)(floor(($harga - 1) / $step) * $step);

    if ($maxValid < $step) {
        $maxValid = max(1000, $harga - 1);
    }
    if ($baseMin > $maxValid) {
        $baseMin = $maxValid;
    }

    $minRaise = max($step, (int)(ceil(($harga * 0.02) / $step) * $step));

    $rejectedFloor = 0;
    $effectiveMin  = $baseMin;
    if ($lastRejectedOffer > 0) {
        $rejectedFloor = (int)(ceil(($lastRejectedOffer + $minRaise) / $step) * $step);
        $effectiveMin  = max($baseMin, $rejectedFloor);
    }

    $canOffer = $effectiveMin <= $maxValid;
    $options  = [];
    if ($canOffer) {
        for ($v = $effectiveMin; $v <= $maxValid; $v += $step) {
            $options[] = $v;
        }
    }

    $rawDefault   = (int)(round(($harga * 0.9) / $step) * $step);
    $defaultOffer = $canOffer
        ? min($maxValid, max($effectiveMin, $rawDefault))
        : $maxValid;

    return [
        'harga_asli'         => $harga,
        'step'               => $step,
        'base_min'           => $baseMin,
        'max_valid'          => $maxValid,
        'min_raise'          => $minRaise,
        'last_rejected'      => max(0, $lastRejectedOffer),
        'rejected_floor'     => $rejectedFloor,
        'effective_min'      => $effectiveMin,
        'can_offer'          => $canOffer,
        'default_offer'      => $defaultOffer,
        'severe_discount_gt' => 25,
        'options'            => $options,
    ];
}

/**
 * Menghitung aturan counter-offer dinamis pada sesi negosiasi aktif (status_negosiasi.php & pengajuan_nego.php).
 * Input bebas berbasis angka, namun wajib kelipatan Rp 1.000 (anti permainan angka perak)
 * dan selalu mengerucut di antara tawaran terakhir pembeli dan penjual.
 */
function hitungAturanCounterNego(
    int $hargaAsli,
    int $lastBuyerOffer,
    int $lastSellerOffer = 0,
    string $role = 'pembeli'
): array {
    $step       = 1000;
    $harga      = max($step, $hargaAsli);
    $minWajar50 = (int)(ceil(max($step, $harga * 0.5) / $step) * $step);

    if ($role === 'penjual') {
        $minAllowed = (int)(ceil(($lastBuyerOffer + 1) / $step) * $step);
        if ($lastSellerOffer > 0 && $lastSellerOffer < $harga) {
            $maxAllowed = (int)(floor(($lastSellerOffer - 1) / $step) * $step);
        } else {
            $maxAllowed = (int)(floor($harga / $step) * $step);
            if ($maxAllowed < $step) {
                $maxAllowed = $harga;
            }
        }
    } else {
        $floorFromSelf = $lastBuyerOffer > 0
            ? (int)(ceil(($lastBuyerOffer + 1) / $step) * $step)
            : $minWajar50;
        $minAllowed = max($minWajar50, $floorFromSelf);

        $upperCeiling = ($lastSellerOffer > 0 && $lastSellerOffer < $harga)
            ? $lastSellerOffer
            : $harga;
        $maxAllowed = (int)(floor(($upperCeiling - 1) / $step) * $step);
    }

    $canCounter = $minAllowed <= $maxAllowed;
    $suggested  = $canCounter
        ? (int)(round((($minAllowed + $maxAllowed) / 2) / $step) * $step)
        : $minAllowed;
    if ($canCounter) {
        $suggested = min($maxAllowed, max($minAllowed, $suggested));
    }

    return [
        'role'              => $role,
        'step'              => $step,
        'harga_asli'        => $harga,
        'last_buyer_offer'  => max(0, $lastBuyerOffer),
        'last_seller_offer' => max(0, $lastSellerOffer),
        'min_allowed'       => $minAllowed,
        'max_allowed'       => $maxAllowed,
        'can_counter'       => $canCounter,
        'suggested'         => $suggested,
    ];
}
