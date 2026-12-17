<?php
/**
 * EduMuslim Hub — Shared Publishing, Queue & Cleanup Helpers
 * Dipakai oleh api_cron_threads.php, api_cron_publish.php, dan api_stage_upload.php.
 */

require_once __DIR__ . '/config.php';

define('MEDIA_DIR', __DIR__ . '/media');
define('QUEUE_FILE', DATA_DIR . '/publish_queue.json');
define('HISTORY_FILE', DATA_DIR . '/publish_history.json');
define('META_CONFIG_FILE', DATA_DIR . '/meta_config.json');
define('YT_TOKEN_FILE', DATA_DIR . '/youtube_token.json');

function hub_require_secret(): void {
    $secret = $_GET['secret'] ?? $_GET['pin'] ?? $_POST['secret'] ?? $_SERVER['HTTP_X_HUB_SECRET'] ?? '';
    if (!hash_equals(DEFAULT_PIN, (string)$secret)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'PIN / Secret tidak valid']);
        exit;
    }
}

function hub_ensure_media_dir(string $batchDate): string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $batchDate)) {
        throw new InvalidArgumentException('Format batch_date harus YYYY-MM-DD');
    }
    if (!is_dir(MEDIA_DIR)) {
        mkdir(MEDIA_DIR, 0755, true);
    }
    $htaccess = MEDIA_DIR . '/.htaccess';
    if (!file_exists($htaccess)) {
        file_put_contents($htaccess, "Options -Indexes\n<FilesMatch \"\\.php$\">\n    Require all denied\n</FilesMatch>\n");
    }
    $dir = MEDIA_DIR . '/' . $batchDate;
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function hub_read_json_file(string $path, array $default = []): array {
    if (!file_exists($path)) {
        return $default;
    }
    $data = json_decode(file_get_contents($path), true);
    return is_array($data) ? $data : $default;
}

function hub_write_json_file(string $path, array $data): void {
    $tmp = $path . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    rename($tmp, $path);
}

function hub_load_queue(): array {
    return hub_read_json_file(QUEUE_FILE, []);
}

function hub_save_queue(array $queue): void {
    hub_write_json_file(QUEUE_FILE, array_values($queue));
}

function hub_http_request(string $method, string $url, array $params = [], array $headers = [], int $timeout = 30): array {
    $ch = curl_init();
    if ($method === 'GET' && !empty($params)) {
        $sep = (strpos($url, '?') === false) ? '?' : '&';
        $url .= $sep . http_build_query($params);
    }
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if (in_array('Content-Type: application/json', $headers, true)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params, JSON_UNESCAPED_UNICODE));
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        }
    }
    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [
        'code' => $code,
        'error' => $err,
        'data' => json_decode((string)$raw, true),
        'raw' => $raw,
    ];
}

function hub_extract_threads_posts(array $item): array {
    $posts = [];
    if (!empty($item['posts']) && is_array($item['posts'])) {
        foreach ($item['posts'] as $p) {
            $body = trim((string)($p['content'] ?? $p['body'] ?? ''));
            if ($body !== '') {
                $posts[] = $body;
            }
        }
    }
    if (empty($posts) && !empty($item['raw_markdown'])) {
        if (preg_match_all('/###\s*\[?Post\s*\d+\]?[^\n]*\n+([\s\S]*?)(?=(?:###\s*\[?Post|\Z|---))/i', $item['raw_markdown'], $m)) {
            foreach ($m[1] as $postBody) {
                $clean = trim($postBody);
                if ($clean !== '') {
                    $posts[] = $clean;
                }
            }
        }
    }
    if (empty($posts)) {
        $fallback = trim((string)($item['hook'] ?? $item['title'] ?? ''));
        if ($fallback !== '') {
            $posts[] = $fallback;
        }
    }
    return $posts;
}

