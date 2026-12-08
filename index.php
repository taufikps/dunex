<?php
$env = static function ($name, $default = '') {
    $value = getenv($name);
    return $value === false ? $default : $value;
};

$cfg = [
    'db_host' => $env('DB_HOST', '127.0.0.1'),
    'db_port' => (int)$env('DB_PORT', '3306'),
    'db_name' => $env('DB_NAME', 'erp_threeway'),
    'db_user' => $env('DB_USER', 'root'),
    'db_password' => $env('DB_PASSWORD'),
    'db_ssl_ca' => $env('DB_SSL_CA'),
    'mode' => $env('APP_MODE', 'demo'),
    'flow_url' => $env('FLOW_URL'),
    'upload_flow_url' => $env('UPLOAD_FLOW_URL'),
    'validate_flow_url' => $env('VALIDATE_FLOW_URL'),
    'post_url' => $env('POST_URL'),
    'azure_storage_account' => $env('AZURE_STORAGE_ACCOUNT', 'pocdunnex'),
    'azure_storage_container' => $env('AZURE_STORAGE_CONTAINER', 'uploads'),
    'azure_storage_account_key' => $env('AZURE_STORAGE_ACCOUNT_KEY'),
    'max_mb' => (int)$env('MAX_MB', '10'),
    'timeout' => (int)$env('HTTP_TIMEOUT', '180'),
];

session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);
session_start();

function out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Ambil {"Rows":[...]} dari respons agent, meski dibungkus teks / code fence / string JSON
function extract_rows($raw) {
    if (is_array($raw)) {
        if (isset($raw['Rows'])) return $raw['Rows'];
        foreach (['body', 'result', 'response', 'output'] as $k) {
            if (isset($raw[$k])) { $r = extract_rows($raw[$k]); if ($r) return $r; }
        }
        return null;
    }
    if (!is_string($raw)) return null;
    $a = strpos($raw, '{'); $b = strrpos($raw, '}');
    if ($a === false || $b === false) return null;
    $d = json_decode(substr($raw, $a, $b - $a + 1), true);
    return $d ? extract_rows($d) : null;
}

function post_json($url, $payload, $timeout) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$res, $err, $http];
}

function put_azure_blob($account, $container, $blobName, $content, $contentType, $accountKey, $timeout) {
    $decodedKey = base64_decode($accountKey, true);
    if ($decodedKey === false) return [false, 'Azure Storage account key is not valid base64.', 0];

    $contentLength = strlen($content);
    $date = gmdate('D, d M Y H:i:s') . ' GMT';
    $headersToSign = [
        'x-ms-blob-type' => 'BlockBlob',
        'x-ms-date' => $date,
        'x-ms-version' => '2023-11-03',
    ];
    ksort($headersToSign, SORT_STRING);
    $canonicalizedHeaders = '';
    foreach ($headersToSign as $name => $value) {
        $canonicalizedHeaders .= strtolower($name) . ':' . trim($value) . "\n";
    }

    $canonicalizedResource = '/' . $account . '/' . $container . '/' . $blobName;
    $stringToSign = implode("\n", [
        'PUT',
        '',
        '',
        $contentLength === 0 ? '' : (string)$contentLength,
        '',
        $contentType,
        '',
        '',
        '',
        '',
        '',
        '',
        $canonicalizedHeaders . $canonicalizedResource,
    ]);
    $signature = base64_encode(hash_hmac('sha256', $stringToSign, $decodedKey, true));
    $url = 'https://' . $account . '.blob.core.windows.net/' . rawurlencode($container) . '/' . rawurlencode($blobName);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => [
            'Authorization: SharedKey ' . $account . ':' . $signature,
            'Content-Type: ' . $contentType,
            'Content-Length: ' . $contentLength,
            'x-ms-blob-type: BlockBlob',
            'x-ms-date: ' . $date,
            'x-ms-version: 2023-11-03',
        ],
        CURLOPT_POSTFIELDS => $content,
    ]);
    $response = curl_exec($ch);
    $error = curl_error($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [$response, $error, $http];
}

function upload_files_to_azure($files) {
    global $cfg;

    if (!$cfg['azure_storage_account_key']) {
        return ['error' => 'Azure Blob Storage belum dikonfigurasi. Atur AZURE_STORAGE_ACCOUNT_KEY pada environment.', 'status' => 500];
    }

    $extensions = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    $uploads = [];
    foreach ($files['name'] as $i => $name) {
        if ($files['error'][$i] !== UPLOAD_ERR_OK) {
            return ['error' => upload_error_message($files['error'][$i], $name), 'status' => 400];
        }
        if ($files['size'][$i] > $cfg['max_mb'] * 1048576) {
            return ['error' => "$name melebihi {$cfg['max_mb']} MB.", 'status' => 400];
        }
        $mime = mime_content_type($files['tmp_name'][$i]);
        if (!isset($extensions[$mime])) {
            return ['error' => "Format $name tidak didukung. Gunakan PDF, JPG, atau PNG.", 'status' => 400];
        }
        $uploads[] = [
            'tmp_name' => $files['tmp_name'][$i],
            'name' => basename($name),
            'extension' => $extensions[$mime],
            'content_type' => $mime,
        ];
    }

    $storedFiles = [];
    foreach ($uploads as $upload) {
        $content = file_get_contents($upload['tmp_name']);
        if ($content === false) {
            return ['error' => "Gagal membaca {$upload['name']}.", 'status' => 400, 'files' => $storedFiles];
        }
        $storedName = bin2hex(random_bytes(16)) . '.' . $upload['extension'];
        [$blobResponse, $blobError, $blobHttp] = put_azure_blob(
            $cfg['azure_storage_account'],
            $cfg['azure_storage_container'],
            $storedName,
            $content,
            $upload['content_type'],
            $cfg['azure_storage_account_key'],
            $cfg['timeout']
        );
        if ($blobError || $blobHttp < 200 || $blobHttp >= 300) {
            error_log('Azure Blob upload failed: ' . ($blobError ?: "HTTP $blobHttp; " . (string)$blobResponse));
            return [
                'error' => "Gagal mengunggah {$upload['name']} ke Azure Blob Storage." . ($blobError ? ' Periksa koneksi server.' : " (HTTP $blobHttp)."),
                'status' => 502,
                'httpStatus' => $blobHttp,
                'files' => $storedFiles,
            ];
        }

        $storedFiles[] = ['name' => $upload['name'], 'storedAs' => $storedName];
    }

    return ['files' => $storedFiles];
}

function upload_error_message($code, $name) {
    $name = basename((string)$name);
    $messages = [
        UPLOAD_ERR_INI_SIZE => "Ukuran $name melebihi batas upload_max_filesize PHP.",
        UPLOAD_ERR_FORM_SIZE => "Ukuran $name melebihi batas formulir.",
        UPLOAD_ERR_PARTIAL => "Upload $name diterima sebagian. Coba unggah kembali.",
        UPLOAD_ERR_NO_FILE => "File $name tidak diterima oleh server.",
        UPLOAD_ERR_NO_TMP_DIR => "Folder sementara PHP untuk upload $name tidak tersedia.",
        UPLOAD_ERR_CANT_WRITE => "PHP tidak dapat menulis file sementara untuk $name.",
        UPLOAD_ERR_EXTENSION => "Ekstensi PHP menghentikan upload $name.",
    ];
    return $messages[$code] ?? "Gagal membaca $name. Kode upload PHP: $code.";
}

