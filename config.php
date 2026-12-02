<?php
$env = static function ($name, $default = '') {
    $value = getenv($name);
    return $value === false ? $default : $value;
};

return [
    'db_host'    => $env('DB_HOST', '127.0.0.1'),
    'db_port'    => (int)$env('DB_PORT', '3306'),
    'db_name'    => $env('DB_NAME', 'erp_threeway'),
    'db_user'    => $env('DB_USER', 'root'),
    'db_password'=> $env('DB_PASSWORD'),
    'db_ssl_ca'  => $env('DB_SSL_CA'),

    'mode'       => $env('APP_MODE', 'demo'),
    'flow_url'   => $env('FLOW_URL'),
    'upload_flow_url' => $env('UPLOAD_FLOW_URL'),
    'validate_flow_url' => $env('VALIDATE_FLOW_URL'),
    'post_url'   => $env('POST_URL'),

    'max_mb'     => (int)$env('MAX_MB', '10'),
    'timeout'    => (int)$env('HTTP_TIMEOUT', '180'),
];
