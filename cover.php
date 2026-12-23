<?php
/**
 * MovieList 封面代理
 *
 * 背景：豆瓣图片 CDN（img*.doubanio.com）自 2024 年起强化防盗链——
 * 无 Referer 返回 418「cdn error 001」，第三方域名 Referer 返回 403，
 * 仅豆瓣域名 Referer 返回图片。浏览器 <img> 标签无法自定义 Referer
 * （referrerpolicy 只能控制是否发送，不能指定域名），因此必须由服务端代理。
 *
 * 机制：校验 URL 白名单 → 带豆瓣 Referer 抓取 → 落盘缓存 → 输出图片字节。
 * 缓存按 URL 的 md5 命名，有效期由 days 查询参数指定（默认 90 天，
 * 由插件设置项「封面缓存天数」传入）；缓存目录不可写时自动降级为直连转发。
 *
 * 安全：仅允许 img*.doubanio.com / img*.douban.com 的 /view/photo/ 路径，
 * 杜绝被用作开放代理（SSRF）。
 *
 * @package MovieList
 */

/* ------------------------------ 入参校验 ------------------------------ */

$url = isset($_GET['url']) ? trim($_GET['url']) : '';

/* 缓存天数：由插件设置经 days 参数传入，限定 1-3650 天，缺省/异常回退 90 天 */
$days = isset($_GET['days']) ? intval($_GET['days']) : 0;
$days = ($days >= 1 && $days <= 3650) ? $days : 90;

/* ------------------------------ 白名单校验 ------------------------------ */

$parts = parse_url($url);
$host  = strtolower((string) ($parts['host'] ?? ''));
$path  = (string) ($parts['path'] ?? '');
$scheme = strtolower((string) ($parts['scheme'] ?? ''));

$hostOk = (bool) preg_match('/^img\d+\.(doubanio|douban)\.com$/i', $host);
$pathOk = (strpos($path, '/view/photo/') === 0);
$schemeOk = ('https' === $scheme);

if (!$hostOk || !$pathOk || !$schemeOk) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Invalid cover url');
}

/* ------------------------------ 缓存读取 ------------------------------ */

$cacheDir  = __DIR__ . '/cache/';
$cacheKey  = md5($url);
$cacheFile = $cacheDir . $cacheKey . '.img';
$cacheTtl  = $days * 86400;

$typeMap = [
    'webp' => 'image/webp',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
];
$ext      = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$contentType = $typeMap[$ext] ?? 'application/octet-stream';

$sendHeaders = static function (string $type, int $maxAge, string $etag): void {
    header('Content-Type: ' . $type);
    header('Cache-Control: public, max-age=' . $maxAge);
    header('X-ML-Cover: ' . ($maxAge > 0 ? 'cache' : 'live'));
    header('ETag: "' . $etag . '"');
};

/*
 * ETag 带上缓存文件的修改时间：缓存刷新后 ETag 随之变化，
 * 浏览器旧 ETag 就对不上，从而取到新图。若只用 URL 的 md5，
 * ETag 永远不变，浏览器会一直收到 304，缓存永不更新。
 */
$etag = $cacheKey . '-' . (is_file($cacheFile) ? filemtime($cacheFile) : 0);

/* 304 判断必须在「缓存有效」的前提下，否则过期缓存也会被当成未变化 */
if (is_file($cacheFile) && (time() - filemtime($cacheFile) < $cacheTtl)) {
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH'], '"') === $etag) {
        http_response_code(304);
        exit;
    }
    $sendHeaders($contentType, 86400, $etag);
    readfile($cacheFile);
    exit;
}

/* ------------------------------ 服务端抓取 ------------------------------ */

$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
    . '(KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

$data = false;

if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_REFERER        => 'https://www.douban.com/',
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXFILESIZE    => 5 * 1024 * 1024,
        CURLOPT_HTTPHEADER     => ['Accept: image/webp,image/avif,image/apng,image/*,*/*;q=0.8'],
    ]);
    $data = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    if ($data === false || $code !== 200 || strlen($data) < 100) {
        $data = false;
    } elseif (strpos($type, 'image/') === 0) {
        // 以豆瓣实际返回类型为准，修正 URL 后缀判断偏差
        $contentType = explode(';', $type)[0];
    }
} elseif (function_exists('file_get_contents')) {
    // 无 curl 时的兜底：stream context 同样带豆瓣 Referer
    $ctx = stream_context_create([
        'http' => [
            'header'           => "Referer: https://www.douban.com/\r\nUser-Agent: " . $ua . "\r\n",
            'timeout'          => 20,
            'ignore_errors'    => true,
            'follow_location'  => 0,
        ],
    ]);
    $data = @file_get_contents($url, false, $ctx);
    if ($data === false || strlen($data) < 100 || strpos($data, 'cdn error') !== false) {
        $data = false;
    }
}

if ($data === false) {
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Cover fetch failed');
}

/* ------------------------------ 落盘缓存 ------------------------------ */

if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}
if (is_dir($cacheDir) && is_writable($cacheDir)) {
    $tmp = $cacheFile . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $data, LOCK_EX) !== false) {
        @rename($tmp, $cacheFile);
        clearstatcache(true, $cacheFile);
        /* 新缓存的 mtime 变了，ETag 随之更新，浏览器下次才会取新图 */
        $etag = $cacheKey . '-' . filemtime($cacheFile);
    } else {
        @unlink($tmp);
    }
}

$sendHeaders($contentType, 86400, $etag);
echo $data;
