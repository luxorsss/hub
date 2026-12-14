<?php
/**
 * EduMuslim Hub — Staging Upload & Queue Registration API
 * Menerima upload media (.mp4 / .png) per chunk, sinkronisasi token server, dan pendaftaran antrean cron.
 */

require_once __DIR__ . '/lib_publish.php';
header('Content-Type: application/json; charset=utf-8');

hub_require_secret();

$action = $_POST['action'] ?? $_GET['action'] ?? '';

if ($action === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'status' => 'success',
        'server_time' => date('Y-m-d H:i:s'),
        'queue' => hub_load_queue(),
        'history' => hub_read_json_file(HISTORY_FILE, []),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Hanya menerima request POST']);
    exit;
}

if ($action === 'upload_chunk') {
    $batchDate = trim((string)($_POST['batch_date'] ?? ''));
    $rawName = basename((string)($_POST['file_name'] ?? ''));
    $chunkIndex = (int)($_POST['chunk_index'] ?? -1);
    $totalChunks = (int)($_POST['total_chunks'] ?? 0);

    if (!preg_match('/^[a-zA-Z0-9._-]+\.(mp4|png|jpg|jpeg)$/i', $rawName)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Nama atau ekstensi file tidak diizinkan']);
        exit;
    }
    if ($chunkIndex < 0 || $totalChunks <= 0 || $chunkIndex >= $totalChunks) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Indeks chunk tidak valid']);
        exit;
    }
    if (empty($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
        $errCode = $_FILES['chunk']['error'] ?? -1;
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => "Upload chunk gagal (kode: $errCode)"]);
        exit;
    }

    try {
        $dir = hub_ensure_media_dir($batchDate);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit;
    }

    $partPath = $dir . '/' . $rawName . '.part';
    $finalPath = $dir . '/' . $rawName;
    $chunkBytes = file_get_contents($_FILES['chunk']['tmp_name']);
    if ($chunkBytes === false) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal membaca data chunk']);
        exit;
    }

    $flags = ($chunkIndex === 0) ? LOCK_EX : (FILE_APPEND | LOCK_EX);
    if (file_put_contents($partPath, $chunkBytes, $flags) === false) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal menulis file part di server']);
        exit;
    }

    $completed = false;
    if ($chunkIndex + 1 === $totalChunks) {
        rename($partPath, $finalPath);
        $completed = true;
    }

    $publicUrl = rtrim(BASE_URL, '/') . '/media/' . $batchDate . '/' . rawurlencode($rawName);
    echo json_encode([
        'status' => 'success',
        'chunk_index' => $chunkIndex,
        'total_chunks' => $totalChunks,
        'completed' => $completed,
        'file_name' => $rawName,
        'public_url' => $publicUrl,
        'size_bytes' => $completed && file_exists($finalPath) ? filesize($finalPath) : null,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// Payload JSON untuk enqueue atau sync_credentials
$rawInput = file_get_contents('php://input');
$payload = json_decode($rawInput, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Payload JSON tidak valid']);
    exit;
}

$reqAction = $payload['action'] ?? $action;
if ($reqAction !== 'enqueue') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Aksi tidak dikenal']);
    exit;
}

$batchDate = trim((string)($payload['batch_date'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $batchDate)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'batch_date harus format YYYY-MM-DD']);
    exit;
}

// Opsional: sinkronkan meta_config & youtube_token ke DATA_DIR (.htaccess blocked)
if (!empty($payload['meta_config']) && is_array($payload['meta_config'])) {
    $existingMeta = hub_read_json_file(META_CONFIG_FILE, []);
    hub_write_json_file(META_CONFIG_FILE, array_merge($existingMeta, $payload['meta_config']));
}
if (!empty($payload['youtube_token']) && is_array($payload['youtube_token'])) {
    hub_write_json_file(YT_TOKEN_FILE, $payload['youtube_token']);
}

$tasks = $payload['tasks'] ?? [];
if (!is_array($tasks) || empty($tasks)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Daftar tasks wajib diisi']);
    exit;
}

$batch = [
    'batch_date' => $batchDate,
    'hub_ids' => array_values(array_unique(array_filter((array)($payload['hub_ids'] ?? [])))),
    'tasks' => $tasks,
    'cleanup_done' => false,
    'enqueued_at' => date('Y-m-d H:i:s'),
];

$queue = hub_load_queue();
$replaced = false;
foreach ($queue as $idx => $existing) {
    if (($existing['batch_date'] ?? '') === $batchDate) {
        if (!empty($payload['merge']) && is_array($existing['tasks'] ?? null)) {
            $batch['tasks'] = array_merge($existing['tasks'], $tasks);
            $batch['hub_ids'] = array_values(array_unique(array_merge((array)($existing['hub_ids'] ?? []), $batch['hub_ids'])));
        }
        $queue[$idx] = $batch;
        $replaced = true;
        break;
    }
}
if (!$replaced) {
    $queue[] = $batch;
}
hub_save_queue($queue);

echo json_encode([
    'status' => 'success',
    'message' => 'Batch jadwal berhasil masuk antrean cron',
    'batch_date' => $batchDate,
    'tasks_count' => count($tasks),
    'hub_ids' => $batch['hub_ids'],
    'enqueued_at' => $batch['enqueued_at'],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
