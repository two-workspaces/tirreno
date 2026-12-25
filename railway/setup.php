<?php
// Runs before the site opens, as www-data: installs the schema, applies tirreno's own updates,
// creates the first account and keeps its password in step with ADMIN_PASSWORD.
// Exit codes: 0 done, 2 needs the owner (message on file descriptor 3), 3 Postgres can't be reached yet.
declare(strict_types=1);

require __DIR__ . '/db.php';

function owner(string $message): never {
    file_put_contents('php://fd/3', $message); // tirreno's own log lines are on stdout
    exit(2);
}

const TABLE = 'railway_template'; // what this template remembers: hashes, never the values

try {
    $pdo = railway_db();
} catch (PDOException $e) {
    $error = $e->getMessage();
    fwrite(STDERR, 'railway: Postgres: ' . trim($error) . "\n");
    if (str_contains($error, 'password authentication failed')) {
        owner('Postgres refused the password in DATABASE_URL. The password was set when the Postgres volume was first used, and changing POSTGRES_PASSWORD later does not change it. Put the old value back in the Postgres service, then redeploy both services.');
    }
    if (preg_match('/database ".*" does not exist/', $error)) {
        owner('Postgres has no database with the name in DATABASE_URL. Put back the name Postgres was first started with, then redeploy.');
    }
    exit(3);
}

$pdo->query("SELECT pg_advisory_lock(20261225)");
$exists = static fn(string $table): bool => (bool) $pdo->query("SELECT to_regclass('public.$table') IS NOT NULL")->fetchColumn();

if (!$exists('dshb_operators')) {
    // In one transaction, so a stop in the middle leaves an empty database.
    $pdo->beginTransaction();
    $pdo->exec(file_get_contents(__DIR__ . '/install.sql'));
    $pdo->exec('CREATE TABLE IF NOT EXISTS ' . TABLE . ' (key text PRIMARY KEY, value text NOT NULL)');
    $pdo->commit();
    fwrite(STDERR, "railway: the database schema is installed\n");
}
$pdo->exec('CREATE TABLE IF NOT EXISTS ' . TABLE . ' (key text PRIMARY KEY, value text NOT NULL)');

$known = $pdo->query('SELECT key, value FROM ' . TABLE)->fetchAll(PDO::FETCH_KEY_PAIR);
$pepper = (string) getenv('PEPPER');
$password = (string) getenv('ADMIN_PASSWORD');
$pepperHash = hash('sha256', 'pepper:' . $pepper);
$passwordHash = hash_hmac('sha256', 'password:' . $password, $pepper);
if (isset($known['pepper']) && !hash_equals($known['pepper'], $pepperHash)) {
    owner('PEPPER is not the value this database was set up with, so no password would be accepted. Put the old value back and redeploy. It is part of every stored password and can not be changed later.');
}

// Nothing else runs yet, so what looks busy was cut off by the last stop. tirreno would wait 30
// minutes and then mark an account as failed; here the work goes back in the queue.
if ($exists('queue_account_operation')) {
    $pdo->exec("UPDATE queue_account_operation SET status = 'waiting' WHERE status = 'executing'");
    $pdo->exec('UPDATE queue_new_events_cursor SET locked = false WHERE locked');
}
if (($argv[1] ?? '') === 'queues') {
    exit(0);
}

// From here on, tirreno's own code: the same steps as its sign-up page.
chdir('/var/www/html');
require 'libs/bcosca/fatfree-core/base.php';
spl_autoload_register(static function (string $class): void {
    foreach (['Ruler\\' => 'libs/ruler/ruler/src/', 'Tirreno\\' => 'app/'] as $namespace => $path) {
        $file = '/var/www/html/' . $path . str_replace([$namespace, '\\'], ['', '/'], $class) . '.php';
        if (str_starts_with($class, $namespace) && is_file($file)) {
            require $file;
        }
    }
});
require 'app/tirreno.php';
tirreno('router')->config('config/config.ini');
tirreno('storage')->set('LOCALES', 'app/Dictionary/');
tirreno('storage')->set('LANGUAGE', 'en');
ob_start(static fn(string $text): string => ''); // tirreno logs to stdout here; its error.log has the same lines

tirreno('utils')->updates->syncUpdates();
tirreno('utils')->database->initConnect(false);
$constants = tirreno('constants');
$reserved = $constants->RESERVED_OPERATOR_IDS;

$db = tirreno('utils')->database->getDb();
$db->begin();
$open = $db->exec('SELECT id FROM dshb_operators WHERE id > ? AND is_closed = 0 ORDER BY id LIMIT 1', [$reserved]);
$remember = static function (string $key, string $value) use ($db): void {
    $db->exec('INSERT INTO ' . TABLE . ' (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value', [1 => $key, 2 => $value]);
};
$said = null;
if (!$open) {
    $email = (string) getenv('ADMIN_EMAIL');
    $old = $db->exec('SELECT id FROM dshb_operators WHERE email = ?', [$email]);
    if ($old) { // the only account was closed on the Settings page; open it again, empty
        $id = (int) $old[0]['id'];
        $db->exec('UPDATE dshb_operators SET is_closed = 0, is_active = 1 WHERE id = ?', [$id]);
        tirreno('models')->operator->updatePassword($password, $id);
    } else {
        $id = tirreno('controllers')->operator->addOperator($password, $email, 'UTC');
        tirreno('utils')->operatorAccess->addOperatorRoleById($constants->GUEST_ROLE_ID, $id);
        tirreno('utils')->operatorAccess->addOperatorRoleById($constants->SUPERUSER_ROLE_ID, $id);
    }
    // Nothing is sent to tirreno's enrichment service: every kind of data is skipped, as on a new install.
    $key = tirreno('models')->apiKeys->insertRecord(json_encode(array_keys($constants->ENRICHING_ATTRIBUTES)), true, $id);
    // tirreno's sign-up page asks which rules to start with; its 'default' gives every rule the weight
    // 0, so every user would get the best score.
    $presets = tirreno('assets')->rulesPresets->getPresets();
    $preset = str_replace('-', '_', strtolower(trim((string) (getenv('RULES_PRESET') ?: 'account-takeover'))));
    if (!isset($presets[$preset])) {
        $db->rollback();
        ob_end_clean();
        owner('RULES_PRESET has to be one of: ' . str_replace('_', '-', implode(', ', array_keys($presets))) . '.');
    }
    tirreno('controllers')->rules->applyRulesPresetById($preset, $key);
    $remember('operator', (string) $id);
    $said = "the account $email is ready";
} elseif (isset($known['password']) && !hash_equals($known['password'], $passwordHash)) {
    $id = (int) ($known['operator'] ?? $open[0]['id']);
    tirreno('models')->operator->updatePassword($password, $id);
    tirreno('models')->operatorSessions->deleteByOperatorId($id);
    $said = 'ADMIN_PASSWORD changed: the first account has the new password and is signed out everywhere';
}
$remember('pepper', $pepperHash);
$remember('password', $passwordHash);
$db->commit();
ob_end_clean();
if ($said) {
    fwrite(STDERR, "railway: $said\n");
}
