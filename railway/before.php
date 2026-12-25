<?php
// Runs before every page.

// The public address has no port in it, but Apache listens on 8080, and tirreno would put that
// port into every redirect.
if (!preg_match('/:[0-9]+$/', $_SERVER['HTTP_HOST'] ?? '')) {
    $_SERVER['SERVER_PORT'] = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? '443' : '80';
}

// tirreno has no limit on wrong passwords, so an address (an IPv6 /64) gets ten failed sign-ins
// per ten minutes and then has to wait.
(static function (): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['email'], $_POST['password'])) {
        return;
    }
    $address = @inet_pton($_SERVER['REMOTE_ADDR'] ?? '') ?: '';
    if (strlen($address) === 16) {
        $address = substr($address, 0, 8);
    }
    $path = '/var/www/html/tmp/sign-in-' . sha1($address) . '.txt';

    $update = static function (callable $change) use ($path): array {
        $f = @fopen($path, 'c+');
        if (!$f) {
            return [];
        }
        flock($f, LOCK_EX);
        $times = array_filter(explode("\n", (string) stream_get_contents($f)), static fn($t) => (float) $t > microtime(true) - 600);
        $times = $change(array_values($times));
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, implode("\n", $times));
        fclose($f);

        return $times;
    };

    $mine = sprintf('%.6F', microtime(true));
    $allowed = false;
    $update(static function (array $times) use ($mine, &$allowed): array {
        $allowed = count($times) < 10;

        return $allowed ? [...$times, $mine] : $times;
    });
    if (!$allowed) {
        http_response_code(429);
        header('Retry-After: 600');
        header('Content-Type: text/plain; charset=utf-8');
        exit("Too many failed sign-ins from this address. Try again in ten minutes.\n");
    }
    register_shutdown_function(static function () use ($update, $mine): void {
        // A wrong password shows the form again (200); a right one redirects.
        if (http_response_code() !== 200) {
            $update(static fn(array $times): array => array_values(array_diff($times, [$mine])));
        }
    });
})();
