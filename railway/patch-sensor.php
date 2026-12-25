<?php
// Build step. Upstream stores the body of every refused request in the table event_incorrect,
// also when it came without a valid key, so anybody could fill the database.
$file = $argv[1];
$code = file_get_contents($file);
$new = preg_replace('/^(\s*)\$logbookManager->logIncorrectRequest\(/m', '$1($apiKeyDto ?? null) && $logbookManager->logIncorrectRequest(', $code, -1, $count);
if ($count !== 2) {
    fwrite(STDERR, "expected 2 calls of logIncorrectRequest in $file, found $count\n");
    exit(1);
}
file_put_contents($file, $new);
