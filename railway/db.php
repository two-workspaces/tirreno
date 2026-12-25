<?php
function railway_db(int $timeout = 5): PDO {
    $u = parse_url((string) getenv('DATABASE_URL')) ?: [];
    // PDO's own timeout attribute sets connect_timeout for Postgres.
    return new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'] ?? '', $u['port'] ?? 5432, ltrim($u['path'] ?? '', '/')),
        rawurldecode($u['user'] ?? ''),
        rawurldecode($u['pass'] ?? ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => $timeout],
    );
}
