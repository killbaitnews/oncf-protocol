<?php
declare(strict_types=1);
// Run only with PHP's development server in a disposable test installation.
if (PHP_SAPI !== 'cli-server' || getenv('ONCF_WP_TEST_ALLOW_INSTALL') !== '1') { http_response_code(403); exit; }
$_SERVER['HTTPS'] = 'on';
require getenv('ONCF_FEDERATION_ROOT') . '/index.php';
