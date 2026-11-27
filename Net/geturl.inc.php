<?php
	
/*
	USAGE
	
		$r = GetUrl('url'); 
		- returns eveything
		- 30 sec cache

		$r = GetUrl('url',false, 'OK');
		- expect 'OK' or fails
		- 30 sec cache
		
		$r = GetUrl('url','OK', 15);
		- expect 'OK' or fails
		- 15 sec cache

		$r = GetUrl('url','OK', 15);
		- expect 'OK' or fails
		- 15 sec cache
				 
		$r = GetUrl('https://host/img.png', 3600);
		- binary content (images, pdf, ...) is cached too (base64 in cache file)
		- $r['type'] holds the Content-Type (http only, null if unknown)
		  header('Content-Type: '.($r['type'] ?: 'image/png'));
		  echo $r['data'];

	CACHE FILES
		<md5>_<basename of url path>.cache  e.g. 3f2a..9c_test.php.cache
		(old <md5>.cache files are renamed automatically on first use)

*/

if (!defined('CACHE')) {
    $dc = getenv('CACHE');
    if (strlen($dc)>2) {
	    define('CACHE', getenv('CACHE'));
	}
}
if (!defined('CACHE')) {
    // fallback to hardcoded 
    define('CACHE', __DIR__.'/../c');
}

// Read a cache file; returns ['data','http','type'] or null if missing/corrupt
function _getUrlReadCache($cacheFile) {
    $raw = @file_get_contents($cacheFile);
    if ($raw === false || $raw === '') return null;
    $cached = json_decode($raw, true);
    if (!is_array($cached) || !array_key_exists('data', $cached)) return null;
    $data = $cached['data'];
    if (($cached['enc'] ?? null) === 'b64') {
        $data = base64_decode((string)$data, true);
        if ($data === false) return null;
    }
    return [
        'data' => $data,
        'http' => $cached['http'] ?? null,
        'type' => $cached['type'] ?? null,
    ];
}

// Human readable suffix for cache file names (basename of url path, or host)
function _getUrlCacheName($url) {
    $path = parse_url($url, PHP_URL_PATH);
    $name = is_string($path) ? basename($path) : '';
    if ($name === '' || $name === '/' || $name === '.') {
        $name = (string)parse_url($url, PHP_URL_HOST);
    }
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
    return substr($name, 0, 40);
}

