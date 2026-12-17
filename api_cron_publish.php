<?php
/**
 * EduMuslim Hub — Unified Multi-Channel Cron Dispatcher
 * Dipanggil cron-job.org tiap 5-10 menit.
 * Menjalankan task yang jatuh tempo (threads, ig_reels, ig_story, youtube_comment),
 * lalu menghapus seluruh draft & media sementara jika seluruh kanal batch selesai.
 */

require_once __DIR__ . '/lib_publish.php';
header('Content-Type: application/json; charset=utf-8');

hub_require_secret();
@set_time_limit(240);
ignore_user_abort(true);

$lockFp = fopen(DATA_DIR . '/cron_publish.lock', 'c');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo json_encode([
        'status' => 'busy',
        'message' => 'Cron run sebelumnya masih berjalan',
        'server_time' => date('Y-m-d H:i:s'),
    ]);
    exit;
}

if (stripos($_SERVER['HTTP_USER_AGENT'] ?? '', 'cron-job') !== false || !empty($_GET['async'])) {
    $ack = json_encode([
        'status' => 'accepted',
        'message' => 'Cron berjalan di background',
        'server_time' => date('Y-m-d H:i:s'),
    ]);
    header('Connection: close');
    header('Content-Length: ' . strlen($ack));
    echo $ack;
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        flush();
    }
}

register_shutdown_function(function () use ($lockFp) {
    if ($lockFp) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
});

$retryBatch = trim((string)($_GET['retry_batch'] ?? ''));
$queue = hub_load_queue();

if ($retryBatch !== '') {
    foreach ($queue as $qIdx => $batch) {
        if (($batch['batch_date'] ?? '') === $retryBatch && !empty($batch['tasks'])) {
            foreach ($batch['tasks'] as $tKey => $tVal) {
                if (($tVal['status'] ?? '') === 'failed') {
                    $queue[$qIdx]['tasks'][$tKey]['status'] = 'scheduled';
                }
            }
        }
    }
    hub_save_queue($queue);
}

if (empty($queue)) {
    echo json_encode([
        'status' => 'idle',
        'message' => 'Antrean publish kosong',
        'server_time' => date('Y-m-d H:i:s'),
    ]);
    exit;
}

$metaCfg = hub_read_json_file(META_CONFIG_FILE, []);
$nowTs = time();
$executed = [];

foreach ($queue as $qIdx => $batch) {
    if (!empty($batch['cleanup_done']) || empty($batch['tasks']) || !is_array($batch['tasks'])) {
        continue;
    }

    foreach ($batch['tasks'] as $taskName => $task) {
        if (($task['status'] ?? '') !== 'scheduled') {
            continue;
        }
        $publishTs = strtotime((string)($task['publish_at'] ?? ''));
        if ($publishTs && $publishTs > $nowTs) {
            continue;
        }

        try {
            if ($taskName === 'threads' || strpos($taskName, 'threads_') === 0) {
                $thToken = $metaCfg['threads_token'] ?? '';
                $thUserId = $metaCfg['threads_user_id'] ?? '28929827560015442';
                if (!$thToken) {
                    throw new RuntimeException('threads_token belum ada di meta_config.json');
                }
                $res = hub_publish_threads_task($task, $thToken, $thUserId);
            } elseif ($taskName === 'ig_reels') {
                $res = hub_publish_ig_reels($task, $metaCfg);
            } elseif ($taskName === 'ig_story') {
                $res = hub_publish_ig_story_images($task, $metaCfg);
            } elseif (strpos($taskName, 'ig_carousel') === 0) {
                $res = hub_publish_ig_carousel($task, $metaCfg);
            } elseif ($taskName === 'youtube_comment') {
                $res = hub_publish_youtube_comment($task);
            } else {
                throw new RuntimeException("Jenis task tidak dikenal: $taskName");
            }

            $queue[$qIdx]['tasks'][$taskName]['status'] = 'published';
            $queue[$qIdx]['tasks'][$taskName]['published_at'] = date('Y-m-d H:i:s');
            $queue[$qIdx]['tasks'][$taskName]['result'] = $res;
            unset($queue[$qIdx]['tasks'][$taskName]['last_error']);

            $executed[] = [
                'batch_date' => $batch['batch_date'] ?? '',
                'task' => $taskName,
                'status' => 'published',
                'result' => $res,
            ];
        } catch (Throwable $e) {
            // Jika YouTube masih private saat tepat jam tayang, biarkan tetap scheduled agar dicoba ulang 5 menit lagi
            $msg = $e->getMessage();
            $isTransientYt = ($taskName === 'youtube_comment' && stripos($msg, 'belum public') !== false);
            $queue[$qIdx]['tasks'][$taskName]['status'] = $isTransientYt ? 'scheduled' : 'failed';
            $queue[$qIdx]['tasks'][$taskName]['last_error'] = $msg;
            $queue[$qIdx]['tasks'][$taskName]['last_attempt_at'] = date('Y-m-d H:i:s');

            $executed[] = [
                'batch_date' => $batch['batch_date'] ?? '',
                'task' => $taskName,
                'status' => $queue[$qIdx]['tasks'][$taskName]['status'],
                'error' => $msg,
            ];
        }

        // Simpan progres setiap task supaya tidak terjadi double-post jika eksekusi berikutnya timeout
        hub_save_queue($queue);
    }

    $cleaned = hub_cleanup_batch_if_complete($queue[$qIdx]);
    if ($cleaned) {
        unset($queue[$qIdx]);
        hub_save_queue($queue);
    }
}

echo json_encode([
    'status' => empty($executed) ? 'idle' : 'processed',
    'server_time' => date('Y-m-d H:i:s'),
    'executed' => $executed,
    'remaining_batches' => count($queue),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
