<?php
// Railway's health check: 200 once the database answers and an account exists.
require '/opt/railway/db.php';
try {
    $ready = railway_db(3)->query('SELECT 1 FROM dshb_operators WHERE id > 100 LIMIT 1')->fetchColumn();
} catch (Throwable $e) {
    $ready = false;
}
http_response_code($ready ? 200 : 503);
header('Content-Type: text/plain');
echo $ready ? "ok\n" : "not ready\n";