function db() {
    static $pdo = null;
    global $cfg;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . $cfg['db_host'] . ';port=' . $cfg['db_port'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4';
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if ($cfg['db_ssl_ca'] !== '') {
            $options[PDO::MYSQL_ATTR_SSL_CA] = $cfg['db_ssl_ca'];
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
        $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_password'], $options);
    }
    return $pdo;
}

function ensure_flow_settings_schema() {
    db()->exec("CREATE TABLE IF NOT EXISTS app_settings (
        setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
        setting_value TEXT NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function load_flow_url_settings() {
    global $cfg;
    $keys = ['upload_flow_url', 'validate_flow_url'];
    $stmt = db()->prepare('SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN (?, ?)');
    $stmt->execute($keys);
    $stored = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $status = [];

    foreach ($keys as $key) {
        $environmentValue = trim((string)$cfg[$key]);
        $databaseValue = trim((string)($stored[$key] ?? ''));
        if ($environmentValue !== '') {
            $cfg[$key] = $environmentValue;
            $source = 'environment';
        } elseif ($databaseValue !== '') {
            $cfg[$key] = $databaseValue;
            $source = 'database';
        } else {
            $cfg[$key] = '';
            $source = 'environment';
        }
        $status[$key] = [
            'configured' => !empty($cfg[$key]),
            'source' => $source,
        ];
    }

    return $status;
}

function is_valid_flow_url($url) {
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https') return false;
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return false;
    if (isset($parts['port']) && $parts['port'] !== 443) return false;

    $host = strtolower($parts['host'] ?? '');
    $allowedHost = preg_match('/(^|\.)environment\.api\.powerplatform\.com$/', $host)
        || preg_match('/(^|\.)logic\.azure\.com$/', $host);
    $path = $parts['path'] ?? '';

    return $allowedHost
        && strpos($path, '/workflows/') !== false
        && strpos($path, '/triggers/') !== false
        && strpos($path, '/paths/invoke') !== false;
}

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function current_user() {
    return $_SESSION['user'] ?? null;
}

function csrf_token() {
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function verify_csrf() {
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!is_string($provided) || !hash_equals(csrf_token(), $provided)) {
        if (isset($_GET['action'])) out(['error' => 'Sesi formulir tidak valid. Muat ulang halaman dan coba kembali.'], 403);
        http_response_code(403);
        exit('Sesi formulir tidak valid. Muat ulang halaman dan coba kembali.');
    }
}

function ensure_auth_schema() {
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_users (
        my_row_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(32) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        role VARCHAR(16) NOT NULL DEFAULT 'user',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    foreach (['invoices', 'purchase_orders'] as $table) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $check->execute([$table, 'user_id']);
        if ((int)$check->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN user_id BIGINT UNSIGNED NULL, ADD INDEX idx_{$table}_user_id (user_id)");
        }
    }
}

function auth_page($title, $body) {
    ?><!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> · Dunnex</title>
<style>
:root{font:15px/1.5 "Segoe UI",Arial,sans-serif;color:#242424;background:#f5f5f5}*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}.card{width:min(100%,420px);padding:30px;background:#fff;border:1px solid #e1dfdd;border-radius:8px;box-shadow:0 4px 18px #0000000d}.brand{margin:0 0 8px;color:#742774;font-size:1.35rem}.card h1{margin:0 0 6px;font-size:1.4rem}.hint{margin:0 0 22px;color:#616161}.field{display:grid;gap:6px;margin:16px 0;font-weight:600}input{width:100%;padding:11px 12px;border:1px solid #8a8886;border-radius:4px;font:inherit}input:focus-visible,button:focus-visible{outline:3px solid #c586c0;outline-offset:2px}.btn{width:100%;padding:11px;border:0;border-radius:4px;background:#742774;color:#fff;font:inherit;font-weight:600;cursor:pointer}.error{margin:14px 0;padding:11px;background:#fde7e9;color:#a4262c;border-radius:4px}.foot{margin:18px 0 0;color:#616161;font-size:.88rem}
</style></head><body><main class="card"><p class="brand">Dunnex</p><h1><?= h($title) ?></h1><?= $body ?></main></body></html><?php
    exit;
}

try {
    ensure_auth_schema();
    ensure_flow_settings_schema();
    $flowUrlStatus = load_flow_url_settings();
} catch (PDOException $e) {
    error_log('Preparing application database failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Database tidak dapat disiapkan. Periksa pengaturan database pada App Service.');
}

$userCount = (int)db()->query('SELECT COUNT(*) FROM app_users')->fetchColumn();
$page = $_GET['page'] ?? 'home';
$action = $_GET['action'] ?? '';

if ($userCount === 0 || $page === 'setup') {
    if ($userCount > 0) {
        header('Location: ?page=login');
        exit;
    }
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
        $password = $_POST['password'] ?? '';
        if (!preg_match('/^[a-zA-Z0-9._-]{3,32}$/', $username)) {
            $error = 'Username harus 3–32 karakter dan hanya boleh berisi huruf, angka, titik, garis bawah, atau tanda hubung.';
        } elseif (!is_string($password) || strlen($password) < 12) {
            $error = 'Kata sandi admin minimal 12 karakter.';
        } else {
            $pdo = db();
            try {
                if ((int)$pdo->query('SELECT COUNT(*) FROM app_users')->fetchColumn() !== 0) {
                    header('Location: ?page=login');
                    exit;
                }
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("INSERT INTO app_users (username, password_hash, role) VALUES (?, ?, 'admin')");
                $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
                $userId = (int)$pdo->lastInsertId();
                if ($userId < 1) throw new PDOException('Admin row did not receive a my_row_id.');
                foreach (['invoices', 'purchase_orders'] as $table) {
                    $stmt = $pdo->prepare("UPDATE `$table` SET user_id = ? WHERE user_id IS NULL");
                    $stmt->execute([$userId]);
                }
                $pdo->commit();
                session_regenerate_id(true);
                $_SESSION['user'] = ['id' => $userId, 'username' => $username, 'role' => 'admin'];
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                header('Location: ?page=home');
                exit;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Creating initial administrator failed: ' . $e->getMessage());
                $error = $e->getCode() === '23000' ? 'Username sudah digunakan.' : 'Admin gagal dibuat. Periksa koneksi database.';
            }
        }
    }
    $errorHtml = $error ? '<p class="error" role="alert">' . h($error) . '</p>' : '';
    auth_page('Buat Admin Pertama', '<p class="hint">Buat akun admin untuk mulai menggunakan aplikasi. Data lama akan menjadi milik admin pertama.</p>' . $errorHtml . '<form method="post"><input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '"><label class="field">Username<input name="username" minlength="3" maxlength="32" autocomplete="username" required></label><label class="field">Kata sandi admin<input type="password" name="password" minlength="12" autocomplete="new-password" required></label><button class="btn" type="submit">Buat admin</button></form>');
}

if ($page === 'login' || !current_user()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
        $password = $_POST['password'] ?? '';
        $stmt = db()->prepare('SELECT my_row_id AS id, username, password_hash, role FROM app_users WHERE username = ?');
        $stmt->execute([$username]);
        $account = $stmt->fetch();
        if ($account && is_string($password) && password_verify($password, $account['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int)$account['id'], 'username' => $account['username'], 'role' => $account['role']];
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            header('Location: ?page=home');
            exit;
        }
        $error = 'Username atau kata sandi salah.';
    }
    $errorHtml = !empty($error) ? '<p class="error" role="alert">' . h($error) . '</p>' : '';
    auth_page('Login', '<p class="hint">Silakan masuk untuk membuka aplikasi.</p>' . $errorHtml . '<form method="post"><input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '"><label class="field">Username<input name="username" autocomplete="username" required autofocus></label><label class="field">Kata sandi<input type="password" name="password" autocomplete="current-password" required></label><button class="btn" type="submit">Login</button></form>');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') verify_csrf();
$user = current_user();
if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION = [];
    session_destroy();
    header('Location: ?page=login');
    exit;
}
if ($action !== '' && !in_array($action, ['create_po', 'update_po', 'delete_po', 'create_invoice', 'delete_invoice', 'select_pos', 'upload', 'validate', 'post', 'admin_add_user', 'save_flow_urls'], true)) {
    out(['error' => 'Aksi tidak dikenali.'], 404);
}
if ($action === 'save_flow_urls' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit('Akses admin diperlukan.');
    }
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $isLoopback = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (!$isHttps && !$isLoopback) {
        http_response_code(400);
        exit('Gunakan HTTPS untuk menyimpan URL Flow.');
    }

    $flowUrlError = '';
    $updates = [];
    foreach (['upload_flow_url', 'validate_flow_url'] as $key) {
        $value = $_POST[$key] ?? '';
        if (!is_string($value)) {
            $flowUrlError = 'URL yang dikirim tidak valid.';
            break;
        }
        $value = trim($value);
        $clear = ($_POST['clear_' . $key] ?? '') === '1';

        if ($value === '') {
            if ($clear) $updates[$key] = '';
            continue;
        }
        if (strlen($value) > 4096 || !is_valid_flow_url($value)) {
            $flowUrlError = 'Masukkan URL HTTPS endpoint Power Automate yang valid.';
            break;
        }
        $updates[$key] = $value;
    }

    if ($flowUrlError === '') {
        if (!$updates) {
            header('Location: ?page=urlflow&unchanged=1');
            exit;
        }
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?');
            foreach ($updates as $key => $value) $stmt->execute([$key, $value, $value]);
            $pdo->commit();
            header('Location: ?page=urlflow&saved=1');
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Saving Power Automate URLs failed: ' . $e->getMessage());
            $flowUrlError = 'URL gagal disimpan. Periksa koneksi database.';
        }
    }
}
if ($action === 'admin_add_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($user['role'] !== 'admin') out(['error' => 'Akses admin diperlukan.'], 403);
    $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
    $password = $_POST['password'] ?? '';
    if (!preg_match('/^[a-zA-Z0-9._-]{3,32}$/', $username)) out(['error' => 'Username harus 3–32 karakter dan hanya berisi huruf, angka, titik, garis bawah, atau tanda hubung.'], 400);
    if (!is_string($password) || strlen($password) < 12) out(['error' => 'Kata sandi minimal 12 karakter.'], 400);
    try {
        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO app_users (username, password_hash, role) VALUES (?, ?, 'user')");
        $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
        $userId = (int)$pdo->lastInsertId();
        if ($userId < 1) throw new PDOException('User row did not receive a my_row_id.');
        $pdo->commit();
        header('Location: ?page=admin&created=1');
        exit;
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23000') out(['error' => 'Username sudah digunakan.'], 409);
        error_log('Creating user failed: ' . $e->getMessage());
        out(['error' => 'User gagal dibuat. Periksa koneksi database.'], 500);
    }
}
$ownerId = (int)$user['id'];

if ($action === 'create_po' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $number = isset($body['po_number']) && is_string($body['po_number']) ? trim($body['po_number']) : '';
    $status = $body['status'] ?? 'BILLABLE';
    $numberLength = preg_match_all('/./us', $number, $matches);
    if ($number === '' || $numberLength === false || $numberLength > 50) {
        out(['error' => 'Nomor PO wajib diisi dan maksimal 50 karakter.'], 400);
    }
    if (!in_array($status, ['BILLABLE', 'PAID'], true)) {
        out(['error' => 'Status PO tidak valid.'], 400);
    }
    try {
        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO purchase_orders (po_number, status, paid_at, user_id) VALUES (?, ?, CASE WHEN ? = 'PAID' THEN NOW() ELSE NULL END, ?)");
        $stmt->execute([$number, $status, $status, $ownerId]);
        $poId = (int)$pdo->lastInsertId();
        if ($poId < 1) throw new PDOException('Purchase order row did not receive a my_row_id.');
        $pdo->commit();
        out(['ok' => true]);
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23000') out(['error' => 'Nomor PO sudah digunakan.'], 409);
        error_log('Create purchase order failed: ' . $e->getMessage());
        out(['error' => 'PO gagal dibuat. Periksa koneksi database.'], 500);
    }
}

if ($action === 'update_po' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $poId = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT);
    $number = isset($body['po_number']) && is_string($body['po_number']) ? trim($body['po_number']) : '';
    $status = $body['status'] ?? '';
    $numberLength = preg_match_all('/./us', $number, $matches);
    if (!$poId || $poId < 1) out(['error' => 'PO tidak valid.'], 400);
    if ($number === '' || $numberLength === false || $numberLength > 50) {
        out(['error' => 'Nomor PO wajib diisi dan maksimal 50 karakter.'], 400);
    }
    if (!in_array($status, ['BILLABLE', 'PAID'], true)) {
        out(['error' => 'Status PO tidak valid.'], 400);
    }

    try {
        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT my_row_id FROM purchase_orders WHERE my_row_id = ? AND user_id = ? FOR UPDATE');
        $stmt->execute([$poId, $ownerId]);
        if (!$stmt->fetch()) {
            $pdo->rollBack();
            out(['error' => 'PO tidak ditemukan.'], 404);
        }
        if ($status === 'BILLABLE') {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice_pos ip JOIN invoices i ON i.my_row_id = ip.invoice_id JOIN purchase_orders p ON p.my_row_id = ip.po_id WHERE p.my_row_id = ? AND i.status = 'PAID'");
            $stmt->execute([$poId]);
            if ((int)$stmt->fetchColumn() > 0) {
                $pdo->rollBack();
                out(['error' => 'PO yang sudah terhubung ke invoice PAID tidak dapat diubah menjadi BILLABLE.'], 409);
            }
        }
        $stmt = $pdo->prepare("UPDATE purchase_orders SET po_number = ?, status = ?, paid_at = CASE WHEN ? = 'PAID' THEN COALESCE(paid_at, NOW()) ELSE NULL END WHERE my_row_id = ? AND user_id = ?");
        $stmt->execute([$number, $status, $status, $poId, $ownerId]);
        $pdo->commit();
        out(['ok' => true]);
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23000') out(['error' => 'Nomor PO sudah digunakan.'], 409);
        error_log('Update purchase order failed: ' . $e->getMessage());
        out(['error' => 'PO gagal diperbarui. Periksa koneksi database.'], 500);
    }
}

if ($action === 'delete_po' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $poId = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$poId || $poId < 1) out(['error' => 'PO tidak valid.'], 400);

    try {
        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT my_row_id FROM purchase_orders WHERE my_row_id = ? AND user_id = ? FOR UPDATE');
        $stmt->execute([$poId, $ownerId]);
        if (!$stmt->fetch()) {
            $pdo->rollBack();
            out(['error' => 'PO tidak ditemukan.'], 404);
        }
        $stmt = $pdo->prepare('SELECT EXISTS(SELECT 1 FROM invoice_pos ip JOIN purchase_orders p ON p.my_row_id = ip.po_id WHERE p.my_row_id = ?) OR EXISTS(SELECT 1 FROM matching_results mr JOIN purchase_orders p ON p.my_row_id = mr.po_id WHERE p.my_row_id = ?)');
        $stmt->execute([$poId, $poId]);
        if ((int)$stmt->fetchColumn() === 1) {
            $pdo->rollBack();
            out(['error' => 'PO tidak dapat dihapus karena sudah terhubung ke invoice.'], 409);
        }
        $stmt = $pdo->prepare('DELETE FROM purchase_orders WHERE my_row_id = ? AND user_id = ?');
        $stmt->execute([$poId, $ownerId]);
        $pdo->commit();
        out(['ok' => true]);
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('Delete purchase order failed: ' . $e->getMessage());
        out(['error' => 'PO gagal dihapus. Periksa koneksi database.'], 500);
    }
}

if ($action === 'create_invoice' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $number = trim($_POST['inv_number'] ?? '');
    $numberLength = preg_match_all('/./us', $number, $matches);
    if ($number === '' || $numberLength === false || $numberLength > 30) {
        out(['error' => 'Nomor invoice wajib diisi dan maksimal 30 karakter.'], 400);
    }
    $selected = $_POST['po_ids'] ?? null;
    if (!is_array($selected) || !$selected) {
        out(['error' => 'Pilih setidaknya satu Purchase Order.'], 400);
    }
    $poIds = [];
    foreach ($selected as $id) {
        $id = filter_var($id, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) out(['error' => 'Pilihan Purchase Order tidak valid.'], 400);
        $poIds[] = (int)$id;
    }
    $poIds = array_values(array_unique($poIds));

    try {
        $pdo = db();
        $pdo->beginTransaction();
        $placeholders = implode(',', array_fill(0, count($poIds), '?'));
        $stmt = $pdo->prepare("SELECT my_row_id AS id, status FROM purchase_orders WHERE my_row_id IN ($placeholders) AND user_id = ? FOR UPDATE");
        $stmt->execute(array_merge($poIds, [$ownerId]));
        $pos = $stmt->fetchAll();
        if (count($pos) !== count($poIds)) {
            $pdo->rollBack();
            out(['error' => 'Satu atau beberapa Purchase Order tidak ditemukan.'], 404);
        }
        foreach ($pos as $po) {
            if ($po['status'] !== 'BILLABLE') {
                $pdo->rollBack();
                out(['error' => 'Hanya Purchase Order berstatus BILLABLE yang dapat dipilih.'], 409);
            }
        }

        $stmt = $pdo->prepare("INSERT INTO invoices (inv_number, status, user_id) VALUES (?, 'DRAFT', ?)");
        $stmt->execute([$number, $ownerId]);
        $invoiceId = (int)$pdo->lastInsertId();
        if ($invoiceId < 1) throw new PDOException('Invoice row did not receive a my_row_id.');
        $stmt = $pdo->prepare("INSERT INTO invoice_pos (invoice_id, po_id, match_status) VALUES (?, ?, 'PENDING')");
        foreach ($poIds as $poId) {
            $stmt->execute([$invoiceId, $poId]);
            if ((int)$pdo->lastInsertId() < 1) throw new PDOException('Invoice-PO link did not receive a my_row_id.');
        }
        $pdo->commit();
        out(['ok' => true, 'invoiceId' => $invoiceId]);
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23000') out(['error' => 'Nomor invoice sudah digunakan.'], 409);
        error_log('Create invoice failed: ' . $e->getMessage());
        out(['error' => 'Invoice gagal dibuat. Periksa koneksi database.'], 500);
    }
}

if ($action === 'delete_invoice' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $invoiceId = filter_var($body['invoiceId'] ?? null, FILTER_VALIDATE_INT);
    if (!$invoiceId || $invoiceId < 1) out(['error' => 'Invoice tidak valid.'], 400);

    try {
        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT my_row_id AS id, status FROM invoices WHERE my_row_id = ? AND user_id = ? FOR UPDATE');
        $stmt->execute([$invoiceId, $ownerId]);
        $invoice = $stmt->fetch();
        if (!$invoice) {
            $pdo->rollBack();
            out(['error' => 'Invoice tidak ditemukan.'], 404);
        }
        if ($invoice['status'] === 'PAID') {
            $stmt = $pdo->prepare('SELECT p.my_row_id FROM purchase_orders p JOIN invoice_pos ip ON ip.po_id = p.my_row_id WHERE ip.invoice_id = ? ORDER BY p.my_row_id FOR UPDATE');
            $stmt->execute([$invoiceId]);
            $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt = $pdo->prepare("UPDATE purchase_orders p JOIN invoice_pos ip ON ip.po_id = p.my_row_id SET p.status = 'BILLABLE', p.paid_at = NULL WHERE ip.invoice_id = ? AND p.status = 'PAID' AND NOT EXISTS (SELECT 1 FROM invoice_pos other_ip JOIN invoices other_i ON other_i.my_row_id = other_ip.invoice_id WHERE other_ip.po_id = p.my_row_id AND other_i.my_row_id <> ? AND other_i.status = 'PAID')");
            $stmt->execute([$invoiceId, $invoiceId]);
        }

        $stmt = $pdo->prepare('DELETE FROM invoices WHERE my_row_id = ? AND user_id = ?');
        $stmt->execute([$invoiceId, $ownerId]);
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            out(['error' => 'Invoice gagal dihapus. Silakan muat ulang halaman.'], 409);
        }
        $pdo->commit();
        out(['ok' => true]);
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('Delete invoice failed: ' . $e->getMessage());
        out(['error' => 'Invoice gagal dihapus. Periksa koneksi database.'], 500);
    }
}

if ($action === 'select_pos' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $invoiceId = filter_var($body['invoiceId'] ?? null, FILTER_VALIDATE_INT);
    $selected = $body['poIds'] ?? null;
    if (!$invoiceId || !is_array($selected) || !$selected) {
        out(['error' => 'Pilih setidaknya satu Purchase Order.'], 400);
    }
    $poIds = [];
    foreach ($selected as $id) {
        $id = filter_var($id, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) out(['error' => 'Pilihan Purchase Order tidak valid.'], 400);
        $poIds[] = (int)$id;
    }
    $poIds = array_values(array_unique($poIds));

    try {
        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT my_row_id AS id, status FROM invoices WHERE my_row_id = ? AND user_id = ? FOR UPDATE');
        $stmt->execute([$invoiceId, $ownerId]);
        $invoice = $stmt->fetch();
        if (!$invoice || $invoice['status'] === 'PAID') {
            $pdo->rollBack();
            out(['error' => 'Invoice tidak ditemukan atau sudah dibayar.'], 404);
        }

        $placeholders = implode(',', array_fill(0, count($poIds), '?'));
        $stmt = $pdo->prepare("SELECT my_row_id AS id, status FROM purchase_orders WHERE my_row_id IN ($placeholders) AND user_id = ? FOR UPDATE");
        $stmt->execute(array_merge($poIds, [$ownerId]));
        $pos = $stmt->fetchAll();
        if (count($pos) !== count($poIds)) {
            $pdo->rollBack();
            out(['error' => 'Satu atau beberapa Purchase Order tidak ditemukan.'], 404);
        }
        foreach ($pos as $po) {
            if ($po['status'] !== 'BILLABLE') {
                $pdo->rollBack();
                out(['error' => 'Hanya Purchase Order berstatus BILLABLE yang dapat dipilih.'], 409);
            }
        }

        $stmt = $pdo->prepare('DELETE FROM invoice_pos WHERE invoice_id = ?');
        $stmt->execute([$invoiceId]);
        $stmt = $pdo->prepare("INSERT INTO invoice_pos (invoice_id, po_id, match_status) VALUES (?, ?, 'PENDING')");
        foreach ($poIds as $poId) {
            $stmt->execute([$invoiceId, $poId]);
            if ((int)$pdo->lastInsertId() < 1) throw new PDOException('Invoice-PO link did not receive a my_row_id.');
        }
        $pdo->commit();
        out(['ok' => true]);
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('Selecting invoice purchase orders failed: ' . $e->getMessage());
        out(['error' => 'Pilihan Purchase Order gagal disimpan. Periksa koneksi database.'], 500);
    }
}

if ($action === 'upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $files = $_FILES['files'] ?? null;
    if (!$files || empty($files['name'][0])) out(['error' => 'Belum ada dokumen yang dilampirkan.'], 400);
    if (!$cfg['upload_flow_url']) out(['error' => 'URL upload Power Automate belum diatur pada environment variable UPLOAD_FLOW_URL atau database.'], 500);
    $uploadResult = upload_files_to_azure($files);
    if (isset($uploadResult['error'])) {
        out([
            'error' => $uploadResult['error'],
            'httpStatus' => $uploadResult['httpStatus'] ?? null,
            'uploadedFiles' => $uploadResult['files'] ?? [],
        ], $uploadResult['status']);
    }
    $storedFiles = $uploadResult['files'];

    [$res, $err, $http] = post_json($cfg['upload_flow_url'], ['message' => 'Analisa File'], $cfg['timeout']);
    $remoteResponse = $res;
    if (is_string($res)) {
        $decoded = json_decode($res, true);
        if (json_last_error() === JSON_ERROR_NONE) $remoteResponse = $decoded;
    }
    if ($err || $http >= 400) {
        out([
            'error' => 'Dokumen sudah diunggah ke Azure Blob Storage, tetapi gagal dikirim ke Power Automate (' . ($err ?: "HTTP $http") . ').',
            'httpStatus' => $http,
            'response' => $remoteResponse,
            'uploadedFiles' => $storedFiles,
        ], 502);
    }
    out([
        'ok' => true,
        'httpStatus' => $http,
        'response' => [
            'message' => 'Dokumen berhasil diunggah ke Azure Blob Storage.',
            'files' => $storedFiles,
            'powerAutomate' => $remoteResponse,
        ],
    ]);
}

if ($action === 'validate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $files = $_FILES['files'] ?? null;
    if (!$files || empty($files['name'][0])) out(['error' => 'Belum ada dokumen yang dilampirkan.'], 400);
    if (!$cfg['validate_flow_url']) out(['error' => 'URL validasi Power Automate belum diatur pada environment variable VALIDATE_FLOW_URL atau database.'], 500);
    $uploadResult = upload_files_to_azure($files);
    if (isset($uploadResult['error'])) {
        out([
            'error' => $uploadResult['error'],
            'httpStatus' => $uploadResult['httpStatus'] ?? null,
            'uploadedFiles' => $uploadResult['files'] ?? [],
        ], $uploadResult['status']);
    }

    $payload = ['message' => 'Analisa File'];
    [$res, $err, $http] = post_json($cfg['validate_flow_url'], $payload, $cfg['timeout']);
    $remoteResponse = $res;
    if (is_string($res)) {
        $decoded = json_decode($res, true);
        if (json_last_error() === JSON_ERROR_NONE) $remoteResponse = $decoded;
    }
    if ($err || $http >= 400) {
        out([
            'error' => 'Validasi dokumen gagal (' . ($err ?: "HTTP $http") . ').',
            'httpStatus' => $http,
            'response' => $remoteResponse,
            'uploadedFiles' => $uploadResult['files'],
        ], 502);
    }
    out(['ok' => true, 'httpStatus' => $http, 'response' => $remoteResponse]);
}

if ($action === 'post' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $rows = $body['Rows'] ?? [];
    $invoiceId = filter_var($body['invoiceId'] ?? null, FILTER_VALIDATE_INT);
    if (!is_array($rows) || !$rows) out(['error' => 'Tidak ada data untuk diposting.'], 400);
    foreach ($rows as $row) {
        if (!is_array($row) || empty($row['IsMatch'])) out(['error' => 'Masih ada baris yang tidak cocok.'], 422);
        if (!in_array($row['Type'] ?? null, ['PO', 'PR', 'INV'], true) || !isset($row['Number'], $row['Description'])) {
            out(['error' => 'Format hasil validasi tidak lengkap.'], 422);
        }
        if (!is_scalar($row['Number']) || !is_scalar($row['Description'])) {
            out(['error' => 'Format hasil validasi tidak valid.'], 422);
        }
        $numberLength = preg_match_all('/./us', (string)$row['Number'], $unused);
        $descriptionLength = preg_match_all('/./us', (string)$row['Description'], $unused);
        if ($numberLength === false || $numberLength > 50 || $descriptionLength === false || $descriptionLength > 500) {
            out(['error' => 'Nomor atau deskripsi hasil validasi terlalu panjang.'], 422);
        }
        foreach (['Qty', 'Price'] as $key) {
            if (isset($row[$key]) && !is_numeric($row[$key])) out(['error' => 'Quantity atau harga hasil validasi tidak valid.'], 422);
        }
        if (isset($row['InfoLog']) && !is_scalar($row['InfoLog'])) {
            out(['error' => 'Infolog hasil validasi tidak valid.'], 422);
        }
    }
    if (!$invoiceId) out(['error' => 'Invoice tidak valid.'], 400);

    try {
        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT my_row_id AS id, status FROM invoices WHERE my_row_id = ? AND user_id = ? FOR UPDATE');
        $stmt->execute([$invoiceId, $ownerId]);
        $invoice = $stmt->fetch();
        if (!$invoice || $invoice['status'] === 'PAID') {
            $pdo->rollBack();
            out(['error' => 'Invoice tidak ditemukan atau sudah dibayar.'], 404);
        }

        $stmt = $pdo->prepare('SELECT p.my_row_id AS po_id, p.po_number, p.status FROM invoice_pos ip JOIN purchase_orders p ON p.my_row_id = ip.po_id WHERE ip.invoice_id = ? FOR UPDATE');
        $stmt->execute([$invoiceId]);
        $pos = $stmt->fetchAll();
        if (!$pos) {
            $pdo->rollBack();
            out(['error' => 'Tidak ada Purchase Order yang terhubung ke invoice ini.'], 409);
        }
        foreach ($pos as $po) {
            if ($po['status'] !== 'BILLABLE') {
                $pdo->rollBack();
                out(['error' => 'Satu atau beberapa Purchase Order sudah tidak berstatus BILLABLE.'], 409);
            }
        }

        if ($cfg['post_url']) {
            [$res, $err, $http] = post_json($cfg['post_url'], ['Rows' => $rows], $cfg['timeout']);
            if ($err || $http >= 400) {
                $pdo->rollBack();
                out(['error' => 'Gagal posting ke ERP (' . ($err ?: "HTTP $http") . ').'], 502);
            }
        } else {
            usleep(900000);
        }

        $poIds = array_column($pos, 'po_id');
        $poIdByNumber = [];
        foreach ($pos as $po) $poIdByNumber[strtolower($po['po_number'])] = (int)$po['po_id'];
        $defaultPoId = (int)$poIds[0];
        $stmt = $pdo->prepare('DELETE FROM matching_results WHERE invoice_id = ?');
        $stmt->execute([$invoiceId]);
        $stmt = $pdo->prepare('INSERT INTO matching_results (invoice_id, po_id, doc_type, doc_number, description, qty, price, is_match, info_log) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as $row) {
            $poNumber = $row['PoNumber'] ?? $row['PONumber'] ?? ($row['Type'] === 'PO' ? $row['Number'] : null);
            $poId = is_string($poNumber) ? ($poIdByNumber[strtolower($poNumber)] ?? $defaultPoId) : $defaultPoId;
            $qty = isset($row['Qty']) && is_numeric($row['Qty']) ? $row['Qty'] : null;
            $price = isset($row['Price']) && is_numeric($row['Price']) ? $row['Price'] : null;
            $infoLog = isset($row['InfoLog']) ? (string)$row['InfoLog'] : null;
            $stmt->execute([
                $invoiceId,
                $poId,
                $row['Type'],
                (string)$row['Number'],
                (string)$row['Description'],
                $qty,
                $price,
                (int)(bool)$row['IsMatch'],
                $infoLog,
            ]);
            $matchingResultId = (int)$pdo->lastInsertId();
            if ($matchingResultId < 1) throw new PDOException('Matching result row did not receive a my_row_id.');
        }

        $placeholders = implode(',', array_fill(0, count($poIds), '?'));
        $stmt = $pdo->prepare("UPDATE purchase_orders SET status = 'PAID', paid_at = NOW() WHERE my_row_id IN ($placeholders) AND status = 'BILLABLE'");
        $stmt->execute($poIds);
        if ($stmt->rowCount() !== count($poIds)) {
            $pdo->rollBack();
            out(['error' => 'Status Purchase Order berubah. Silakan muat ulang dan coba kembali.'], 409);
        }
        $stmt = $pdo->prepare("UPDATE invoice_pos SET match_status = 'PASSED', validated_at = NOW() WHERE invoice_id = ?");
        $stmt->execute([$invoiceId]);
        $stmt = $pdo->prepare("UPDATE invoices SET status = 'PAID', paid_at = NOW() WHERE my_row_id = ?");
        $stmt->execute([$invoiceId]);
        $pdo->commit();
        out(['ok' => true, 'message' => 'Invoice dan Purchase Order berhasil ditandai PAID.']);
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('Posting invoice failed: ' . $e->getMessage());
        out(['error' => 'Status invoice gagal diperbarui. Periksa koneksi database.'], 500);
    }
}

$page = $_GET['page'] ?? 'home';
if (in_array($page, ['admin', 'urlflow'], true) && $user['role'] !== 'admin') {
    http_response_code(403);
    exit('Akses admin diperlukan.');
}
if ($page === 'home' || $page === 'create' || $page === 'purchase_orders' || $page === 'admin' || $page === 'urlflow') {
    try {
        $pdo = db();
        if ($page === 'home') {
            $stmt = $pdo->prepare('SELECT i.my_row_id AS id, i.inv_number, i.status, i.created_at, i.paid_at, COUNT(ip.po_id) AS po_count FROM invoices i LEFT JOIN invoice_pos ip ON ip.invoice_id = i.my_row_id WHERE i.user_id = ? GROUP BY i.my_row_id ORDER BY i.created_at DESC, i.my_row_id DESC');
            $stmt->execute([$ownerId]);
            $invoices = $stmt->fetchAll();
        } elseif ($page === 'purchase_orders') {
            $stmt = $pdo->prepare("SELECT p.my_row_id AS id, p.po_number, p.status, p.paid_at, CASE WHEN EXISTS (SELECT 1 FROM invoice_pos ip WHERE ip.po_id = p.my_row_id) OR EXISTS (SELECT 1 FROM matching_results mr WHERE mr.po_id = p.my_row_id) THEN 1 ELSE 0 END AS is_linked FROM purchase_orders p WHERE p.user_id = ? ORDER BY p.po_number");
            $stmt->execute([$ownerId]);
            $purchaseOrders = $stmt->fetchAll();
        } elseif ($page === 'admin') {
            $users = $pdo->query('SELECT username, role, created_at FROM app_users ORDER BY created_at DESC, my_row_id DESC')->fetchAll();
        } elseif ($page === 'create') {
            $invoiceId = filter_var($_GET['invoice_id'] ?? null, FILTER_VALIDATE_INT);
            $invoice = null;
            $selectedPos = [];
            if ($invoiceId) {
                $stmt = $pdo->prepare('SELECT my_row_id AS id, inv_number, status FROM invoices WHERE my_row_id = ? AND user_id = ?');
                $stmt->execute([$invoiceId, $ownerId]);
                $invoice = $stmt->fetch();
                if (!$invoice || $invoice['status'] === 'PAID') {
                    header('Location: ?page=home');
                    exit;
                }
                $stmt = $pdo->prepare('SELECT po_id FROM invoice_pos WHERE invoice_id = ?');
                $stmt->execute([$invoiceId]);
                $selectedPos = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            }
            $stmt = $pdo->prepare("SELECT my_row_id AS id, po_number, status FROM purchase_orders WHERE status = 'BILLABLE' AND user_id = ? ORDER BY po_number");
            $stmt->execute([$ownerId]);
            $pos = $stmt->fetchAll();
        }
    } catch (PDOException $e) {
        error_log('Loading invoice workflow failed: ' . $e->getMessage());
        http_response_code(500);
        $dbError = 'Data tidak dapat dimuat. Periksa koneksi, schema database, dan environment variables App Service.';
    }
    ?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<script>async function fetchWithCsrf(url,options={}){options.headers={...(options.headers||{}),'X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content};return fetch(url,options);}</script>
<title><?= $page === 'home' ? 'Invoice' : ($page === 'purchase_orders' ? 'Purchase Order' : ($page === 'admin' ? 'Admin' : ($page === 'urlflow' ? 'URL Flow' : 'Create Invoice'))) ?> · Dunnex</title>
<style>
:root{--bg:#f5f5f5;--panel:#fff;--ink:#242424;--muted:#616161;--line:#e1dfdd;--brand:#742774;--brand-dark:#5c1e5c;--ok:#107c10;--bad:#a4262c}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.5 "Segoe UI",Arial,sans-serif}
[hidden]{display:none!important}
.appbar{height:48px;display:flex;align-items:center;gap:12px;padding:0 24px;background:var(--brand);color:#fff}.logo{font-size:1.15rem;font-weight:700}.appname{font-weight:600}.app-nav{margin-left:auto;display:flex;gap:8px}.app-nav form,.appbar form{margin:0}.app-nav button,.appbar button{font:inherit;cursor:pointer}.home-link{padding:5px 12px;border:1px solid rgb(255 255 255 / 70%);border-radius:4px;background:#fff;color:var(--brand);font-weight:600;text-decoration:none}.home-link:hover,.home-link.active{background:#f8f1f8}.workspace{max-width:1120px;margin:0 auto;padding:32px 24px 48px}
.heading{display:flex;justify-content:space-between;align-items:center;gap:20px;margin-bottom:20px}.heading h1{margin:0;font-size:1.55rem;font-weight:600}.heading p{margin:4px 0 0;color:var(--muted)}
.status.BILLABLE{background:#fff4ce;color:#8a6d00}
.edit-po,.delete-po{border:1px solid var(--line);border-radius:4px;padding:6px 10px;background:#fff;color:var(--brand);font:600 .82rem "Segoe UI",Arial,sans-serif;cursor:pointer}
.edit-po:hover{background:#f8f1f8}
.delete-po{border-color:#a4262c;background:#a4262c;color:#fff}
.delete-po:hover:not(:disabled){background:#7a1c20}
.delete-po:disabled{opacity:.5;cursor:not-allowed}
.card{background:var(--panel);border:1px solid var(--line);border-radius:6px;padding:22px;box-shadow:0 1px 2px rgb(0 0 0 / 4%)}.btn{display:inline-flex;justify-content:center;align-items:center;border:0;border-radius:4px;padding:10px 16px;background:var(--brand);color:#fff;text-decoration:none;font:600 .9rem "Segoe UI",Arial,sans-serif;cursor:pointer}.btn:hover:not(:disabled){background:var(--brand-dark)}.btn:disabled{background:#f3f2f1;color:#a19f9d;cursor:not-allowed}.secondary{background:#fff;color:var(--brand);border:1px solid var(--brand)}
.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:700px}th,td{text-align:left;padding:12px 14px;border-bottom:1px solid var(--line)}th{background:#faf9f8;color:var(--muted);font-size:.8rem;font-weight:600}tr:last-child td{border-bottom:0}.status{display:inline-block;padding:3px 9px;border-radius:99px;background:#f3f2f1;font-size:.78rem;font-weight:600}.status.PAID{background:#dff6dd;color:var(--ok)}.status.DRAFT{background:#f3f2f1;color:#616161}.status.READY_TO_PAY{background:#fff4ce;color:#8a6d00}.muted{color:var(--muted)}.empty{text-align:center;padding:44px 16px;color:var(--muted)}.invoice-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.invoice-action{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:32px;padding:6px 10px;border:1px solid transparent;border-radius:5px;text-decoration:none;font-size:.82rem;font-weight:600;transition:background .15s,border-color .15s,transform .15s}.invoice-action:hover{transform:translateY(-1px)}.invoice-action-continue{background:var(--brand);color:#fff}.invoice-action-continue:hover{background:var(--brand-dark)}.invoice-action-history{border-color:#d8c3d8;background:#faf6fa;color:var(--brand)}.invoice-action-history:hover{background:#f3eaf3;border-color:var(--brand)}.invoice-action-icon{width:15px;height:15px;flex:none}.delete-invoice{border:0;border-radius:4px;padding:6px 10px;background:#a4262c;color:#fff;font:600 .82rem "Segoe UI",Arial,sans-serif;cursor:pointer}.delete-invoice:hover:not(:disabled){background:#7a1c20}.delete-invoice:disabled{opacity:.6;cursor:progress}
label.field,.field{display:grid;gap:7px;margin-bottom:18px;font-weight:600}input[type=text],input[type=password],input[type=search],select{width:100%;max-width:480px;padding:10px 12px;border:1px solid #8a8886;border-radius:4px;background:#fff;font:inherit}input[readonly]{background:#f3f2f1;color:var(--muted)}input:focus-visible,button:focus-visible,a:focus-visible,summary:focus-visible,select:focus-visible{outline:3px solid #c586c0;outline-offset:2px}.po-dropdown{position:relative;font-weight:400}.po-dropdown summary{display:flex;align-items:center;justify-content:space-between;gap:14px;min-height:42px;padding:9px 12px;border:1px solid #8a8886;border-radius:4px;background:#fff;cursor:pointer;list-style:none}.po-dropdown summary::-webkit-details-marker{display:none}.po-menu{position:absolute;z-index:5;top:calc(100% + 4px);left:0;width:100%;min-width:min(420px,calc(100vw - 64px));padding:10px;border:1px solid var(--line);border-radius:4px;background:#fff;box-shadow:0 4px 12px rgb(0 0 0 / 14%)}.po-menu input[type=search]{max-width:none;margin-bottom:8px}.po-options{max-height:250px;overflow-y:auto}.po-option{display:flex;align-items:center;gap:10px;padding:8px;border-radius:4px;font-weight:400;cursor:pointer}.po-option:hover{background:#f8f1f8}.po-option[hidden]{display:none}.po-option input{width:17px;height:17px;accent-color:var(--brand)}.po-empty{margin:8px;color:var(--muted);font-weight:400}.hint{margin:0;color:var(--muted);font-size:.83rem}.error{margin:0 0 18px;padding:12px 14px;background:#fde7e9;color:var(--bad);border-radius:4px}.actions{display:flex;gap:10px;align-items:center;margin-top:18px}.inv-meta{margin-top:-12px;margin-bottom:18px;color:var(--muted)}
@media(max-width:600px){.appbar{padding:0 16px}.workspace{padding:22px 14px 32px}.heading{align-items:flex-start;flex-direction:column}.card{padding:15px}.actions{align-items:stretch;flex-direction:column}.actions .btn{width:100%}}
</style>
</head>
<body>
<div class="appbar"><span class="logo" aria-hidden="true">▦</span><span class="appname">Dunnex · Invoice Management</span><nav class="app-nav" aria-label="Menu utama"><a class="home-link" href="?page=home">Home</a><a class="home-link<?= $page === 'purchase_orders' ? ' active' : '' ?>" href="?page=purchase_orders">Purchase Order</a><?php if ($user['role'] === 'admin'): ?><a class="home-link<?= $page === 'admin' ? ' active' : '' ?>" href="?page=admin">Admin</a><a class="home-link<?= $page === 'urlflow' ? ' active' : '' ?>" href="?page=urlflow">URL Flow</a><?php endif; ?><form method="post" action="?action=logout"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><button class="home-link" type="submit"><?= h($user['username']) ?> · Keluar</button></form></nav></div>
<main class="workspace">
<?php if (!empty($dbError)): ?>
  <div class="error" role="alert"><?= h($dbError) ?></div>
<?php elseif ($page === 'home'): ?>
  <div class="heading"><div><h1>Invoice</h1><p>Daftar invoice yang tercatat di ERP.</p></div><a class="btn" href="?page=create">Create Invoice</a></div>
  <section class="card">
    <div class="error" id="deleteError" role="alert" hidden></div>
    <?php if (!$invoices): ?><div class="empty">Belum ada invoice. Klik “Create Invoice” untuk memulai.</div>
    <?php else: ?><div class="table-wrap"><table><thead><tr><th>Nomor Invoice</th><th>Status</th><th>Purchase Order</th><th>Dibuat</th><th>Dibayar</th><th>Aksi</th></tr></thead><tbody>
      <?php foreach ($invoices as $row): ?><tr>
        <td><strong><?= h($row['inv_number']) ?></strong></td><td><span class="status <?= h($row['status']) ?>"><?= h($row['status']) ?></span></td>
        <td><?= (int)$row['po_count'] ?></td><td><?= h($row['created_at']) ?></td><td><?= h($row['paid_at'] ?: '—') ?></td>
        <td><div class="invoice-actions"><?php if ($row['status'] !== 'PAID'): ?><a class="invoice-action invoice-action-continue" href="?page=create&amp;invoice_id=<?= (int)$row['id'] ?>">Lanjutkan <span aria-hidden="true">→</span></a><?php else: ?><a class="invoice-action invoice-action-history" href="?page=history&amp;invoice_id=<?= (int)$row['id'] ?>"><svg class="invoice-action-icon" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M8 3.25v4.9l3 1.8M14 8a6 6 0 1 1-1.76-4.24M14 2.75v3.5h-3.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>History</a><?php endif; ?><button class="delete-invoice" type="button" data-invoice-id="<?= (int)$row['id'] ?>" data-invoice-number="<?= h($row['inv_number']) ?>" data-invoice-status="<?= h($row['status']) ?>">Hapus</button></div></td>
      </tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </section>
  <script>
  document.querySelectorAll('.delete-invoice').forEach(button=>button.addEventListener('click',async()=>{const paid=button.dataset.invoiceStatus==='PAID';const warning=paid?'Data invoice dan riwayat matching akan dihapus. PO terkait yang tidak terhubung ke invoice PAID lain akan dikembalikan ke BILLABLE.':'Relasi PO dan hasil matching invoice akan dihapus, tetapi status PO tidak berubah.';if(!window.confirm(`Hapus invoice "${button.dataset.invoiceNumber}"? ${warning}`))return;const error=document.querySelector('#deleteError');error.hidden=true;button.disabled=true;try{const response=await fetchWithCsrf('?action=delete_invoice',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({invoiceId:Number(button.dataset.invoiceId)})}),data=await response.json();if(!response.ok)throw new Error(data.error||'Invoice gagal dihapus.');location.reload();}catch(err){error.textContent=err.message;error.hidden=false;button.disabled=false;}}));
  </script>
<?php elseif ($page === 'admin'): ?>
  <div class="heading"><div><h1>Admin · Pengguna</h1><p>Tambahkan akun baru untuk pengguna Dunnex.</p></div></div>
  <section class="card" style="margin-bottom:16px">
    <h2 style="font-size:1.05rem;margin-bottom:16px">Tambah user</h2>
    <div class="error" id="userError" role="alert" hidden></div>
    <?php if (isset($_GET['created'])): ?><p class="hint" role="status" style="margin-bottom:12px">User berhasil dibuat.</p><?php endif; ?>
    <form id="userForm">
      <label class="field" for="newUsername">Username<input type="text" id="newUsername" name="username" minlength="3" maxlength="32" required autocomplete="off"></label>
      <label class="field" for="newPassword">Kata sandi (minimal 12 karakter)<input type="password" id="newPassword" name="password" minlength="12" required autocomplete="new-password"></label>
      <button class="btn" type="submit">Tambah user</button>
    </form>
  </section>
  <section class="card"><h2 style="font-size:1.05rem;margin-bottom:12px">Daftar user</h2><div class="table-wrap"><table><thead><tr><th>Username</th><th>Peran</th><th>Dibuat</th></tr></thead><tbody>
    <?php foreach ($users as $account): ?><tr><td><strong><?= h($account['username']) ?></strong></td><td><?= h($account['role']) ?></td><td><?= h($account['created_at']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div></section>
  <script>
  document.querySelector('#userForm').addEventListener('submit',async e=>{e.preventDefault();const error=document.querySelector('#userError');error.hidden=true;try{const body=new FormData(e.currentTarget),response=await fetchWithCsrf('?action=admin_add_user',{method:'POST',body}),data=await response.json();if(!response.ok)throw new Error(data.error||'User gagal dibuat.');location.href='?page=admin&created=1';}catch(err){error.textContent=err.message;error.hidden=false;}});
  </script>
<?php elseif ($page === 'urlflow'): ?>
  <div class="heading"><div><h1>Pengaturan URL Flow</h1><p>Masukkan endpoint Power Automate untuk upload dan validasi dokumen.</p></div></div>
  <section class="card">
    <p class="hint" style="margin-bottom:16px">Environment variable <code>UPLOAD_FLOW_URL</code> dan <code>VALIDATE_FLOW_URL</code> menjadi prioritas. Jika tidak diatur, URL dari database digunakan. URL tidak ditampilkan kembali setelah disimpan. Kosongkan kolom untuk mempertahankan URL database yang sudah tersimpan.</p>
    <?php if (!empty($flowUrlError)): ?><div class="error" role="alert"><?= h($flowUrlError) ?></div>
    <?php elseif (isset($_GET['saved'])): ?><p class="hint" role="status" style="margin-bottom:16px">Pengaturan berhasil disimpan.</p>
    <?php elseif (isset($_GET['unchanged'])): ?><p class="hint" role="status" style="margin-bottom:16px">Tidak ada perubahan pada pengaturan.</p><?php endif; ?>
    <p><strong>URL upload:</strong> <?= $flowUrlStatus['upload_flow_url']['configured'] ? 'Aktif' : 'Belum diatur' ?> <span class="muted">(<?= $flowUrlStatus['upload_flow_url']['source'] === 'database' ? 'database' : 'environment' ?>)</span></p>
    <p><strong>URL validasi:</strong> <?= $flowUrlStatus['validate_flow_url']['configured'] ? 'Aktif' : 'Belum diatur' ?> <span class="muted">(<?= $flowUrlStatus['validate_flow_url']['source'] === 'database' ? 'database' : 'environment' ?>)</span></p>
    <form method="post" action="?page=urlflow&amp;action=save_flow_urls">
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <label class="field" for="uploadFlowUrl">URL upload baru<input type="password" id="uploadFlowUrl" name="upload_flow_url" maxlength="4096" autocomplete="new-password" spellcheck="false"></label>
      <label class="field" for="validateFlowUrl">URL validasi baru<input type="password" id="validateFlowUrl" name="validate_flow_url" maxlength="4096" autocomplete="new-password" spellcheck="false"></label>
      <label class="field"><span><input type="checkbox" name="clear_upload_flow_url" value="1"> Hapus URL upload dari database</span></label>
      <label class="field"><span><input type="checkbox" name="clear_validate_flow_url" value="1"> Hapus URL validasi dari database</span></label>
      <div class="actions"><button class="btn" type="submit">Simpan pengaturan</button></div>
    </form>
  </section>
<?php elseif ($page === 'purchase_orders'): ?>
  <div class="heading"><div><h1>Purchase Order</h1><p>Kelola daftar PO dan status pembayarannya.</p></div></div>
  <section class="card" style="margin-bottom:16px">
    <h2 id="poFormHeading" style="font-size:1.05rem;margin-bottom:16px">Tambah Purchase Order</h2>
    <div class="error" id="poError" role="alert" hidden></div>
    <form id="poForm">
      <input type="hidden" id="poId">
      <label class="field" for="poNumber">Nomor PO<input type="text" id="poNumber" maxlength="50" required autocomplete="off"></label>
      <label class="field" for="poStatus">Status
        <select id="poStatus" required><option value="BILLABLE">BILLABLE</option><option value="PAID">PAID</option></select>
      </label>
      <div class="actions"><button class="btn" id="poSaveButton" type="submit">Tambah PO</button><button class="btn secondary" id="poCancelButton" type="button" hidden>Batal</button></div>
    </form>
  </section>
  <section class="card">
    <div class="heading" style="margin-bottom:12px"><div><h2 style="font-size:1.05rem">Daftar Purchase Order</h2></div><input type="search" id="poListSearch" placeholder="Cari nomor PO…" aria-label="Cari nomor Purchase Order"></div>
    <?php if (!$purchaseOrders): ?><div class="empty">Belum ada Purchase Order.</div>
    <?php else: ?><div class="table-wrap"><table><thead><tr><th>Nomor PO</th><th>Status</th><th>Tanggal Dibayar</th><th>Aksi</th></tr></thead><tbody>
      <?php foreach ($purchaseOrders as $po): ?><tr data-po-row data-search="<?= h(strtolower($po['po_number'])) ?>">
        <td><strong><?= h($po['po_number']) ?></strong></td>
        <td><span class="status <?= h($po['status']) ?>"><?= h($po['status']) ?></span></td>
        <td><?= h($po['paid_at'] ?: '—') ?></td>
        <td><div class="invoice-actions">
          <button class="edit-po" type="button" data-id="<?= (int)$po['id'] ?>" data-number="<?= h($po['po_number']) ?>" data-status="<?= h($po['status']) ?>">Edit</button>
          <button class="delete-po" type="button" data-id="<?= (int)$po['id'] ?>" data-number="<?= h($po['po_number']) ?>" <?= $po['is_linked'] ? 'disabled title="PO sudah terhubung ke invoice dan tidak dapat dihapus."' : '' ?>>Hapus</button>
        </div></td>
      </tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <p class="hint" style="margin-top:12px">PO yang sudah terhubung ke invoice tidak dapat dihapus.</p>
  </section>
  <script>
  const poForm=document.querySelector('#poForm'),poError=document.querySelector('#poError'),poId=document.querySelector('#poId'),poNumber=document.querySelector('#poNumber'),poStatus=document.querySelector('#poStatus'),poSaveButton=document.querySelector('#poSaveButton');
  poForm.addEventListener('submit',async e=>{e.preventDefault();poError.hidden=true;poSaveButton.disabled=true;const editing=Boolean(poId.value),action=editing?'update_po':'create_po',payload={po_number:poNumber.value.trim(),status:poStatus.value};if(editing)payload.id=Number(poId.value);try{const response=await fetchWithCsrf('?action='+action,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)}),data=await response.json();if(!response.ok)throw new Error(data.error||'PO gagal disimpan.');location.reload();}catch(err){poError.textContent=err.message;poError.hidden=false;poSaveButton.disabled=false;}});
  document.querySelector('#poCancelButton').addEventListener('click',()=>{poForm.reset();poId.value='';document.querySelector('#poFormHeading').textContent='Tambah Purchase Order';poSaveButton.textContent='Tambah PO';document.querySelector('#poCancelButton').hidden=true;poError.hidden=true;});
  document.querySelectorAll('.edit-po').forEach(button=>button.addEventListener('click',()=>{poId.value=button.dataset.id;poNumber.value=button.dataset.number;poStatus.value=button.dataset.status;document.querySelector('#poFormHeading').textContent='Edit Purchase Order';poSaveButton.textContent='Simpan Perubahan';document.querySelector('#poCancelButton').hidden=false;poError.hidden=true;window.scrollTo({top:0,behavior:'smooth'});}));
  document.querySelectorAll('.delete-po').forEach(button=>button.addEventListener('click',async()=>{if(button.disabled||!window.confirm(`Hapus PO "${button.dataset.number}"?`))return;poError.hidden=true;button.disabled=true;try{const response=await fetchWithCsrf('?action=delete_po',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:Number(button.dataset.id)})}),data=await response.json();if(!response.ok)throw new Error(data.error||'PO gagal dihapus.');location.reload();}catch(err){poError.textContent=err.message;poError.hidden=false;button.disabled=false;window.scrollTo({top:0,behavior:'smooth'});}}));
  document.querySelector('#poListSearch').addEventListener('input',e=>{const query=e.currentTarget.value.trim().toLowerCase();document.querySelectorAll('[data-po-row]').forEach(row=>{row.hidden=!row.dataset.search.includes(query);});});
  </script>
<?php elseif ($page === 'create'): ?>
  <div class="heading"><div><h1>Create Invoice</h1><p><?= $invoice ? 'Nomor invoice terkunci. Pilih PO, lalu lanjutkan ke three-way matching.' : 'Masukkan nomor invoice dan pilih PO untuk membuat draft baru.' ?></p></div></div>
  <section class="card">
    <div class="error" id="createError" role="alert" hidden></div>
    <form id="createForm">
      <?php if ($invoice): ?>
        <label class="field" for="invNumber">Nomor Invoice<input type="text" id="invNumber" value="<?= h($invoice['inv_number']) ?>" readonly></label>
      <?php else: ?>
        <label class="field" for="invNumber">Nomor Invoice<input type="text" id="invNumber" name="inv_number" maxlength="30" required autocomplete="off" autofocus></label>
      <?php endif; ?>
      <div class="field">
        <span>Pilih Purchase Order</span>
        <details class="po-dropdown" id="poDropdown">
          <summary><span id="poSummary">Pilih PO</span><span aria-hidden="true">⌄</span></summary>
          <div class="po-menu">
            <input type="search" id="poSearch" placeholder="Cari nomor PO…" aria-label="Cari Purchase Order">
            <div class="po-options" id="poOptions" role="group" aria-label="Daftar Purchase Order">
              <?php foreach ($pos as $po): ?><label class="po-option" data-search="<?= h(strtolower($po['po_number'])) ?>">
                <input type="checkbox" name="po_ids[]" value="<?= (int)$po['id'] ?>" <?= in_array((int)$po['id'], $selectedPos, true) ? 'checked' : '' ?>>
                <span><?= h($po['po_number']) ?></span>
              </label><?php endforeach; ?>
              <?php if (!$pos): ?><p class="po-empty">Tidak ada PO berstatus BILLABLE.</p><?php endif; ?>
            </div>
          </div>
        </details>
        <p class="hint" id="poHint">Pilih satu atau beberapa PO. Pilihan akan tersimpan pada invoice.</p>
      </div>
      <div class="actions"><button class="btn" id="createButton" type="submit" <?= !$pos ? 'disabled' : '' ?>><?= $invoice ? 'Lanjutkan' : 'Create Invoice' ?></button><a class="btn secondary" href="?page=home">Batal</a></div>
    </form>
  </section>
  <script>
  const poCheckboxes=[...document.querySelectorAll('input[name="po_ids[]"]')];
  const poSummary=document.querySelector('#poSummary');
  const updatePoSummary=()=>{const count=poCheckboxes.filter(input=>input.checked).length;poSummary.textContent=count?`${count} PO dipilih`:'Pilih PO';};
  poCheckboxes.forEach(input=>input.addEventListener('change',updatePoSummary));
  updatePoSummary();
  document.querySelector('#poSearch').addEventListener('input',e=>{const query=e.currentTarget.value.trim().toLowerCase();document.querySelectorAll('.po-option').forEach(option=>{option.hidden=!option.dataset.search.includes(query);});});
  document.querySelector('#createForm').addEventListener('submit',async e=>{e.preventDefault();const button=document.querySelector('#createButton'),error=document.querySelector('#createError'),poIds=poCheckboxes.filter(input=>input.checked).map(input=>Number(input.value));error.hidden=true;if(!poIds.length){error.textContent='Pilih setidaknya satu Purchase Order.';error.hidden=false;return;}button.disabled=true;try{const body=new FormData(e.currentTarget);let action='?action=create_invoice';<?php if ($invoice): ?>action='?action=select_pos';body.delete('inv_number');body.delete('po_ids[]');const response=await fetchWithCsrf(action,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({invoiceId:<?= (int)$invoice['id'] ?>,poIds})});<?php else: ?>const response=await fetchWithCsrf(action,{method:'POST',body});<?php endif; ?>const data=await response.json();if(!response.ok)throw new Error(data.error||'Invoice gagal disimpan.');location.href='?page=matching&invoice_id='+encodeURIComponent(<?= $invoice ? (int)$invoice['id'] : 'data.invoiceId' ?>);}catch(err){error.textContent=err.message;error.hidden=false;button.disabled=false;}});
  </script>
<?php endif; ?>
</main>
</body>
</html><?php
    exit;
}
$isHistory = $page === 'history';
if ($page !== 'matching' && !$isHistory) {
    header('Location: ?page=home');
    exit;
}

$historyRows = [];
$invoiceId = filter_var($_GET['invoice_id'] ?? null, FILTER_VALIDATE_INT);
try {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT my_row_id AS id, inv_number, status, paid_at FROM invoices WHERE my_row_id = ? AND user_id = ?');
    $stmt->execute([$invoiceId, $ownerId]);
    $matchingInvoice = $stmt->fetch();
    if (!$matchingInvoice || ($isHistory && $matchingInvoice['status'] !== 'PAID') || (!$isHistory && $matchingInvoice['status'] === 'PAID')) {
        header('Location: ?page=home');
        exit;
    }
    $stmt = $pdo->prepare('SELECT p.po_number FROM invoice_pos ip JOIN purchase_orders p ON p.my_row_id = ip.po_id WHERE ip.invoice_id = ? ORDER BY p.po_number');
    $stmt->execute([$invoiceId]);
    $matchingPos = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$matchingPos && !$isHistory) {
        header('Location: ?page=create&invoice_id=' . (int)$invoiceId);
        exit;
    }
    if ($isHistory) {
        $stmt = $pdo->prepare("SELECT doc_type, doc_number, description, qty, price, is_match, info_log FROM matching_results WHERE invoice_id = ? ORDER BY FIELD(doc_type, 'PO', 'PR', 'INV'), doc_number, my_row_id");
        $stmt->execute([$invoiceId]);
        $historyRows = array_map(static function ($row) {
            return [
                'Type' => $row['doc_type'],
                'Number' => $row['doc_number'],
                'Description' => $row['description'],
                'Qty' => $row['qty'],
                'Price' => $row['price'],
                'IsMatch' => (bool)$row['is_match'],
                'InfoLog' => $row['info_log'],
            ];
        }, $stmt->fetchAll());
    }
} catch (PDOException $e) {
    error_log('Loading invoice matching history failed: ' . $e->getMessage());
    http_response_code(500);
    echo 'Invoice tidak dapat dimuat. Periksa koneksi database.';
    exit;
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<script>async function fetchWithCsrf(url,options={}){options.headers={...(options.headers||{}),'X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content};return fetch(url,options);}</script>
<title><?= $isHistory ? 'Invoice History' : 'Three-Way Matching' ?> · Dunnex</title>
<style>
:root{
  --bg:#F5F5F5; --panel:#fff; --ink:#242424; --muted:#616161; --line:#E1DFDD;
  --brand:#742774; --brand-d:#5C1E5C; --ok:#107C10; --ok-bg:#DFF6DD; --bad:#A4262C; --bad-bg:#FDE7E9;
  --r:6px;
}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.5 "Segoe UI",SegoeUI,Arial,sans-serif}
h1,h2,h3{font-family:"Segoe UI",SegoeUI,Arial,sans-serif;margin:0;letter-spacing:0}
button{font:inherit;cursor:pointer}
:focus-visible{outline:3px solid var(--brand);outline-offset:2px}
.top{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:20px clamp(16px,4vw,40px)}
.top h1{font-size:1.5rem}
.top p{margin:2px 0 0;color:var(--muted);font-size:.9rem}
.wrap{display:grid;grid-template-columns:380px minmax(0,1fr);gap:20px;padding:0 clamp(16px,4vw,40px) 40px;align-items:start}
.wrap.history-mode{grid-template-columns:minmax(0,1fr)}
.wrap.history-mode .side{display:none}
@media(max-width:1100px){.wrap{grid-template-columns:1fr}}
.card{min-width:0;background:var(--panel);border:1px solid var(--line);border-radius:var(--r);padding:20px}
.side{position:sticky;top:16px;display:grid;gap:16px}
@media(max-width:1100px){.side{position:static}}
.side,main{min-width:0}
.drop{border:2px dashed var(--line);border-radius:12px;padding:28px 16px;text-align:center;color:var(--muted);transition:.2s;cursor:pointer;display:block}
.drop:hover,.drop.over{border-color:var(--brand);background:color-mix(in srgb,var(--brand) 7%,transparent);color:var(--ink)}
.drop strong{display:block;color:var(--ink);font-size:1rem}
.drop svg{width:34px;height:34px;stroke:var(--brand);margin-bottom:6px}
.files{min-width:0;list-style:none;margin:14px 0 0;padding:0;display:grid;gap:8px;max-height:500px;overflow:hidden;transition:opacity .4s ease,max-height .4s ease,margin .4s ease,padding .4s ease,transform .4s ease,visibility 0s linear}
.files li{min-width:0;display:flex;align-items:center;gap:10px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;font-size:.9rem}
.files .n{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.files .s{color:var(--muted);font-size:.8rem}
#limit{max-height:40px;overflow:hidden;transition:opacity .4s ease,max-height .4s ease,margin .4s ease,padding .4s ease,transform .4s ease,visibility 0s linear}
.files.fade-away,#limit.fade-away{max-height:0;margin-top:0;margin-bottom:0;padding-top:0;padding-bottom:0;opacity:0;transform:translateY(-6px);visibility:hidden;pointer-events:none;transition:opacity .4s ease,max-height .4s ease,margin .4s ease,padding .4s ease,transform .4s ease,visibility 0s linear .4s}
.x{border:0;background:none;color:var(--muted);font-size:1.2rem;line-height:1;padding:2px 6px;border-radius:6px}
.x:hover{color:var(--bad);background:var(--bad-bg)}
.btn{width:100%;border:0;border-radius:10px;padding:12px 16px;font-weight:600;background:var(--brand);color:#fff;transition:.15s}
.btn:hover:not(:disabled){background:var(--brand-d)}
.btn:disabled{background:var(--line);color:var(--muted);cursor:not-allowed}
.btn.loading{display:flex;align-items:center;justify-content:center;gap:10px}
.btn.loading:disabled{background:var(--brand);color:#fff;cursor:progress}
.btn.loading::before{content:"";width:16px;height:16px;flex:none;border:2px solid currentColor;border-top-color:transparent;border-radius:50%;animation:sp .7s linear infinite}
.btn.ok{background:var(--ok);color:#fff}
.btn.ok:disabled{background:var(--line);color:var(--muted)}
.hint{margin:8px 0 0;font-size:.85rem;color:var(--muted)}
.docs{list-style:none;margin:12px 0 0;padding:0;display:grid;gap:8px}
.docs button{width:100%;text-align:left;display:flex;align-items:center;gap:10px;padding:10px 12px;background:var(--panel);color:var(--ink);border:1px solid var(--line);border-radius:10px}
.docs button:hover{border-color:var(--brand)}
.docs .num{flex:1;font-weight:500;overflow:hidden;text-overflow:ellipsis}
.docs .t{font-size:.82rem;color:var(--muted)}
.dot{width:22px;height:22px;border-radius:50%;display:grid;place-items:center;font-size:.8rem;font-weight:700;flex:none}
.dot.ok{background:var(--ok-bg);color:var(--ok)} .dot.bad{background:var(--bad-bg);color:var(--bad)}
/* hasil */
.empty{text-align:center;padding:64px 20px;color:var(--muted)}
.empty h2{color:var(--ink);font-size:1.25rem;margin-bottom:6px}
.summary{display:flex;flex-wrap:wrap;align-items:center;gap:20px;margin-bottom:16px}
.verdict{font-family:"Segoe UI",SegoeUI,Arial,sans-serif;font-size:1.6rem;font-weight:700}
.verdict.ok{color:var(--ok)} .verdict.bad{color:var(--bad)}
.bar{flex:1;min-width:200px}
.bar .track{height:10px;border-radius:99px;background:var(--bad-bg);overflow:hidden}
.bar .fill{height:100%;background:var(--ok);width:0;transition:width .9s cubic-bezier(.2,.8,.2,1)}
.bar small{color:var(--muted)}
.tools{display:flex;align-items:center;gap:8px;margin-bottom:14px;font-size:.9rem;color:var(--muted)}
.tools input{width:18px;height:18px;accent-color:var(--brand)}
.sec{margin-bottom:14px;overflow:hidden;padding:0;scroll-margin-top:16px}
.sec>header{display:flex;align-items:center;gap:10px;padding:14px 20px;border-bottom:1px solid var(--line);flex-wrap:wrap}
.sec h3{font-size:1.05rem}
.sec .who{color:var(--muted)}
.chip{margin-left:auto;font-size:.8rem;font-weight:600;padding:3px 10px;border-radius:99px}
.chip.ok{background:var(--ok-bg);color:var(--ok)} .chip.bad{background:var(--bad-bg);color:var(--bad)}
.scroll{overflow-x:auto}
table{width:100%;border-collapse:collapse;min-width:640px}
th{text-align:left;font-size:.82rem;font-weight:500;color:var(--muted);padding:10px 20px}
td{padding:12px 20px;border-top:1px solid var(--line);vertical-align:top}
td.num,th.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
tr.bad td{background:color-mix(in srgb,var(--bad-bg) 55%,transparent)}
.st{display:inline-flex;align-items:center;gap:6px;font-weight:600;font-size:.88rem;white-space:nowrap}
.st.ok{color:var(--ok)} .st.bad{color:var(--bad)}
.log{color:var(--muted);font-size:.88rem;max-width:460px}
tr.bad .log{color:var(--ink)}
.master{color:var(--muted);font-size:.88rem}
/* loading */
.load{display:grid;place-items:center;gap:14px;padding:70px 20px;text-align:center}
.spin{width:44px;height:44px;border-radius:50%;border:4px solid var(--line);border-top-color:var(--brand);animation:sp 1s linear infinite}
@keyframes sp{to{transform:rotate(360deg)}}
.err{background:var(--bad-bg);color:var(--bad);border-radius:10px;padding:12px 14px;margin-top:12px;font-size:.9rem}
.upload-response{margin-top:10px}
.upload-results{list-style:none;margin:0;padding:0;display:grid;gap:6px}
.upload-result{display:flex;align-items:center;gap:10px;min-height:46px;padding:8px 12px;background:var(--panel);border:1px solid var(--line);border-radius:10px;box-shadow:0 2px 5px rgb(0 0 0 / 7%);transition:transform .18s,border-color .18s,box-shadow .18s}
.upload-result:hover{transform:translateY(-1px);border-color:color-mix(in srgb,var(--ok) 35%,var(--line));box-shadow:0 5px 12px rgb(0 0 0 / 10%)}
.upload-result-name{flex:1;min-width:0;overflow-wrap:anywhere;font-size:.88rem}
.upload-result-types{display:grid;justify-items:end;gap:4px;flex:none;margin-left:auto;text-align:right}
.upload-result-type{display:flex;align-items:center;justify-content:flex-end;gap:5px;padding:4px 8px;border:1px solid color-mix(in srgb,var(--ok) 28%,transparent);border-radius:999px;background:var(--ok-bg);color:var(--ok);font-size:.76rem;line-height:1.2;font-weight:700;text-align:right}
.upload-result-type::before{content:"✓";width:14px;height:14px;display:grid;place-items:center;border:1.5px solid currentColor;border-radius:50%;font-size:.62rem;line-height:1}
.upload-type-summary{padding:10px;border:1px solid var(--line);border-radius:12px;background:var(--panel);box-shadow:0 2px 6px rgb(0 0 0 / 6%)}
.upload-type-heading{display:flex;justify-content:space-between;padding:2px 9px 7px;color:var(--muted);font-size:.68rem;font-weight:600;letter-spacing:.06em;text-transform:uppercase}
.upload-type-list{list-style:none;margin:0;padding:0;display:grid;gap:5px}
.upload-type-row{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:7px 9px;border:1px solid var(--line);border-radius:9px;background:var(--bg);transition:transform .18s,border-color .18s;animation:resultIn .28s ease both}
.upload-type-row:hover{transform:translateX(2px);border-color:color-mix(in srgb,var(--brand) 35%,var(--line))}
.upload-type-row:nth-child(2){animation-delay:.05s}
.upload-type-row:nth-child(3){animation-delay:.1s}
.upload-type-label{min-width:0;color:var(--ink);font-size:.84rem;font-weight:600}
.upload-type-state{display:inline-flex;align-items:center;gap:6px;flex:none;padding:4px 8px;border-radius:999px;font-size:.72rem;font-weight:600;white-space:nowrap}
.upload-type-state.is-detected{background:var(--ok-bg);color:var(--ok)}
.upload-type-state.is-missing{background:var(--bad-bg);color:var(--bad)}
.upload-type-icon{width:16px;height:16px;display:grid;place-items:center;border:1.5px solid currentColor;border-radius:50%;font-size:.65rem;line-height:1}
@keyframes resultIn{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:translateY(0)}}
.upload-result-unknown{color:var(--muted);font-size:.9rem}
.response-json{margin:12px 0 0;padding:14px;max-height:70vh;overflow:auto;border:1px solid var(--line);border-radius:10px;background:var(--bg);color:var(--ink);font: .88rem/1.5 ui-monospace,SFMono-Regular,Menlo,monospace;white-space:pre-wrap;overflow-wrap:anywhere}
.toast{position:fixed;left:50%;bottom:24px;transform:translate(-50%,20px);background:var(--ink);color:var(--bg);padding:12px 18px;border-radius:10px;opacity:0;pointer-events:none;transition:.25s;max-width:90vw}
.toast.show{opacity:1;transform:translate(-50%,0)}
@media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}

/* Power Apps-inspired Fluent workspace */
.appbar{height:48px;display:flex;align-items:center;gap:12px;padding:0 20px;background:#742774;color:#fff}.appbar form{margin:0}.appbar button{font:inherit;cursor:pointer}
.app-logo{width:24px;height:24px;display:grid;place-items:center;flex:none}
.app-name{font-size:.92rem;font-weight:600;white-space:nowrap}
.app-divider{height:22px;border-left:1px solid rgb(255 255 255 / 35%)}
.appbar-title{font-size:.88rem;color:rgb(255 255 255 / 88%)}
.environment{margin-left:auto;padding:3px 9px;border:1px solid rgb(255 255 255 / 42%);border-radius:3px;font-size:.75rem;color:#fff}
.profile{width:28px;height:28px;display:grid;place-items:center;border-radius:50%;background:#fff;color:#742774;font-size:.7rem;font-weight:700}
.home-link{margin-left:10px;padding:5px 12px;border:1px solid rgb(255 255 255 / 70%);border-radius:4px;background:#fff;color:#742774;font-weight:600;text-decoration:none;white-space:nowrap}
.home-link:hover{background:#F8F1F8}
.top{min-height:82px;padding:18px clamp(20px,4vw,36px);background:var(--panel);border-bottom:1px solid var(--line)}
.top h1{font-size:1.35rem;font-weight:600}
.top p{margin:3px 0 0;color:var(--muted);font-size:.86rem}
.wrap{grid-template-columns:340px minmax(0,1fr);gap:16px;padding:20px clamp(20px,4vw,36px) 36px}
.card{border:1px solid var(--line);border-radius:var(--r);padding:18px;box-shadow:0 1px 2px rgb(0 0 0 / 4%)}
.side{gap:12px}
.side h2{font-size:1rem!important;font-weight:600}
.drop{border:1px dashed #8A8886;border-radius:4px;padding:24px 14px;background:#FAF9F8;font-size:.83rem}
.drop:hover,.drop.over{border-color:var(--brand);background:#F8F1F8}
.drop strong{font-size:.9rem;font-weight:600}
.drop svg{width:30px;height:30px}
.files li,.docs button{border-radius:4px}
.files li{background:#FAF9F8}
.docs button{padding:9px 10px}
.docs button:hover{background:#F8F1F8}
.btn{border-radius:4px;padding:9px 14px;font-size:.88rem;font-weight:600}
.btn:hover:not(:disabled){background:var(--brand-d)}
.btn:disabled{background:#F3F2F1;color:#A19F9D}
.btn.loading:disabled{background:var(--brand);color:#fff}
.hint{font-size:.82rem}
.empty{padding:72px 20px}
.empty h2{font-size:1.12rem;font-weight:600}
.verdict{font-family:"Segoe UI",SegoeUI,Arial,sans-serif;font-size:1.25rem;font-weight:600}
.bar .track{height:8px;background:#FDE7E9}
.sec{border-radius:var(--r)}
.sec>header{padding:12px 16px}
.sec h3{font-size:.96rem;font-weight:600}
th{font-size:.78rem;background:#FAF9F8}
th,td{padding:10px 16px}
.tools{margin:0 0 12px;font-size:.84rem}
.tools input{accent-color:var(--brand)}
.err,.response-json,.toast{border-radius:4px}
@media(max-width:1100px){.wrap{grid-template-columns:1fr}}
@media(max-width:600px){
  .appbar{padding:0 14px;gap:9px}
  .environment{display:none}
  .top{padding:16px 18px}
  .wrap{padding:14px 14px 24px;gap:12px}
  .card{padding:15px}
}
</style>
</head>
<body>
<div class="appbar">
  <span class="app-logo" aria-hidden="true">
    <svg viewBox="0 0 24 24" width="23" height="23" fill="none">
      <path d="M3 5.5 10 2v8H3V5.5Zm8 4.5V2l10 4v4H11Zm-8 2h7v10l-7-3.5V12Zm8 0h10v4l-10 5V12Z" fill="currentColor"/>
    </svg>
  </span>
  <span class="app-name">Power Apps</span>
  <span class="app-divider" aria-hidden="true"></span>
  <span class="appbar-title">Dunnex · <?= $isHistory ? 'Invoice History' : 'Three-Way Matching' ?></span>
  <span class="environment">POC environment</span>
  <span class="profile" aria-label="Pengguna <?= h($user['username']) ?>"><?= h(strtoupper(substr($user['username'], 0, 2))) ?></span>
  <a class="home-link" href="?page=home" aria-label="Kembali ke daftar invoice">Home</a>
  <?php if ($user['role'] === 'admin'): ?><a class="home-link" href="?page=admin">Admin</a><?php endif; ?>
  <form method="post" action="?action=logout"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><button class="home-link" type="submit">Keluar</button></form>
</div>
<div class="top">
  <div>
    <h1><?= $isHistory ? 'Invoice History' : 'Three-Way Matching' ?></h1>
    <p>Invoice <?= h($matchingInvoice['inv_number']) ?> · Status <?= h($matchingInvoice['status']) ?><?= $isHistory ? ' · Dibayar ' . h($matchingInvoice['paid_at'] ?: '—') : '' ?><?= $matchingPos ? ' · PO: ' . h(implode(', ', $matchingPos)) : '' ?></p>
    <p><?= $isHistory ? 'Riwayat hasil validasi dokumen sebelum invoice diposting.' : 'Cocokkan dokumen sebelum invoice dan Purchase Order ditandai PAID.' ?></p>
  </div>
</div>

<div class="wrap<?= $isHistory ? ' history-mode' : '' ?>">
  <aside class="side">
    <section class="card">
      <h2 style="font-size:1.1rem;margin-bottom:12px">Lampirkan dokumen</h2>
      <label class="drop" id="drop">
        <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4m0 0L7 9m5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
        <strong>Tarik file ke sini atau klik untuk memilih</strong>
        PO, Surat Jalan, dan Invoice (JPG, PNG, PDF)
        <input type="file" id="pick" multiple accept=".jpg,.jpeg,.png,.pdf,image/*,application/pdf" hidden>
      </label>
      <ul class="files" id="files"></ul>
      <p class="hint" id="limit"></p>
      <button class="btn" id="upload" style="margin-top:12px" hidden>Upload dokumen</button>
      <div class="upload-response" id="uploadResponse" role="status" hidden></div>
      <button class="btn" id="go" style="margin-top:12px" disabled>Validate Document</button>
      <p class="hint" id="validateHint" hidden>Validasi membutuhkan tepat 3 dokumen (PO, Surat Jalan, dan Invoice).</p>
      <div class="err" id="err" hidden></div>
    </section>
    <section class="card" id="docsCard" hidden>
      <h2 style="font-size:1.1rem">Document Validation</h2>
      <ul class="docs" id="docs"></ul>
    </section>
  </aside>

  <main>
    <div id="result">
      <div class="card empty">
        <h2>Belum ada hasil validasi</h2>
        <p>Lampirkan dokumen di panel kiri, lalu klik Validate Document.</p>
      </div>
    </div>
  </main>
</div>
<div class="toast" id="toast" role="status"></div>

<script>
const LABEL = {PO:'Purchase Order', PR:'Surat Jalan', INV:'Invoice'};
const invoiceId = <?= (int)$matchingInvoice['id'] ?>;
const historyMode = <?= $isHistory ? 'true' : 'false' ?>;
const paidAt = <?= json_encode($matchingInvoice['paid_at']) ?>;
const savedRows = <?= json_encode($historyRows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]' ?>;
const uploadTypeFlags = [
  ['purchaseOrder', 'Purchase Order'],
  ['suratJalan', 'Surat Jalan'],
  ['invoice', 'Invoice'],
];
const $ = s => document.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const rp = n => n == null ? '-' : new Intl.NumberFormat('id-ID').format(n);
let files = [], rows = savedRows, onlyBad = false, uploaded = false, uploadTypes = null;
const allUploadTypesDetected = () => uploadTypeFlags.every(([key]) => uploadTypes?.[key] === true);
const hasUploadTypeResults = () => uploadTypes !== null && uploadTypeFlags.some(([key]) => typeof uploadTypes[key] === 'boolean');

function toast(m){ const t=$('#toast'); t.textContent=m; t.classList.add('show'); setTimeout(()=>t.classList.remove('show'),3500); }
function showErr(m){ const e=$('#err'); e.textContent=m||''; e.hidden=!m; }
async function responseJson(response){
  try {
    return JSON.parse(await response.text());
  } catch {
    throw new Error(`Server mengembalikan respons tidak valid (HTTP ${response.status}). Periksa log error PHP.`);
  }
}
function showValidationResponse(response){
  if (response && typeof response === 'object' && Array.isArray(response.Rows)) {
    rows = response.Rows;
    render();
    return;
  }
  $('#result').innerHTML = '<section class="card"><h2 style="font-size:1.2rem">Respons Validasi</h2><pre class="response-json" id="validationResponse"></pre></section>';
  $('#validationResponse').textContent = typeof response === 'string' ? response : JSON.stringify(response, null, 2);
}
const size = b => b > 1048576 ? (b/1048576).toFixed(1)+' MB' : Math.ceil(b/1024)+' KB';

function renderFiles(){
  $('#files').innerHTML = files.map((f,i)=>`<li><span class="n" title="${esc(f.name)}">${esc(f.name)}</span><span class="s">${size(f.size)}</span><button class="x" data-i="${i}" aria-label="Hapus ${esc(f.name)}">&times;</button></li>`).join('');
  $('#files').classList.toggle('fade-away', uploaded);
  $('#limit').textContent = files.length ? files.length+' file terlampir.' : '';
  $('#limit').classList.toggle('fade-away', uploaded);
  $('#upload').hidden = !files.length || uploaded;
  $('#upload').disabled = !files.length;
  $('#go').hidden = files.length > 0 && !uploaded;
  const allDetected = allUploadTypesDetected();
  const hasTypeResults = hasUploadTypeResults();
  $('#go').disabled = !uploaded || !files.length || (hasTypeResults && !allDetected);
  $('#validateHint').textContent = 'Validasi baru bisa dijalankan setelah Purchase Order, Surat Jalan, dan Invoice terdeteksi.';
  $('#validateHint').hidden = !uploaded || !hasTypeResults || allDetected;
}
function addFiles(list){
  if (list.length) {
    uploaded = false;
    uploadTypes = null;
    $('#uploadResponse').hidden = true;
    $('#uploadResponse').textContent = '';
  }
  for (const f of list){
    if (!files.some(x=>x.name===f.name && x.size===f.size)) files.push(f);
  }
  renderFiles();
}
$('#pick').onchange = e => { addFiles(e.target.files); e.target.value=''; };
$('#files').onclick = e => { const b=e.target.closest('.x'); if(b){ files.splice(+b.dataset.i,1); uploaded=false; uploadTypes=null; $('#uploadResponse').hidden=true; renderFiles(); } };
const drop = $('#drop');
['dragenter','dragover'].forEach(v=>drop.addEventListener(v,e=>{e.preventDefault();drop.classList.add('over')}));
['dragleave','drop'].forEach(v=>drop.addEventListener(v,e=>{e.preventDefault();drop.classList.remove('over')}));
drop.addEventListener('drop', e => addFiles(e.dataTransfer.files));

$('#upload').onclick = async () => {
  const b = $('#upload');
  b.disabled = true; b.textContent = 'Mengunggah…'; b.classList.add('loading'); b.setAttribute('aria-busy','true');
  showErr('');
  $('#uploadResponse').hidden = true;
  $('#uploadResponse').textContent = '';
  const fd = new FormData(); files.forEach(f=>fd.append('files[]', f));
  try {
    const r = await fetchWithCsrf('?action=upload', {method:'POST', body:fd});
    const d = await responseJson(r);
    if (d.response !== undefined) {
      const remote = d.response?.powerAutomate ?? d.response;
      if (remote && typeof remote === 'object' && uploadTypeFlags.some(([key]) => typeof remote[key] === 'boolean')) {
        uploadTypes = Object.fromEntries(uploadTypeFlags.map(([key]) => [key, remote[key] === true]));
        const statuses = uploadTypeFlags.map(([key, label]) => {
          const detected = remote[key] === true;
          return `<li class="upload-type-row"><span class="upload-type-label">${label}</span><span class="upload-type-state ${detected?'is-detected':'is-missing'}"><span class="upload-type-icon" aria-hidden="true">${detected?'✓':'×'}</span>${detected?'Terdeteksi':'Tidak terdeteksi'}</span></li>`;
        }).join('');
        $('#uploadResponse').innerHTML = `<div class="upload-type-summary"><div class="upload-type-heading"><span>Jenis dokumen</span><span>Status</span></div><ul class="upload-type-list">${statuses}</ul></div>`;
        $('#uploadResponse').hidden = false;
      } else if (remote && typeof remote === 'object' && Array.isArray(remote.Files)) {
        uploadTypes = null;
        const kinds = [
          ['IsPO', 'Purchase Order'],
          ['IsPR', 'Surat Jalan'],
          ['IsINV', 'Invoice'],
        ];
        const results = remote.Files.map(file => {
          const matches = kinds.filter(([key]) => file?.[key] === true);
          const labels = matches.length
            ? matches.map(([, label]) => `<span class="upload-result-type">${label}</span>`).join('')
            : '<span class="upload-result-unknown">Jenis dokumen tidak dikenali</span>';
          return `<li class="upload-result"><span class="upload-result-name">${esc(file?.FileName)}</span><span class="upload-result-types">${labels}</span></li>`;
        }).join('');
        $('#uploadResponse').innerHTML = `<ul class="upload-results">${results}</ul>`;
        $('#uploadResponse').hidden = false;
      } else {
        uploadTypes = null;
        const message = typeof remote === 'string' ? remote : remote?.message;
        if (typeof message === 'string' && message) {
          $('#uploadResponse').textContent = message;
          $('#uploadResponse').hidden = false;
        }
      }
    }
    if (!r.ok) throw new Error(d.error || 'Upload dokumen gagal.');
    uploaded = true;
    toast('Dokumen berhasil diunggah.');
    renderFiles();
  } catch(e) {
    showErr(e.message);
  } finally {
    b.textContent = 'Upload dokumen'; b.classList.remove('loading'); b.removeAttribute('aria-busy');
    b.disabled = !files.length;
  }
};

const steps = ['Membaca dokumen…','Mengidentifikasi PO, Surat Jalan, dan Invoice…','Mencocokkan produk berdasarkan deskripsi…','Memvalidasi quantity kumulatif dan harga…'];
$('#go').onclick = async () => {
  showErr(''); $('#go').disabled = true;
  let i = 0;
  $('#result').innerHTML = `<div class="card load"><div class="spin"></div><strong id="step">${steps[0]}</strong></div>`;
  const tick = setInterval(()=>{ const s=$('#step'); if(s) s.textContent = steps[++i % steps.length]; }, 2200);
  const fd = new FormData(); files.forEach(f=>fd.append('files[]', f));
  try {
    const r = await fetchWithCsrf('?action=validate', {method:'POST', body:fd});
    const d = await responseJson(r);
    if (!r.ok) {
      showErr(d.error || 'Validasi gagal.');
      if (d.response !== undefined) showValidationResponse(d.response);
      else throw new Error(d.error || 'Validasi gagal.');
    } else {
      showErr('');
      showValidationResponse(d.response ?? d);
    }
  } catch(e){
    showErr(e.message);
    $('#result').innerHTML = `<div class="card empty"><h2>Validasi belum berhasil</h2><p>${esc(e.message)}</p></div>`;
  } finally { clearInterval(tick); renderFiles(); }
};

function groupDocs(){
  const g = new Map();
  rows.forEach(r => { const k=r.Type+'|'+r.Number; if(!g.has(k)) g.set(k,{type:r.Type,number:r.Number,rows:[]}); g.get(k).rows.push(r); });
  const order = {PO:0,PR:1,INV:2};
  return [...g.values()].sort((a,b)=>order[a.type]-order[b.type]);
}

function render(){
  const docs = groupDocs();
  const bad = rows.filter(r=>!r.IsMatch).length;
  const okCount = rows.length - bad;
  const allOk = rows.length > 0 && bad === 0;
  const pct = rows.length ? Math.round(okCount/rows.length*100) : 0;
  const verdictText = historyMode
    ? (rows.length ? 'Hasil validasi tersimpan' : 'Riwayat validasi belum tersedia')
    : (allOk ? 'Semua dokumen cocok' : bad+' baris perlu dicek');
  const verdictClass = historyMode ? (rows.length ? 'ok' : 'bad') : (allOk ? 'ok' : 'bad');

  $('#docsCard').hidden = false;
  $('#docs').innerHTML = docs.map((d,i)=>{
    const ok = d.rows.every(r=>r.IsMatch);
    return `<li><button data-t="sec${i}"><span class="dot ${ok?'ok':'bad'}" aria-hidden="true">${ok?'✓':'✕'}</span><span class="num">${esc(d.number)}</span><span class="t">${LABEL[d.type]||d.type}</span></button></li>`;
  }).join('');

  const sections = docs.map((d,i)=>{
    const ok = d.rows.filter(r=>r.IsMatch).length;
    const body = d.rows.filter(r=>!onlyBad || !r.IsMatch).map(r=>`
      <tr class="${r.IsMatch?'':'bad'}">
        <td>${esc(r.Description)}</td>
        <td class="num">${rp(r.Qty)}</td>
        <td class="num">${rp(r.Price)}</td>
        <td><span class="st ${r.IsMatch?'ok':'bad'}">${r.IsMatch?'✓ OK':'✕ Tidak cocok'}</span></td>
        <td class="log">${d.type==='PO' ? '<span class="master">Dokumen referensi utama</span>' : esc(r.InfoLog)}</td>
      </tr>`).join('');
    if (onlyBad && !body) return '';
    return `<section class="card sec" id="sec${i}">
      <header><h3>${LABEL[d.type]||d.type}</h3><span class="who">${esc(d.number)}</span>
        <span class="chip ${ok===d.rows.length?'ok':'bad'}">${ok}/${d.rows.length} baris cocok</span></header>
      <div class="scroll"><table><thead><tr><th>Produk</th><th class="num">Qty</th><th class="num">Harga satuan</th><th>Status</th><th>Infolog</th></tr></thead><tbody>${body}</tbody></table></div>
    </section>`;
  }).join('');

  $('#result').innerHTML = `
    <div class="card" style="margin-bottom:14px">
      <div class="summary">
        <div class="verdict ${verdictClass}">${verdictText}</div>
        <div class="bar"><div class="track"><div class="fill" id="fill"></div></div><small>${okCount} dari ${rows.length} baris cocok</small></div>
      </div>
      ${historyMode
        ? `<p class="hint">Invoice sudah PAID pada ${esc(paidAt || '—')}. Riwayat ditampilkan dalam mode baca saja.</p>`
        : `<button class="btn ok" id="postBtn" ${allOk?'':'disabled'}>Validate &amp; Post Invoice to ERP</button>
           <p class="hint">${allOk ? 'Siap diposting ke ERP.' : 'Posting dinonaktifkan sampai semua baris cocok. Perbaiki dokumen yang bermasalah, lalu validasi ulang.'}</p>`}
    </div>
    ${historyMode ? '' : `<label class="tools"><input type="checkbox" id="onlyBad" ${onlyBad?'checked':''}> Tampilkan hanya baris yang tidak cocok</label>`}
    ${sections || `<div class="card empty"><h2>${historyMode?'Riwayat validasi belum tersedia':'Tidak ada baris bermasalah'}</h2></div>`}`;
  requestAnimationFrame(()=>{ const f=$('#fill'); if(f) f.style.width=pct+'%'; });
  if ($('#onlyBad')) $('#onlyBad').onchange = e => { onlyBad = e.target.checked; render(); };
  if ($('#postBtn')) $('#postBtn').onclick = postErp;
}

$('#docs').onclick = e => { const b=e.target.closest('button'); if(b) document.getElementById(b.dataset.t)?.scrollIntoView({behavior:'smooth',block:'start'}); };

async function postErp(){
  const b = $('#postBtn'); b.disabled = true; b.textContent = 'Memposting…';
  try {
    const r = await fetchWithCsrf('?action=post', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({Rows:rows,invoiceId})});
    const d = await r.json();
    if (!r.ok) throw new Error(d.error || 'Posting gagal.');
    toast(d.message); b.textContent = 'Sudah diposting';
    setTimeout(()=>{ location.href='?page=home'; },700);
  } catch(e){ toast(e.message); b.disabled = false; b.textContent = 'Validate & Post Invoice to ERP'; }
}
if (historyMode) render();
else renderFiles();
</script>
</body>
</html>