function hub_publish_threads_task(array $task, string $token, string $userId): array {
    $imageUrls = array_values(array_filter($task['image_urls'] ?? []));
    $caption = trim((string)($task['caption'] ?? ''));

    if (!empty($imageUrls)) {
        if (mb_strlen($caption, 'UTF-8') > 500) {
            throw new RuntimeException('Caption Threads Carousel melebihi batas 500 karakter');
        }
        if (count($imageUrls) === 1) {
            $createRes = hub_http_request('POST', "https://graph.threads.net/v1.0/{$userId}/threads", [
                'media_type' => 'IMAGE',
                'image_url' => $imageUrls[0],
                'text' => $caption,
                'access_token' => $token,
            ], [], 25);
            $creationId = $createRes['data']['id'] ?? null;
            if (!$creationId) {
                throw new RuntimeException('Gagal membuat container Threads IMAGE: ' . ($createRes['raw'] ?: $createRes['error']));
            }
        } else {
            $itemIds = [];
            foreach ($imageUrls as $idx => $imgUrl) {
                $itemRes = hub_http_request('POST', "https://graph.threads.net/v1.0/{$userId}/threads", [
                    'media_type' => 'IMAGE',
                    'image_url' => $imgUrl,
                    'is_carousel_item' => 'true',
                    'access_token' => $token,
                ], [], 25);
                $itemId = $itemRes['data']['id'] ?? null;
                if (!$itemId) {
                    throw new RuntimeException('Gagal membuat item Carousel Threads #' . ($idx + 1) . ': ' . ($itemRes['raw'] ?: $itemRes['error']));
                }
                $itemIds[] = $itemId;
                sleep(1);
            }
            $createRes = hub_http_request('POST', "https://graph.threads.net/v1.0/{$userId}/threads", [
                'media_type' => 'CAROUSEL',
                'children' => implode(',', $itemIds),
                'text' => $caption,
                'access_token' => $token,
            ], [], 25);
            $creationId = $createRes['data']['id'] ?? null;
            if (!$creationId) {
                throw new RuntimeException('Gagal membuat container Threads CAROUSEL: ' . ($createRes['raw'] ?: $createRes['error']));
            }
        }
        sleep(3);
        $pubRes = hub_http_request('POST', "https://graph.threads.net/v1.0/{$userId}/threads_publish", [
            'creation_id' => $creationId,
            'access_token' => $token,
        ], [], 25);
        $threadId = $pubRes['data']['id'] ?? null;
        if (!$threadId) {
            throw new RuntimeException('Gagal publish Threads Carousel/Image: ' . ($pubRes['raw'] ?: $pubRes['error']));
        }
        return [
            'posts_count' => 1,
            'images_count' => count($imageUrls),
            'main_thread_id' => $threadId,
            'thread_url' => 'https://www.threads.net/@edumuslimin/post/' . $threadId,
        ];
    }

    return hub_publish_threads_posts($task['posts'] ?? [], $token, $userId);
}

function hub_publish_threads_posts(array $posts, string $token, string $userId): array {
    if (empty($posts)) {
        throw new RuntimeException('Daftar postingan Threads kosong');
    }
    foreach ($posts as $idx => $text) {
        $len = mb_strlen((string)$text, 'UTF-8');
        if ($len > 500) {
            throw new RuntimeException('Post Threads #' . ($idx + 1) . " melebihi batas 500 karakter ({$len} karakter)");
        }
    }
    $publishedIds = [];
    $parentId = null;

    foreach ($posts as $idx => $text) {
        $createParams = [
            'media_type' => 'TEXT',
            'text' => $text,
            'access_token' => $token,
        ];
        if ($parentId) {
            $createParams['reply_to_id'] = $parentId;
        }
        $createRes = hub_http_request('POST', "https://graph.threads.net/v1.0/{$userId}/threads", $createParams, [], 25);
        $creationId = $createRes['data']['id'] ?? null;
        if (!$creationId) {
            throw new RuntimeException('Gagal membuat container Threads #' . ($idx + 1) . ': ' . ($createRes['raw'] ?: $createRes['error']));
        }

        sleep(2);

        $pubRes = hub_http_request('POST', "https://graph.threads.net/v1.0/{$userId}/threads_publish", [
            'creation_id' => $creationId,
            'access_token' => $token,
        ], [], 25);
        $threadId = $pubRes['data']['id'] ?? null;
        if (!$threadId) {
            throw new RuntimeException('Gagal publish Threads #' . ($idx + 1) . ': ' . ($pubRes['raw'] ?: $pubRes['error']));
        }
        $publishedIds[] = $threadId;
        $parentId = $threadId;
        sleep(2);
    }

    return [
        'posts_count' => count($publishedIds),
        'main_thread_id' => $publishedIds[0],
        'all_thread_ids' => $publishedIds,
        'thread_url' => 'https://www.threads.net/@edumuslimin/post/' . $publishedIds[0],
    ];
}

