<?php
// Konfigurasi Three-Way Matching UI
return [
    // Koneksi database ERP lokal.
    'db_host'    => '127.0.0.1',
    'db_name'    => 'erp_threeway',
    'db_user'    => 'root',
    'db_password'=> '',

    // 'demo' = pakai sample.json (untuk uji tampilan tanpa agent)
    // 'flow' = kirim dokumen ke Power Automate (HTTP trigger) yang memanggil agent Copilot Studio
    'mode'       => 'demo',

    // URL "HTTP POST URL" dari trigger "When an HTTP request is received" di Power Automate
    'flow_url'   => '',

    // URL trigger upload Power Automate (hanya dipakai oleh PHP di server).
    'upload_flow_url' => 'https://7c2b038b0e96e31c9439ce28862d99.85.environment.api.powerplatform.com:443/powerautomate/automations/direct/cu/12/workflows/db84f33748ed4d2bb6be68d8f256d4e2/triggers/manual/paths/invoke?api-version=1&sp=%2Ftriggers%2Fmanual%2Frun&sv=1.0&sig=XhUQrHqAZrHiTlzIjItgDzM0ef2onZ3Df8NwUX-mBKU',

    // URL trigger validasi Power Automate (hanya dipakai oleh PHP di server).
    'validate_flow_url' => 'https://7c2b038b0e96e31c9439ce28862d99.85.environment.api.powerplatform.com:443/powerautomate/automations/direct/cu/07/workflows/559613c85bce4bc89345f7a8bd93c894/triggers/manual/paths/invoke?api-version=1&sp=%2Ftriggers%2Fmanual%2Frun&sv=1.0&sig=e56ZWofaUzUvikxlFtcAg2ptn_aJrm1JWW6Gl6Qek0M',

    // Endpoint untuk posting invoice ke ERP (Power Automate / API D365). Kosongkan = simulasi.
    'post_url'   => '',

    'max_mb'     => 10,
    'timeout'    => 180,
];
