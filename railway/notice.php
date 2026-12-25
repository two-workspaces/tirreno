<?php
// notice.php MESSAGE: prints the page shown while something has to be fixed.
$text = nl2br(htmlspecialchars($argv[1], ENT_QUOTES));
echo <<<HTML
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width">
<meta name="robots" content="noindex">
<title>tirreno isn't running yet</title>
<style>
body{font:18px/1.6 system-ui,sans-serif;max-width:40rem;margin:12vh auto;padding:0 1.5rem;color:#1c2430;background:#f7f8fa}
h1{font-size:1.6rem;line-height:1.25}
@media (prefers-color-scheme:dark){body{color:#e6e9ee;background:#161a20}}
</style>
<h1>tirreno isn't running yet</h1>
<p>$text</p>
<p>The variables are in the <b>Variables</b> tab of the tirreno service on Railway. Its deploy logs say the same.</p>
</html>

HTML;