function hub_wait_ig_container(string $containerId, string $token, int $maxWaitSec = 150): void {
    $start = time();
    while ((time() - $start) < $maxWaitSec) {
        sleep(4);
        $res = hub_http_request('GET', "https://graph.facebook.com/v22.0/{$containerId}", [
            'fields' => 'status_code,status',
            'access_token' => $token,
        ], [], 15);
        $code = $res['data']['status_code'] ?? '';
        if ($code === 'FINISHED') {
            return;
        }
        if ($code === 'ERROR' || $code === 'EXPIRED') {
            throw new RuntimeException('Transcode Meta IG gagal: ' . ($res['raw'] ?: $res['error']));
        }
    }
    throw new RuntimeException("Timeout menunggu container Meta IG ({$maxWaitSec}s)");
}

function hub_publish_ig_reels(array $task, array $metaCfg): array {
    $token = $metaCfg['access_token'] ?? '';
    $igId = $metaCfg['instagram_account_id'] ?? '';
    if (!$token || !$igId) {
        throw new RuntimeException('Konfigurasi Meta IG belum lengkap');
    }
    $videoUrl = $task['video_url'] ?? '';
    if (!$videoUrl) {
        throw new RuntimeException('video_url IG Reels kosong');
    }

    $params = [
        'media_type' => 'REELS',
        'video_url' => $videoUrl,
        'caption' => (string)($task['caption'] ?? ''),
        'share_to_feed' => 'true',
        'access_token' => $token,
    ];
    if (!empty($task['cover_url'])) {
        $params['cover_url'] = $task['cover_url'];
    }

    $createRes = hub_http_request('POST', "https://graph.facebook.com/v22.0/{$igId}/media", $params, [], 30);
    $containerId = $createRes['data']['id'] ?? null;
    if (!$containerId) {
        throw new RuntimeException('Gagal buat container Reels: ' . ($createRes['raw'] ?: $createRes['error']));
    }

    hub_wait_ig_container($containerId, $token, 150);
    sleep(2);

    $pubRes = hub_http_request('POST', "https://graph.facebook.com/v22.0/{$igId}/media_publish", [
        'creation_id' => $containerId,
        'access_token' => $token,
    ], [], 30);
    $mediaId = $pubRes['data']['id'] ?? null;
    if (!$mediaId) {
        throw new RuntimeException('Gagal publish Reels: ' . ($pubRes['raw'] ?: $pubRes['error']));
    }

    // ERR-069: Kirim komentar perdana sesuai naskah apa adanya (jangan timpa paksa dengan CTA Qila untuk Reels pure sharing)
    $pinned = trim((string)($task['pinned_comment'] ?? ''));
    $cmtId = null;
    $cmtErr = null;
    if ($pinned !== '') {
        $cmtRes = hub_http_request('POST', "https://graph.facebook.com/v22.0/{$mediaId}/comments", [
            'message' => $pinned,
            'access_token' => $token,
        ], [], 20);
        $cmtId = $cmtRes['data']['id'] ?? null;
        $cmtErr = empty($cmtId) ? ($cmtRes['raw'] ?: $cmtRes['error']) : null;
    }

    return [
        'media_id' => $mediaId,
        'comment_id' => $cmtId,
        'comment_error' => $cmtErr,
    ];
}

