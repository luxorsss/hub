<?php
/**
 * EduMuslim Hub — Threads Cron Dispatcher
 * Dipanggil cron-job.org atau manual: cek publish_queue.json dulu, lalu fallback ke contents.json terbaru yang belum published.
 */

require_once __DIR__ . '/lib_publish.php';
header('Content-Type: application/json; charset=utf-8');

hub_require_secret();

if (!file_exists(META_CONFIG_FILE)) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'File meta_config.json tidak ditemukan']);
    exit;
}

$metaCfg = hub_read_json_file(META_CONFIG_FILE, []);
$threadsToken = $metaCfg['threads_token'] ?? $_GET['token'] ?? '';
$threadsUserId = $metaCfg['threads_user_id'] ?? $_GET['user_id'] ?? '28929827560015442';

if (empty($threadsToken) || empty($threadsUserId)) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Konfigurasi token Threads belum tersedia']);
    exit;
}

// 1. Prioritaskan task terjadwal di publish_queue.json yang sudah jatuh tempo
$queue = hub_load_queue();
$nowTs = time();
foreach ($queue as $qIdx => $batch) {
    $task = $batch['tasks']['threads'] ?? null;
    if (!$task || ($task['status'] ?? '') !== 'scheduled') {
        continue;
    }
    $publishTs = strtotime($task['publish_at'] ?? '');
    if ($publishTs && $publishTs > $nowTs) {
        continue;
    }
    try {
        $posts = $task['posts'] ?? [];
        $res = hub_publish_threads_posts($posts, $threadsToken, $threadsUserId);
        $queue[$qIdx]['tasks']['threads']['status'] = 'published';
        $queue[$qIdx]['tasks']['threads']['published_at'] = date('Y-m-d H:i:s');
        $queue[$qIdx]['tasks']['threads']['result'] = $res;
        $cleaned = hub_cleanup_batch_if_complete($queue[$qIdx]);
        if ($cleaned) {
            unset($queue[$qIdx]);
        }
        hub_save_queue($queue);

        echo json_encode([
            'status' => 'success',
            'source' => 'publish_queue',
            'cleanup_done' => $cleaned,
            'posts_count' => $res['posts_count'],
            'main_thread_id' => $res['main_thread_id'],
            'thread_url' => $res['thread_url'],
            'published_at' => date('Y-m-d H:i:s'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    } catch (Throwable $e) {
        $queue[$qIdx]['tasks']['threads']['status'] = 'failed';
        $queue[$qIdx]['tasks']['threads']['last_error'] = $e->getMessage();
        hub_save_queue($queue);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit;
    }
}

// 2. Fallback: cari draf Threads terbaru yang BELUM published di contents.json (hindari nyangkut di item lama)
$contents = HubDB::getContents();
$candidates = [];
foreach ($contents as $idx => $c) {
    $channel = strtolower($c['channel'] ?? '');
    $id = strtolower($c['id'] ?? '');
    if ((strpos($channel, 'threads') !== false || strpos($id, 'threads') !== false) && (($c['status'] ?? '') !== 'published')) {
        $candidates[] = ['idx' => $idx, 'item' => $c];
    }
}

if (empty($candidates)) {
    echo json_encode(['status' => 'idle', 'message' => 'Tidak ada draf Threads aktif yang belum terbit.']);
    exit;
}

// Urutkan berdasarkan ID descending (threads-20261207 di atas threads-20261116)
usort($candidates, function ($a, $b) {
    return strcmp($b['item']['id'] ?? '', $a['item']['id'] ?? '');
});

$chosen = $candidates[0];
$itemIndex = $chosen['idx'];
$threadsItem = $chosen['item'];
$posts = hub_extract_threads_posts($threadsItem);

if (empty($posts)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Gagal mengekstrak teks postingan Threads.', 'id' => $threadsItem['id'] ?? null]);
    exit;
}

try {
    $res = hub_publish_threads_posts($posts, $threadsToken, $threadsUserId);
    $threadsItem['status'] = 'published';
    $threadsItem['published_at'] = date('Y-m-d H:i:s');
    $threadsItem['threads_id'] = $res['main_thread_id'];
    $threadsItem['all_thread_ids'] = $res['all_thread_ids'];
    $contents[$itemIndex] = $threadsItem;

    HubDB::saveContents($contents);
    if (file_exists(__DIR__ . '/contents.json')) {
        @file_put_contents(__DIR__ . '/contents.json', json_encode(HubDB::getContents(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    echo json_encode([
        'status' => 'success',
        'source' => 'contents_fallback',
        'id' => $threadsItem['id'] ?? null,
        'posts_count' => $res['posts_count'],
        'main_thread_id' => $res['main_thread_id'],
        'thread_url' => $res['thread_url'],
        'published_at' => $threadsItem['published_at'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'id' => $threadsItem['id'] ?? null, 'message' => $e->getMessage()]);
}
