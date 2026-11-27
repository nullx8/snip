<?php
/*
	Test: getUrl() caching of binary content (image)

	Browser:  geturl_image.php          -> report + image served from cache
	          geturl_image.php?img=1    -> raw image (from getUrl cache)
	CLI:      php geturl_image.php
*/

require_once __DIR__ . '/../geturl.inc.php';

$url      = 'https://s.defunct.space/trade3.jpg';
$lifetime = 10;

// Raw image output (used by the <img> tag below)
if (isset($_GET['img'])) {
	$r = getUrl($url, $lifetime);
	if ($r['data'] === null) {
		http_response_code(502);
		header('Content-Type: text/plain');
		echo $r['error'];
		exit;
	}
	header('Content-Type: ' . ($r['type'] ?: 'image/jpeg'));
	header('X-GetUrl-Cached: ' . $r['cached']);
	echo $r['data'];
	exit;
}

$cli = (PHP_SAPI === 'cli');
$nl  = $cli ? "\n" : "<br>\n";
$ok  = true;

function check($label, $cond, $info = '') {
	global $nl, $ok;
	if (!$cond) $ok = false;
	echo ($cond ? 'PASS' : 'FAIL') . "  $label" . ($info !== '' ? "  ($info)" : '') . $nl;
}

if (!$cli) echo "<pre>";

// 1st call: fetch (or cache hit if run recently)
$a = getUrl($url, $lifetime);
check('first call no error', $a['error'] === null, (string)$a['error']);
check('data is not empty', is_string($a['data']) && strlen($a['data']) > 0, strlen((string)$a['data']) . ' bytes');
check('data is a JPEG', substr((string)$a['data'], 0, 3) === "\xFF\xD8\xFF");
check('content type', $a['type'] === null || stripos($a['type'], 'image/') === 0, (string)$a['type']);

// 2nd call: must come from cache and be byte-identical
$b = getUrl($url, $lifetime);
check('second call no error', $b['error'] === null, (string)$b['error']);
check('second call identical bytes', md5((string)$a['data']) === md5((string)$b['data']), md5((string)$b['data']));

// Cache file checks
$file = $b['cacheFile'];
check('cache file exists', file_exists($file), $file);
check('cache file not empty', file_exists($file) && filesize($file) > 0, file_exists($file) ? filesize($file) . ' bytes' : '');
check('cache file named after url', str_ends_with(basename($file), '_trade3.jpg.cache'), basename($file));

$stored = json_decode((string)@file_get_contents($file), true);
check('cache stored as base64', is_array($stored) && ($stored['enc'] ?? null) === 'b64');

// Image decodes (if GD is available)
if (function_exists('getimagesizefromstring')) {
	$info = @getimagesizefromstring((string)$b['data']);
	check('image decodes', $info !== false, $info ? "{$info[0]}x{$info[1]} {$info['mime']}" : '');
}

echo $nl . ($ok ? 'ALL PASSED' : 'SOME TESTS FAILED') . $nl;

if (!$cli) {
	echo "</pre>\n";
	echo "<hr>Served from getUrl cache:<br>\n";
	echo '<img src="?img=1" style="max-width:600px" alt="trade3.jpg">' . "\n";
    unset($a['data']);
    echo "<br><pre>"; print_r($a, false); echo "</pre>";
}

exit($ok ? 0 : 1);

