<?php

/*
	YouTube live status as JSON (no API key needed)

	livecheck.php                        default stream (see streams.json)
	livecheck.php?stream=fmcodewhiskers  a stream from the list in streams.json
	Any other stream returns 404 without contacting YouTube or writing to the cache.

	SETUP: put your own streams into streams.json (same folder)
		"default"  name of the stream used without ?stream=
		"streams"  "name": "url" (names are not case sensitive), the url can be
		           a channel:  https://www.youtube.com/@LofiGirl/live
		           or a video: https://www.youtube.com/watch?v=VIDEO_ID
	A missing or invalid streams.json returns 500 (error: InvalidConfig).

	status: live | notlive | unknown
	live:   true | false | null (null = unknown: fetch failed or unexpected page)
	livesince:  seconds live (null if not live)
	livesinceH: same, human readable (null if not live)
	timestamps are local time (ICT, +07:00)
*/

require_once __DIR__ . '/../../Net/geturl.inc.php';
require_once __DIR__ . '/../../Html/human.inc.php'; // HumanAgo()

date_default_timezone_set('Asia/Bangkok'); // ICT

const YT_CONFIG = __DIR__ . '/streams.json';
const YT_CACHE  = 60; // seconds

// Load the allowed streams (null if the file is missing or invalid).
// Never build the URL from request input: only the streams listed there can be fetched.
function ytConfig(string $file): ?array {
    $cfg = json_decode((string)@file_get_contents($file), true);
    if (!is_array($cfg) || !is_string($cfg['default'] ?? null) || !is_array($cfg['streams'] ?? null)) return null;

    foreach ($cfg['streams'] as $url) {
        if (!is_string($url) || !str_starts_with($url, 'https://www.youtube.com/')) return null;
    }

    // ?stream= is not case sensitive
    $cfg['default'] = strtolower($cfg['default']);
    $cfg['streams'] = array_change_key_case($cfg['streams'], CASE_LOWER);
    return isset($cfg['streams'][$cfg['default']]) ? $cfg : null;
}

// Decode the ytInitialPlayerResponse object embedded in the page (null if not there)
function ytPlayerResponse(string $html): ?array {
    if (!preg_match('/ytInitialPlayerResponse\s*=\s*(?=\{)/', $html, $m, PREG_OFFSET_CAPTURE)) return null;
    $start = $m[0][1] + strlen($m[0][0]);

    foreach ([';</script>', ';var '] as $endMark) {
        $end = $start;
        // the marker could also appear inside a string, so try a few matches
        for ($i = 0; $i < 5 && ($end = strpos($html, $endMark, $end)) !== false; $i++) {
            $json = json_decode(substr($html, $start, $end - $start), true);
            if (is_array($json)) return $json;
            $end++;
        }
    }
    return null;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store'); // cached on the server only

$config = ytConfig(YT_CONFIG);
if ($config === null) {
    http_response_code(500);
    die(json_encode(['status' => 'unknown', 'live' => null, 'error' => 'InvalidConfig'], JSON_PRETTY_PRINT));
}

$stream = $_GET['stream'] ?? $config['default'];
$stream = is_string($stream) ? strtolower($stream) : ''; // ?stream[]=x is an array
$url    = $config['streams'][$stream] ?? null;

if ($url === null) {
    http_response_code(404);
    die(json_encode(['status' => 'unknown', 'live' => null, 'error' => 'UnknownStream'], JSON_PRETTY_PRINT));
}

// 'canonical' is on both live and offline pages, but not on e.g. the consent page
$r    = GetUrl($url, YT_CACHE, '<link rel="canonical"', 15);
$html = (string)($r['data'] ?? '');

$out = [
    'status'     => 'unknown',
    'live'       => null,
    'upcoming'   => null,
    'stream'     => $stream,
    'url'        => $url,
    'video_id'   => null,
    'video_url'  => null,
    'title'      => null,
    'channel'    => null,
    'channel_id' => null,
    'thumbnail'  => null,
    'started_at' => null, // scheduled start if upcoming
    'livesince'  => null,
    'livesinceH' => null,
    'playable'   => null, // YouTube's playability status, e.g. OK
    'checked_at' => date('c', time() - (int)$r['cached']),
    'cache_age'  => (int)$r['cached'],
    'cache_ttl'  => YT_CACHE,
    'http'       => $r['http'],
    'error'      => $r['error'],
];

// On errors GetUrl() returns expired cache data of any age: don't report that as current
if ($r['error'] === null) {
    $player = ytPlayerResponse($html);
    $play   = $player['playabilityStatus']['status'] ?? null;

    if ($player !== null && isset($player['videoDetails']['videoId']) && $play !== 'LOGIN_REQUIRED') {
        $v  = $player['videoDetails'];
        $lb = $player['microformat']['playerMicroformatRenderer']['liveBroadcastDetails'] ?? [];
        $thumbs = $v['thumbnail']['thumbnails'] ?? [];

        $out['live']       = ($lb['isLiveNow'] ?? $v['isLive'] ?? false) === true;
        $out['upcoming']   = !$out['live'] && ($v['isUpcoming'] ?? false) === true;
        $out['video_id']   = $v['videoId'];
        $out['video_url']  = 'https://www.youtube.com/watch?v=' . $v['videoId'];
        $out['title']      = $v['title'] ?? null;
        $out['channel']    = $v['author'] ?? null;
        $out['channel_id'] = $v['channelId'] ?? null;
        $out['thumbnail']  = $thumbs ? (end($thumbs)['url'] ?? null) : null;
        $start = strtotime($lb['startTimestamp'] ?? '');
        if ($start !== false) {
            $out['started_at'] = date('c', $start);
            if ($out['live']) {
                // based on the current time, so it keeps counting while the page is cached
                $out['livesince']  = max(0, time() - $start);
                $out['livesinceH'] = HumanAgo($start, ['hl' => 'en', 'depth' => 2, 'short' => true]);
            }
        }
        $out['playable']   = $play;
    } elseif ($player === null && preg_match('~<link rel="canonical" href="https://www\.youtube\.com/channel/([\w-]+)"~', $html, $m)) {
        // no stream: /live shows the normal channel page
        $out['live']       = false;
        $out['upcoming']   = false;
        $out['channel_id'] = $m[1];
    } else {
        $out['playable'] = $play;
        $out['error']    = 'UnexpectedPage' . ($play !== null ? ": $play" : '');
    }

    if ($out['live'] !== null) {
        $out['status'] = $out['live'] ? 'live' : 'notlive';
    }
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