function hub_publish_ig_story_images(array $task, array $metaCfg): array {
    $token = $metaCfg['access_token'] ?? '';
    $igId = $metaCfg['instagram_account_id'] ?? '';
    if (!$token || !$igId) {
        throw new RuntimeException('Konfigurasi Meta IG belum lengkap');
    }
    $imageUrls = $task['image_urls'] ?? [];
    if (empty($imageUrls) && !empty($task['image_url'])) {
        $imageUrls = [$task['image_url']];
    }
    if (empty($imageUrls)) {
        throw new RuntimeException('image_urls IG Story kosong');
    }

    $mediaIds = [];
    foreach ($imageUrls as $idx => $imgUrl) {
        $createRes = hub_http_request('POST', "https://graph.facebook.com/v22.0/{$igId}/media", [
            'media_type' => 'STORIES',
            'image_url' => $imgUrl,
            'access_token' => $token,
        ], [], 30);
        $containerId = $createRes['data']['id'] ?? null;
        if (!$containerId) {
            throw new RuntimeException('Gagal buat container Story #' . ($idx + 1) . ': ' . ($createRes['raw'] ?: $createRes['error']));
        }
        hub_wait_ig_container($containerId, $token, 90);
        sleep(2);

        $pubRes = hub_http_request('POST', "https://graph.facebook.com/v22.0/{$igId}/media_publish", [
            'creation_id' => $containerId,
            'access_token' => $token,
        ], [], 30);
        $mediaId = $pubRes['data']['id'] ?? null;
        if (!$mediaId) {
            throw new RuntimeException('Gagal publish Story #' . ($idx + 1) . ': ' . ($pubRes['raw'] ?: $pubRes['error']));
        }
        $mediaIds[] = $mediaId;
        sleep(2);
    }

    return [
        'slides_count' => count($mediaIds),
        'media_ids' => $mediaIds,
    ];
}

function hub_publish_ig_carousel(array $task, array $metaCfg): array {
    $token = $metaCfg['access_token'] ?? '';
    $igId = $metaCfg['instagram_account_id'] ?? '';
    if (!$token || !$igId) {
        throw new RuntimeException('Konfigurasi Meta IG belum lengkap');
    }
    $imageUrls = $task['image_urls'] ?? [];
    if (count($imageUrls) < 2) {
        throw new RuntimeException('image_urls IG Carousel minimal 2 gambar');
    }

    $childIds = [];
    foreach ($imageUrls as $idx => $imgUrl) {
        $createRes = hub_http_request('POST', "https://graph.facebook.com/v22.0/{$igId}/media", [
            'image_url' => $imgUrl,
            'is_carousel_item' => 'true',
            'access_token' => $token,
        ], [], 30);
        $childId = $createRes['data']['id'] ?? null;
        if (!$childId) {
            throw new RuntimeException('Gagal buat container Carousel #' . ($idx + 1) . ': ' . ($createRes['raw'] ?: $createRes['error']));
        }
        hub_wait_ig_container($childId, $token, 90);
        $childIds[] = $childId;
    }

    $parentRes = hub_http_request('POST', "https://graph.facebook.com/v22.0/{$igId}/media", [
        'media_type' => 'CAROUSEL',
        'children' => implode(',', $childIds),
        'caption' => (string)($task['caption'] ?? ''),
        'access_token' => $token,
    ], [], 30);
    $parentId = $parentRes['data']['id'] ?? null;
    if (!$parentId) {
        throw new RuntimeException('Gagal buat container parent Carousel: ' . ($parentRes['raw'] ?: $parentRes['error']));
    }
    hub_wait_ig_container($parentId, $token, 90);
    sleep(2);

    $pubRes = hub_http_request('POST', "https://graph.facebook.com/v22.0/{$igId}/media_publish", [
        'creation_id' => $parentId,
        'access_token' => $token,
    ], [], 30);
    $mediaId = $pubRes['data']['id'] ?? null;
    if (!$mediaId) {
        throw new RuntimeException('Gagal publish Carousel: ' . ($pubRes['raw'] ?: $pubRes['error']));
    }

    $permRes = hub_http_request('GET', "https://graph.facebook.com/v22.0/{$mediaId}", [
        'fields' => 'permalink',
        'access_token' => $token,
    ], [], 15);

    return [
        'media_id' => $mediaId,
        'permalink' => $permRes['data']['permalink'] ?? null,
        'slides_count' => count($childIds),
    ];
}

function hub_refresh_youtube_access_token(): string {
    $ytCfg = hub_read_json_file(YT_TOKEN_FILE, []);
    $refreshToken = $ytCfg['refresh_token'] ?? '';
    $clientId = $ytCfg['client_id'] ?? '';
    $clientSecret = $ytCfg['client_secret'] ?? '';
    $tokenUri = $ytCfg['token_uri'] ?? 'https://oauth2.googleapis.com/token';

    if (!$refreshToken || !$clientId || !$clientSecret) {
        throw new RuntimeException('Token OAuth YouTube di server belum lengkap');
    }

    $res = hub_http_request('POST', $tokenUri, [
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'refresh_token' => $refreshToken,
        'grant_type' => 'refresh_token',
    ], [], 20);

    $accessToken = $res['data']['access_token'] ?? '';
    if (!$accessToken) {
        throw new RuntimeException('Gagal refresh access token YouTube: ' . ($res['raw'] ?: $res['error']));
    }
    $ytCfg['token'] = $accessToken;
    hub_write_json_file(YT_TOKEN_FILE, $ytCfg);
    return $accessToken;
}