function getUrl( $url, $cacheLifetime = 30, $expected = null, $timeout = 5, $cacheDir = CACHE , $auth = null) {
    // Ensure cache directory exists
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0777, true);
    }

    // Cache key
    $hash      = md5($url . serialize($expected));
    $cacheName = _getUrlCacheName($url);
    $cacheKey  = $hash . ($cacheName !== '' ? '_' . $cacheName : '') . ".cache";
    $cacheFile = $cacheDir . "/" . $cacheKey;

    // Migrate legacy cache file name (<md5>.cache) once
    if (!file_exists($cacheFile)) {
        $legacyFile = $cacheDir . "/" . $hash . ".cache";
        if (file_exists($legacyFile)) {
            @rename($legacyFile, $cacheFile);
        }
    }

    // Cache status
    $hasCache = file_exists($cacheFile);
    $cacheAge = $hasCache ? time() - filemtime($cacheFile) : 0;
    $cached   = $hasCache ? _getUrlReadCache($cacheFile) : null;
    if ($cached === null) {
        // missing or corrupt/empty cache file -> treat as no cache
        $hasCache = false;
        $cacheAge = 0;
    }

    // Valid cache → return normally
    if ($hasCache && $cacheAge <= $cacheLifetime) {
        return [
            'data'      => $cached['data'],
            'error'     => null,
	    'url'	=> $url,
	    'http'      => $cached['http'],
            'cached'    => $cacheAge,
            'cacheFile' => $cacheFile,
            'type'      => $cached['type']
        ];
    }

    // Return cached data but KEEP the error message
    $returnCacheWithError = function($errorMsg, $httpCode) use ($hasCache, $cached, $cacheFile, $cacheAge) {
        if ($hasCache) {
            return [
                'data'      => $cached['data'],
                'error'     => $errorMsg,
//	        'url'       => $url,
                'http'      => $httpCode,
                'cached'    => $cacheAge,
                'cacheFile' => $cacheFile,
                'type'      => $cached['type']
            ];
        }
        return false;
    };

    // ------------------------------------------------------------
    // FETCH (HTTP(S) via cURL OR S3 via s3Get)
    // ------------------------------------------------------------
    $response = null;
    $curlErr  = null;
    $httpCode = null;
    $contentType = null;

    $scheme = parse_url($url, PHP_URL_SCHEME);
    $isS3   = (is_string($scheme) && strtolower($scheme) === 's3');

    if ($isS3) {
        // s3://bucket/key
        $p = parse_url($url);
        $bucket = $p['host'] ?? '';
        $key    = ltrim($p['path'] ?? '', '/');

        if ($bucket === '' || $key === '') {
            // treat as transport-ish error (same behavior as CurlError path)
            $response = false;
            $curlErr  = "S3Error: InvalidS3Url";
            $httpCode = null;
        } else {
            try {
                require_once __DIR__ . '/simpleS3.inc.php';

                // Optional: allow passing cfg via $auth ONLY for s3 calls
                $s3Cfg = is_array($auth) ? $auth : null;

                $s3Res = s3Get($bucket, $key, $s3Cfg);

                // Normalize s3Get response into the same variables getUrl already uses
                if (is_array($s3Res)) {
                    $response = $s3Res['data']   ?? ($s3Res['body'] ?? null);
                    $httpCode = $s3Res['status'] ?? ($s3Res['http'] ?? null);
                    $curlErr  = $s3Res['error']  ?? null;
                } else {
                    // If s3Get ever returns raw string
                    $response = $s3Res;
                    $httpCode = 200;
                    $curlErr  = null;
                }

                // If s3Get gives no status at all, treat it like a curl failure
                if ($httpCode === null) {
                    $response = false;
                    $curlErr  = "S3Error: " . ($curlErr ?: 'UnknownS3Failure');
                }

            } catch (Throwable $e) {
                $response = false;
                $curlErr  = "S3Error: " . $e->getMessage();
                $httpCode = null;
            }
        }

    } else {
        // -------------------------
        // HTTP(S) cURL request (your original code)
        // -------------------------
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        if ($auth) {
            $authorizationHeader = "Authorization: Bearer " . $auth;
            curl_setopt($ch, CURLOPT_HTTPHEADER, array($authorizationHeader));
        }

        $response = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ct = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $contentType = is_string($ct) && $ct !== '' ? $ct : null;
        curl_close($ch);
    }

    // -------------------------
    // FAILURE CASES (unchanged behavior)
    // -------------------------
    if ($response === false) {
        $fallback = $returnCacheWithError("CurlError: $curlErr", null);
        if ($fallback !== false) return $fallback;

        return [
            'data'      => null,
            'error'     => "CurlError: $curlErr",
            'url'       => $url,
            'http'      => null,
            'cached'    => 0,
            'cacheFile' => $cacheFile,
            'type'      => $contentType
        ];
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $fallback = $returnCacheWithError("HttpError: $httpCode", $httpCode);
        if ($fallback !== false) return $fallback;

        return [
            'data'      => $response,
            'error'     => "HttpError: $httpCode",
            'url'       => $url,
            'http'      => $httpCode,
            'cached'    => 0,
            'cacheFile' => $cacheFile,
            'type'      => $contentType
        ];
    }

    if ($expected !== null && is_string($expected)) {
        if (strpos($response, $expected) === false) {
            $fallback = $returnCacheWithError("ExpectedNotFound: '$expected'", $httpCode);
            if ($fallback !== false) return $fallback;

            return [
                'data'      => $response,
                'error'     => "ExpectedNotFound: '$expected'",
                'url'       => $url,
                'http'      => $httpCode,
                'cached'    => 0,
                'cacheFile' => $cacheFile,
                'type'      => $contentType
            ];
        }
    }

    if ($expected !== null && is_callable($expected)) {
        if (!$expected($response)) {
            $fallback = $returnCacheWithError("ExpectedCallbackReturnedFalse", $httpCode);
            if ($fallback !== false) return $fallback;

            return [
                'data'      => $response,
                'error'     => "ExpectedCallbackReturnedFalse",
                'url'       => $url,
                'http'      => $httpCode,
                'cached'    => 0,
                'cacheFile' => $cacheFile,
                'type'      => $contentType
            ];
        }
    }

    // -------------------------
    // SUCCESS → save cache (unchanged behavior)
    // -------------------------
    $isText = function_exists('mb_check_encoding')
        ? mb_check_encoding($response, 'UTF-8')
        : (preg_match('//u', $response) === 1);

    $store = [
        'data' => $isText ? $response : base64_encode($response),
        'http' => $httpCode
    ];
    if (!$isText)              $store['enc']  = 'b64';
    if ($contentType !== null) $store['type'] = $contentType;

    $json = json_encode($store);
    if (is_string($json)) {
        // write to temp file + rename: atomic, and works even if an existing
        // cache file is owned by another user (e.g. created by root via CLI)
        $tmpFile = $cacheFile . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmpFile, $json) !== false) {
            @chmod($tmpFile, 0666);
            if (!@rename($tmpFile, $cacheFile)) {
                @unlink($tmpFile);
            }
        }
    }

    return [
        'data'      => $response,
        'error'     => null,
        'url'       => $url,
        'http'      => $httpCode,
        'cached'    => 0,
        'cacheFile' => $cacheFile,
        'type'      => $contentType
    ];
}
