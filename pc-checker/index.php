<?php
declare(strict_types=1);
require __DIR__ . '/lib/checker.php';
require __DIR__ . '/lib/cart.php';
if (basename($_SERVER['SCRIPT_NAME']) === 'index.php') {
    header('Location: ../pc-checker.php');exit;
}
require __DIR__.'/lib/market-session.php';
$currentUser=getCurrentUser();
$navActivePage='pc-checker';
header('Cache-Control: no-store');
try { $catalog=checkerCatalog(); }
catch (Throwable $e) { http_response_code(503); exit('Keranjang Loot-E belum dapat dimuat. Muat ulang halaman untuk mencoba lagi.'); }
$storageScope = defined('CHECKER_STORAGE_SCOPE') ? (string)CHECKER_STORAGE_SCOPE : '';
$categories = CHECKER_CATEGORIES;
?>
<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Loot-E Anti-Bottleneck</title>
<link rel="icon" type="image/png" href="assets/logo.png">
<link rel="apple-touch-icon" href="assets/logo.png">
<link rel="preload" href="pc-checker/assets/plus-jakarta-sans.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="pc-checker/assets/checker.css?v=<?= hash_file('sha256', __DIR__.'/assets/checker.css') ?>"><script src="https://unpkg.com/@phosphor-icons/web"></script>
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
                            bg: '#F8F9FA'
                        }
                    },
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif']
                    }
                }
            }
        };
    </script>
<style>.checker-session-pending > :not(#session-retry){visibility:hidden!important} .checker-session-pending dialog{visibility:hidden!important} .checker-page main.checker{box-sizing:content-box}.checker .outline:not(:focus-visible){outline-style:none}.checker-page dialog{margin:auto}.checker-page dialog:not([open]){display:none}</style></head><body class="checker-page"><p id="session-retry" hidden>Sesi belum dapat diperiksa. <a href="pc-checker.php">Muat ulang Anti-Bottleneck</a></p>
<?php require dirname(__DIR__).'/components/navbar.php'; require __DIR__.'/views/icons.php'; ?>
<main class="checker" data-storage-scope="<?= htmlspecialchars($storageScope, ENT_QUOTES, 'UTF-8') ?>">
 <div class="mb-2">
  <a href="index.php" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 hover:text-[#272727] transition">
   <i class="ph-bold ph-arrow-left text-sm" aria-hidden="true"></i>
   <span>Kembali ke Beranda</span>
  </a>
 </div>
 <header class="page-head"><h1>Anti-Bottleneck</h1><button class="quiet" id="reset" disabled><?= checkerIcon('reset') ?>Reset rakitan</button></header>
 <div class="workspace">
  <section class="visual panel" aria-labelledby="visual-title">
   <header class="section-head"><h2 id="visual-title">Visualisasi rakitan</h2></header>
   <figure><?php require __DIR__ . '/views/chassis.php'; ?><figcaption>Ilustrasi posisi komponen</figcaption></figure>
   <div class="meters"><div class="progress-label"><strong>Kategori terisi</strong><b id="progress-label">0 dari 8</b></div><div id="progress-bars" aria-hidden="true"><?php foreach ($categories as $_): ?><i></i><?php endforeach; ?></div>
   <dl><div><dt><?= checkerIcon('power') ?>Estimasi daya</dt><dd id="power-summary">Belum dihitung</dd></div><div><dt><?= checkerIcon('check') ?>Kompatibilitas hardware</dt><dd><button class="summary-link" id="summary-link"><span id="summary">Belum diperiksa</span></button></dd></div></dl></div>
  </section>
  <section class="parts panel" aria-labelledby="parts-title">
   <header class="section-head"><h2 id="parts-title">Komponen rakitan</h2><button class="outline" id="import"><?= checkerIcon('cart') ?>Impor dari keranjang</button></header>
   <div id="parts"><?php foreach ($categories as $id=>$name): ?><section class="part" data-category="<?= $id ?>">
    <h3><button type="button" class="toggle" id="toggle-<?= $id ?>" aria-controls="content-<?= $id ?>" aria-expanded="false"><span class="part-icon"><?= checkerIcon($id) ?></span><span class="part-name"><?= $name ?><small class="selected-name"></small></span><span class="toggle-action"></span><?= checkerIcon('chevron') ?></button></h3>
    <div class="part-reveal" inert><div class="part-clip"><div class="part-body" id="content-<?= $id ?>" aria-labelledby="toggle-<?= $id ?>"></div></div></div>
   </section><?php endforeach; ?></div>
   <footer class="cost"><div><span>Estimasi biaya rakitan</span><strong id="total">Rp0</strong><small id="price-note" hidden></small></div><button class="primary" id="analyse">Analisis rakitan <?= checkerIcon('arrow') ?></button></footer>
   <section id="report" class="report" tabindex="-1" aria-live="polite" hidden></section>
   <div class="cart-summary" hidden><a class="outline" id="return-cart" href="<?= htmlspecialchars(checkerCartUrl(), ENT_QUOTES, 'UTF-8') ?>">Kembali ke Keranjang</a> <button class="text-action" data-action="refresh-cart">Muat ulang keranjang</button></div>
   <div id="unresolved" class="report" hidden></div>
  </section>
 </div>
 <p id="notice" role="status"></p><noscript>Aktifkan JavaScript untuk memilih komponen.</noscript>
 <dialog id="picker" aria-labelledby="picker-title"><div class="dialog-head"><h2 id="picker-title"></h2><button class="icon-action" aria-label="Tutup" data-action="close"><?= checkerIcon('close') ?></button></div><div id="dialog-body"></div></dialog>
 <template id="discard-template"><dialog class="discard-dialog" aria-labelledby="discard-title"><h2 id="discard-title">Tutup tanpa menyimpan?</h2><p>Perubahan pada komponen ini belum disimpan.</p><form method="dialog" class="dialog-buttons"><button class="primary" value="edit" autofocus>Lanjut edit</button><button class="outline" value="discard">Tutup tanpa simpan</button></form></dialog></template>
</main>
<?php require dirname(__DIR__).'/components/footer.php'; ?>
<script id="catalog-data" type="application/json"><?= json_encode($catalog, JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?></script>
<script id="category-routes" type="application/json"><?= json_encode(['gpu'=>'search.php?kategori=1','cpu'=>'search.php?kategori=2','ram'=>'search.php?kategori=3'], JSON_HEX_TAG|JSON_THROW_ON_ERROR) ?></script>
<script id="manual-data" type="application/json"><?= json_encode(['fields'=>manualFields(),'references'=>array_map('referenceInputs',$catalog['hardware'])],JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?></script>
<script defer src="pc-checker/assets/owned.js"></script>
<script defer src="pc-checker/assets/specs.js"></script>
<script defer src="pc-checker/assets/analysis.js"></script>
<script defer src="pc-checker/assets/checker.js?v=<?= hash_file('sha256', __DIR__.'/assets/checker.js') ?>"></script></body></html>