function hub_publish_youtube_comment(array $task): array {
    $videoId = trim((string)($task['video_id'] ?? ''));
    $commentText = trim((string)($task['comment_text'] ?? ''));
    if ($videoId === '' || $commentText === '') {
        throw new RuntimeException('video_id atau comment_text YouTube kosong');
    }

    $accessToken = hub_refresh_youtube_access_token();
    $headers = ['Authorization: Bearer ' . $accessToken];

    // Pastikan video sudah public agar API komentar tidak ditolak
    $statusRes = hub_http_request('GET', 'https://www.googleapis.com/youtube/v3/videos', [
        'part' => 'status',
        'id' => $videoId,
    ], $headers, 15);
    $privacy = $statusRes['data']['items'][0]['status']['privacyStatus'] ?? '';
    if ($privacy !== 'public') {
        throw new RuntimeException("Video YouTube {$videoId} belum public (status: " . ($privacy ?: 'unknown') . "), tunda ke run cron berikutnya");
    }

    $cmtRes = hub_http_request('POST', 'https://www.googleapis.com/youtube/v3/commentThreads?part=snippet', [
        'snippet' => [
            'videoId' => $videoId,
            'topLevelComment' => [
                'snippet' => [
                    'textOriginal' => $commentText,
                ],
            ],
        ],
    ], ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'], 20);

    $commentId = $cmtRes['data']['id'] ?? null;
    if (!$commentId) {
        throw new RuntimeException('Gagal kirim komentar YouTube: ' . ($cmtRes['raw'] ?: $cmtRes['error']));
    }

    return [
        'video_id' => $videoId,
        'comment_id' => $commentId,
    ];
}

function hub_cleanup_batch_if_complete(array &$batch): bool {
    $tasks = $batch['tasks'] ?? [];
    if (empty($tasks)) {
        return false;
    }
    foreach ($tasks as $t) {
        if (($t['status'] ?? '') !== 'published') {
            return false;
        }
    }

    // 1. Hapus seluruh draft batch dari contents.json (dan catat tombstone agar tidak hidup balik)
    foreach (($batch['hub_ids'] ?? []) as $hid) {
        HubDB::deleteContent($hid);
    }

    // Sinkronisasi salinan root contents.json jika ada
    $contents = HubDB::getContents();
    if (file_exists(__DIR__ . '/contents.json')) {
        file_put_contents(__DIR__ . '/contents.json', json_encode($contents, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    // 2. Hapus seluruh file media sementara milik batch ini
    $batchDate = $batch['batch_date'] ?? '';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $batchDate)) {
        $dir = MEDIA_DIR . '/' . $batchDate;
        if (is_dir($dir)) {
            $files = glob($dir . '/*');
            if ($files) {
                foreach ($files as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
            }
            @rmdir($dir);
        }
    }

    // 3. Catat ringkasan ke publish_history.json dan tandai cleanup selesai
    $batch['cleanup_done'] = true;
    $batch['cleaned_at'] = date('Y-m-d H:i:s');

    $history = hub_read_json_file(HISTORY_FILE, []);
    $history[] = [
        'batch_date' => $batchDate,
        'hub_ids' => $batch['hub_ids'] ?? [],
        'cleaned_at' => $batch['cleaned_at'],
        'results' => array_map(function ($t) {
            return [
                'status' => $t['status'] ?? null,
                'published_at' => $t['published_at'] ?? null,
                'result' => $t['result'] ?? null,
            ];
        }, $tasks),
    ];
    // Simpan maks 60 riwayat terakhir agar file tetap ramping
    if (count($history) > 60) {
        $history = array_slice($history, -60);
    }
    hub_write_json_file(HISTORY_FILE, $history);

    return true;
}
