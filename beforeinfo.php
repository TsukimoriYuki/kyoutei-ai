<?php
/**
 * beforeinfo.php — 公式サイトの直前情報をサーバー側で取得して JSON で返すプロキシ。
 *   ブラウザから公式サイトを直接 fetch できない（CORS）ため、同一オリジンの本PHPを経由する。
 *   index.html と同じフォルダに置くだけで動作（PHPが使えるレンタルサーバーが必要）。
 *
 *   呼び出し例: beforeinfo.php?jcd=12&rno=3&hd=20260531
 *     jcd = レース場コード(1-24)  rno = レース番号(1-12)  hd = 日付(YYYYMMDD)
 *
 *   ※ 公式サイトへの負荷を抑えるため、同一レースは90秒キャッシュします。
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=60');

$jcd = isset($_GET['jcd']) ? intval($_GET['jcd']) : 0;
$rno = isset($_GET['rno']) ? intval($_GET['rno']) : 0;
$hd  = isset($_GET['hd'])  ? preg_replace('/[^0-9]/', '', $_GET['hd']) : '';

if ($jcd < 1 || $jcd > 24 || $rno < 1 || $rno > 12 || strlen($hd) !== 8) {
    echo json_encode(['ok' => false, 'error' => 'invalid params']);
    exit;
}
$jcd2 = str_pad($jcd, 2, '0', STR_PAD_LEFT);

// ---- キャッシュ（90秒）----
$cacheDir  = sys_get_temp_dir() . '/kyotei_cache';
@mkdir($cacheDir, 0777, true);
$cacheFile = "$cacheDir/before_{$hd}_{$jcd2}_{$rno}.json";
if (is_file($cacheFile) && (time() - filemtime($cacheFile) < 90)) {
    echo file_get_contents($cacheFile);
    exit;
}

// ---- 公式ページ取得 ----
$url = "https://www.boatrace.jp/owpc/pc/race/beforeinfo?rno={$rno}&jcd={$jcd2}&hd={$hd}";
$html = fetch_url($url);
if ($html === false || $html === '') {
    echo json_encode(['ok' => false, 'error' => 'fetch failed']);
    exit;
}

// ---- 展示タイム（6艇分）----
// 公式の周回展示タイムは <td rowspan="4">6.51</td> の形で艇番順に6つ並ぶ。
// （選手名セルも rowspan="4" だが中に <a> を含むため数値パターンには一致しない）
preg_match_all('/rowspan="4">\s*(\d+\.\d{2})\s*<\/td>/u', $html, $m);
$ex = array_slice(array_map('floatval', $m[1]), 0, 6);

// ---- 気象 ----
$weather = [];
if (preg_match('/weather1_body"(.{0,1600})/su', $html, $wm)) {
    $t = preg_replace('/<[^>]+>/', ' ', $wm[1]);
    $t = preg_replace('/\s+/', ' ', html_entity_decode($t, ENT_QUOTES, 'UTF-8'));
    if (preg_match('/気温\s*([\d.]+)/u', $t, $x))  $weather['temperature']       = floatval($x[1]);
    if (preg_match('/風速\s*(\d+)/u',   $t, $x))  $weather['wind']              = intval($x[1]);
    if (preg_match('/水温\s*([\d.]+)/u', $t, $x))  $weather['water_temperature'] = floatval($x[1]);
    if (preg_match('/波\s*(\d+)/u',     $t, $x))  $weather['wave']              = intval($x[1]);
    foreach (['晴' => 1, '曇' => 2, '雨' => 3, '雪' => 4, '霧' => 5] as $k => $v) {
        if (mb_strpos($t, $k) !== false) { $weather['weather'] = $v; break; }
    }
}
if (!isset($weather['weather']) && preg_match('/is-weather(\d)/', $html, $x)) {
    $weather['weather'] = intval($x[1]);
}

$out  = [
    'ok'         => count($ex) === 6,
    'fetched_at' => date('H:i'),
    'exhibition' => $ex,        // [艇1, 艇2, ... 艇6] の展示タイム
    'weather'    => $weather,
];
$json = json_encode($out, JSON_UNESCAPED_UNICODE);
@file_put_contents($cacheFile, $json);
echo $json;

/** cURL があれば cURL、無ければ file_get_contents で取得 */
function fetch_url($url) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; KyoteiAI/1.0)',
        ]);
        $res = curl_exec($ch);
        curl_close($ch);
        return $res;
    }
    $ctx = stream_context_create(['http' => [
        'timeout' => 8,
        'header'  => "User-Agent: Mozilla/5.0 (compatible; KyoteiAI/1.0)\r\n",
    ]]);
    return @file_get_contents($url, false, $ctx);
}
