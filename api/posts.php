<?php
/*
 * Jacky Toons feed API – reads the real posts and reels of the Facebook Page.
 *   api/posts.php?type=page                     -> page name, picture, cover, followers
 *   api/posts.php?type=posts&limit=6[&after=..|&before=..]
 *   api/posts.php?type=reels&limit=12[&after=..|&before=..]
 * Keep this file on the server only: the token must never go into index.html.
 */
const PAGE_ID       = 'YOUR_PAGE_ID';            // Page ID (Page > About > Page transparency)
const ACCESS_TOKEN  = 'YOUR_PAGE_ACCESS_TOKEN';  // long-lived Page access token
const API_VERSION   = 'v21.0';                   // change if Meta retires this version
const CACHE_SECONDS = 600;                       // ask Facebook again every 10 minutes
const CACHE_DIR     = __DIR__ . '/cache';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=120');

function out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (str_starts_with(PAGE_ID, 'YOUR_') || str_starts_with(ACCESS_TOKEN, 'YOUR_')) {
    out(['error' => 'not_configured'], 503);
}

$type   = $_GET['type'] ?? 'posts';
$limit  = max(1, min(30, (int)($_GET['limit'] ?? 9)));
$after  = preg_replace('/[^A-Za-z0-9_\-=]/', '', $_GET['after'] ?? '');
$before = preg_replace('/[^A-Za-z0-9_\-=]/', '', $_GET['before'] ?? '');
if (!in_array($type, ['page', 'posts', 'reels'], true)) out(['error' => 'bad_type'], 400);

@mkdir(CACHE_DIR, 0755, true);
$cacheFile = CACHE_DIR . '/' . md5("$type|$limit|$after|$before") . '.json';
if (is_file($cacheFile) && time() - filemtime($cacheFile) < CACHE_SECONDS) {
    readfile($cacheFile);
    exit;
}

function graph($path, $params) {
    $params['access_token'] = ACCESS_TOKEN;
    $url = 'https://graph.facebook.com/' . API_VERSION . '/' . $path . '?' . http_build_query($params);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode($raw ?: '', true);
    return ($code === 200 && is_array($data) && !isset($data['error'])) ? $data : null;
}
function paging($res) {
    return [
        'next' => isset($res['paging']['next'])     ? ($res['paging']['cursors']['after']  ?? null) : null,
        'prev' => isset($res['paging']['previous']) ? ($res['paging']['cursors']['before'] ?? null) : null,
    ];
}
$page = ['limit' => $limit];
if ($after)  $page['after']  = $after;
if ($before) $page['before'] = $before;

if ($type === 'page') {
    $res = graph(PAGE_ID, ['fields' => 'name,about,followers_count,fan_count,picture.type(large){url},cover{source}']);
    if (!$res) out(['error' => 'facebook_failed'], 502);
    $result = [
        'name'      => $res['name'] ?? '',
        'about'     => $res['about'] ?? '',
        'followers' => $res['followers_count'] ?? $res['fan_count'] ?? 0,
        'picture'   => $res['picture']['data']['url'] ?? '',
        'cover'     => $res['cover']['source'] ?? '',
    ];
}
elseif ($type === 'reels') {
    $full = 'id,description,created_time,permalink_url,picture,length,source,'
          . 'thumbnails{uri,is_preferred},'
          . 'reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0)';
    $res = graph(PAGE_ID . '/video_reels', $page + ['fields' => $full])
        ?? graph(PAGE_ID . '/video_reels', $page + ['fields' => 'id,description,created_time,permalink_url,picture,length,thumbnails{uri,is_preferred}']);
    if (!$res) out(['error' => 'facebook_failed'], 502);
    $items = [];
    foreach ($res['data'] ?? [] as $v) {
        $thumb = $v['picture'] ?? '';
        foreach ($v['thumbnails']['data'] ?? [] as $t) {
            if (!empty($t['is_preferred'])) { $thumb = $t['uri']; break; }
            if (!$thumb) $thumb = $t['uri'];
        }
        $items[] = [
            'id'        => $v['id'],
            'text'      => $v['description'] ?? '',
            'time'      => $v['created_time'] ?? null,
            'link'      => isset($v['permalink_url']) ? 'https://www.facebook.com' . preg_replace('#^https?://(www\.)?facebook\.com#', '', $v['permalink_url']) : 'https://www.facebook.com/reel/' . $v['id'],
            'thumb'     => $thumb,
            'video'     => $v['source'] ?? '',
            'length'    => isset($v['length']) ? (float)$v['length'] : null,
            'reactions' => $v['reactions']['summary']['total_count'] ?? null,
            'comments'  => $v['comments']['summary']['total_count'] ?? null,
        ];
    }
    $result = ['items' => $items] + paging($res);
}
else { // posts (reels are shown in their own tab, so they are skipped here)
    $fields = 'id,message,created_time,permalink_url,full_picture,'
            . 'attachments{media_type,type,media,subattachments.limit(4){media}},'
            . 'reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0),shares';
    $res = graph(PAGE_ID . '/posts', $page + ['fields' => $fields]);
    if (!$res) out(['error' => 'facebook_failed'], 502);
    $items = [];
    foreach ($res['data'] ?? [] as $p) {
        $att  = $p['attachments']['data'][0] ?? [];
        $kind = strtolower(($att['media_type'] ?? '') . ' ' . ($att['type'] ?? ''));
        if (str_contains($kind, 'video') || str_contains($kind, 'reel')) continue;
        $images = [];
        foreach ($att['subattachments']['data'] ?? [] as $s) {
            if (!empty($s['media']['image']['src'])) $images[] = $s['media']['image']['src'];
        }
        if (!$images && !empty($p['full_picture'])) $images[] = $p['full_picture'];
        $items[] = [
            'id'        => $p['id'],
            'text'      => $p['message'] ?? '',
            'time'      => $p['created_time'] ?? null,
            'link'      => $p['permalink_url'] ?? 'https://www.facebook.com/' . $p['id'],
            'images'    => $images,
            'reactions' => $p['reactions']['summary']['total_count'] ?? 0,
            'comments'  => $p['comments']['summary']['total_count'] ?? 0,
            'shares'    => $p['shares']['count'] ?? 0,
        ];
    }
    $result = ['items' => $items] + paging($res);
}

$json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
@file_put_contents($cacheFile, $json, LOCK_EX);
echo $json;
