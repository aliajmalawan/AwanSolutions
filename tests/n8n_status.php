<?php
/** Prints N8nService::status() as JSON for the current environment (used by tests/acceptance.php, which sets the env). CLI only. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';
echo json_encode(App\Services\N8nService::status());
