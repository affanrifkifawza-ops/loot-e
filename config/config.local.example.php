<?php
/**
 * Template konfigurasi lokal / produksi Loot-E.
 * Salin berkas ini menjadi `config/config.local.php` (otomatis diabaikan oleh Git)
 * saat men-deploy ke server produksi atau bila kredensial MySQL lokal berbeda.
 */
return [
    'app_env' => 'production', // 'development' atau 'production'
    'db_host' => '127.0.0.1',
    'db_port' => 3306,
    'db_name' => 'db_loote',
    'db_user' => 'root',
    'db_pass' => '',
];
