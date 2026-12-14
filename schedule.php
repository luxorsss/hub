<?php
/**
 * EduMuslim Hub — Jadwal & Upload Mandiri (Tanpa AI)
 * Menampilkan antrean publish_queue.json, riwayat publish_history.json,
 * dan form upload/penjadwalan manual ke cron cPanel.
 */

require_once __DIR__ . '/lib_publish.php';
check_auth();

$msg = trim((string)($_GET['msg'] ?? ''));
$err = trim((string)($_GET['err'] ?? ''));

function schedule_sanitize_filename(string $name): string {
    $clean = preg_replace('/[^a-zA-Z0-9._-]/', '-', basename($name));
    return ltrim((string)$clean, '.');
}

function schedule_delete_task_media(array $task, string $batchDate): void {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $batchDate)) {
        return;
    }
    $urls = [];
    if (!empty($task['video_url'])) {
        $urls[] = $task['video_url'];
    }
    if (!empty($task['image_urls']) && is_array($task['image_urls'])) {
        $urls = array_merge($urls, $task['image_urls']);
    }
    $prefix = rtrim(BASE_URL, '/') . '/media/' . $batchDate . '/';
    foreach ($urls as $u) {
        if (strpos((string)$u, $prefix) === 0) {
            $fileName = rawurldecode(substr((string)$u, strlen($prefix)));
            $path = MEDIA_DIR . '/' . $batchDate . '/' . basename($fileName);
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
    $dir = MEDIA_DIR . '/' . $batchDate;
    if (is_dir($dir) && count(glob($dir . '/*') ?: []) === 0) {
        @rmdir($dir);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'retry_task') {
        $bDate = trim((string)($_POST['batch_date'] ?? ''));
        $tKey = trim((string)($_POST['task_key'] ?? ''));
        $queue = hub_load_queue();
        foreach ($queue as $qIdx => $batch) {
            if (($batch['batch_date'] ?? '') === $bDate && isset($batch['tasks'][$tKey])) {
                $queue[$qIdx]['tasks'][$tKey]['status'] = 'scheduled';
                unset($queue[$qIdx]['tasks'][$tKey]['last_error']);
                hub_save_queue($queue);
                header('Location: schedule.php?msg=' . urlencode("Task {$tKey} ({$bDate}) dijadwalkan ulang."));
                exit;
            }
        }
        header('Location: schedule.php?err=' . urlencode('Task tidak ditemukan.'));
        exit;
    }

    if ($action === 'delete_task') {
        $bDate = trim((string)($_POST['batch_date'] ?? ''));
        $tKey = trim((string)($_POST['task_key'] ?? ''));
        $queue = hub_load_queue();
        foreach ($queue as $qIdx => $batch) {
            if (($batch['batch_date'] ?? '') === $bDate && isset($batch['tasks'][$tKey])) {
                schedule_delete_task_media($batch['tasks'][$tKey], $bDate);
                unset($queue[$qIdx]['tasks'][$tKey]);
                if (empty($queue[$qIdx]['tasks'])) {
                    unset($queue[$qIdx]);
                }
                hub_save_queue($queue);
                header('Location: schedule.php?msg=' . urlencode("Task {$tKey} ({$bDate}) dihapus dari antrean."));
                exit;
            }
        }
        header('Location: schedule.php?err=' . urlencode('Task tidak ditemukan.'));
        exit;
    }

    if ($action === 'enqueue_manual') {
        $channel = trim((string)($_POST['channel'] ?? ''));
        $publishRaw = trim((string)($_POST['publish_at'] ?? ''));
        $caption = trim((string)($_POST['caption'] ?? ''));
        $pinnedComment = trim((string)($_POST['pinned_comment'] ?? ''));
        $threadsText = trim((string)($_POST['threads_text'] ?? ''));

        $allowedChannels = ['ig_reels', 'ig_carousel', 'ig_story', 'threads'];
        $ts = strtotime($publishRaw);
        if (!in_array($channel, $allowedChannels, true)) {
            $err = 'Kanal tidak valid.';
        } elseif (!$ts) {
            $err = 'Tanggal & jam tayang wajib diisi.';
        } else {
            $batchDate = date('Y-m-d', $ts);
            $publishAtSql = date('Y-m-d H:i:s', $ts);
            $task = ['status' => 'scheduled', 'publish_at' => $publishAtSql];

            try {
                if ($channel === 'threads') {
                    if ($threadsText === '') {
                        throw new RuntimeException('Isi teks Threads wajib diisi.');
                    }
                    $parts = preg_split('/\R---\R/', $threadsText);
                    $posts = array_values(array_filter(array_map('trim', $parts ?: [])));
                    if (empty($posts)) {
                        throw new RuntimeException('Minimal 1 post Threads wajib diisi.');
                    }
                    $task['posts'] = $posts;
                } else {
                    $files = $_FILES['media'] ?? null;
                    if (!$files || empty($files['name'][0])) {
                        throw new RuntimeException('File media wajib dipilih.');
                    }

                    $uploaded = [];
                    $count = count($files['name']);
                    for ($i = 0; $i < $count; $i++) {
                        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                            throw new RuntimeException('Upload file gagal (kode: ' . ($files['error'][$i] ?? -1) . ').');
                        }
                        $origName = (string)$files['name'][$i];
                        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                        if ($channel === 'ig_reels' && $ext !== 'mp4') {
                            throw new RuntimeException('IG Reels hanya menerima file .mp4.');
                        }
                        if (in_array($channel, ['ig_carousel', 'ig_story'], true) && !in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
                            throw new RuntimeException('Carousel & Story hanya menerima .jpg, .jpeg, atau .png.');
                        }
                        $uploaded[] = [
                            'orig' => $origName,
                            'tmp' => $files['tmp_name'][$i],
                        ];
                    }

                    usort($uploaded, fn($a, $b) => strnatcasecmp($a['orig'], $b['orig']));

                    if ($channel === 'ig_reels' && count($uploaded) !== 1) {
                        throw new RuntimeException('IG Reels harus tepat 1 file video .mp4.');
                    }
                    if ($channel === 'ig_carousel' && (count($uploaded) < 2 || count($uploaded) > 10)) {
                        throw new RuntimeException('IG Carousel harus 2 sampai 10 gambar.');
                    }
                    if ($channel === 'ig_story' && (count($uploaded) < 1 || count($uploaded) > 10)) {
                        throw new RuntimeException('IG Story harus 1 sampai 10 gambar.');
                    }

                    $dir = hub_ensure_media_dir($batchDate);
                    $publicUrls = [];
                    $stamp = time();
                    foreach ($uploaded as $idx => $item) {
                        $savedName = 'manual_' . $stamp . '_' . ($idx + 1) . '_' . schedule_sanitize_filename($item['orig']);
                        $dest = $dir . '/' . $savedName;
                        if (!move_uploaded_file($item['tmp'], $dest)) {
                            throw new RuntimeException('Gagal menyimpan file ke server.');
                        }
                        $publicUrls[] = rtrim(BASE_URL, '/') . '/media/' . $batchDate . '/' . rawurlencode($savedName);
                    }

                    if ($channel === 'ig_reels') {
                        $task['video_url'] = $publicUrls[0];
                        $task['caption'] = $caption;
                        if ($pinnedComment !== '') {
                            $task['pinned_comment'] = $pinnedComment;
                        }
                    } elseif ($channel === 'ig_carousel') {
                        $task['image_urls'] = $publicUrls;
                        $task['caption'] = $caption;
                    } else {
                        $task['image_urls'] = $publicUrls;
                    }
                }

                $queue = hub_load_queue();
                $targetIdx = null;
                foreach ($queue as $idx => $existing) {
                    if (($existing['batch_date'] ?? '') === $batchDate) {
                        $targetIdx = $idx;
                        break;
                    }
                }

                $taskKey = $channel;
                if ($targetIdx !== null) {
                    $existingTasks = $queue[$targetIdx]['tasks'] ?? [];
                    if (isset($existingTasks[$taskKey])) {
                        if ($channel === 'ig_carousel') {
                            $n = 2;
                            while (isset($existingTasks['ig_carousel_' . $n])) {
                                $n++;
                            }
                            $taskKey = 'ig_carousel_' . $n;
                        } else {
                            throw new RuntimeException("Kanal {$channel} sudah ada di antrean tanggal {$batchDate}. Hapus dulu atau pilih tanggal lain.");
                        }
                    }
                    $queue[$targetIdx]['tasks'][$taskKey] = $task;
                } else {
                    $queue[] = [
                        'batch_date' => $batchDate,
                        'hub_ids' => [],
                        'tasks' => [$taskKey => $task],
                        'cleanup_done' => false,
                        'enqueued_at' => date('Y-m-d H:i:s'),
                    ];
                }

                usort($queue, fn($a, $b) => strcmp($a['batch_date'] ?? '', $b['batch_date'] ?? ''));
                hub_save_queue($queue);

                header('Location: schedule.php?msg=' . urlencode("Berhasil dijadwalkan: {$taskKey} pada {$publishAtSql}."));
                exit;
            } catch (Throwable $e) {
                $err = $e->getMessage();
            }
        }
    }
}

$queue = hub_load_queue();
$history = array_reverse(array_slice(hub_read_json_file(HISTORY_FILE, []), -15));
$metaCfg = hub_read_json_file(META_CONFIG_FILE, []);
$igReady = !empty($metaCfg['access_token']) && !empty($metaCfg['instagram_account_id']);
$thReady = !empty($metaCfg['threads_token']);
$defaultPublishAt = date('Y-m-d\T19:00');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Jadwal & Upload Mandiri — EduMuslim Hub</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;600&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #090a0f; --surface: #11131a; --card: #151822; --border: #232738;
            --text: #f0f2f8; --muted: #8b92a8; --primary: #10b981; --danger: #ef4444; --warn: #f59e0b;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background: var(--bg); color: var(--text); padding: 1.5rem; line-height: 1.5; }
        .container { max-width: 1080px; margin: 0 auto; }
        .topbar { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; justify-content: space-between; margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border); }
        .nav-links { display: flex; flex-wrap: wrap; gap: 0.5rem; }
        .nav-link { color: var(--muted); text-decoration: none; font-size: 0.85rem; font-weight: 600; padding: 0.45rem 0.8rem; border-radius: 8px; border: 1px solid var(--border); background: var(--surface); }
        .nav-link.active, .nav-link:hover { color: var(--text); border-color: var(--primary); }
        .status-bar { display: flex; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 1.5rem; font-size: 0.8rem; }
        .pill { padding: 0.35rem 0.75rem; border-radius: 999px; border: 1px solid var(--border); background: var(--surface); font-family: 'JetBrains Mono', monospace; }
        .pill.ok { border-color: rgba(16,185,129,0.5); color: #34d399; }
        .pill.bad { border-color: rgba(239,68,68,0.5); color: #f87171; }
        .alert { padding: 0.9rem 1rem; border-radius: 10px; margin-bottom: 1.25rem; font-size: 0.9rem; font-weight: 600; }
        .alert.ok { background: rgba(16,185,129,0.12); border: 1px solid rgba(16,185,129,0.4); color: #34d399; }
        .alert.err { background: rgba(239,68,68,0.12); border: 1px solid rgba(239,68,68,0.4); color: #f87171; }
        .grid { display: grid; grid-template-columns: 1fr 1.25fr; gap: 1.5rem; align-items: start; }
        @media (max-width: 900px) { .grid { grid-template-columns: 1fr; } }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 1.25rem; }
        .card h2 { font-size: 1.05rem; margin-bottom: 1rem; }
        .form-group { margin-bottom: 1rem; }
        label { display: block; font-size: 0.82rem; font-weight: 700; margin-bottom: 0.4rem; color: var(--muted); }
        input[type="text"], input[type="datetime-local"], input[type="file"], select, textarea {
            width: 100%; padding: 0.7rem 0.8rem; background: var(--surface); border: 1px solid var(--border);
            border-radius: 8px; color: var(--text); font-family: inherit; font-size: 0.9rem;
        }
        textarea { min-height: 110px; resize: vertical; }
        .btn { cursor: pointer; border: none; border-radius: 8px; padding: 0.75rem 1.1rem; font-weight: 700; font-size: 0.9rem; font-family: inherit; }
        .btn-primary { background: var(--primary); color: #042f2e; width: 100%; }
        .btn-sm { padding: 0.35rem 0.65rem; font-size: 0.75rem; border-radius: 6px; }
        .btn-warn { background: rgba(245,158,11,0.18); color: #fbbf24; border: 1px solid rgba(245,158,11,0.4); }
        .btn-danger { background: rgba(239,68,68,0.16); color: #f87171; border: 1px solid rgba(239,68,68,0.4); }
        .batch { border: 1px solid var(--border); border-radius: 10px; padding: 0.9rem; margin-bottom: 0.9rem; background: var(--surface); }
        .batch-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.7rem; font-size: 0.85rem; font-weight: 700; }
        .task { border-top: 1px solid var(--border); padding-top: 0.7rem; margin-top: 0.7rem; }
        .task-top { display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
        .badge { font-family: 'JetBrains Mono', monospace; font-size: 0.72rem; padding: 0.2rem 0.5rem; border-radius: 6px; font-weight: 600; }
        .badge.scheduled { background: rgba(245,158,11,0.15); color: #fbbf24; }
        .badge.published { background: rgba(16,185,129,0.15); color: #34d399; }
        .badge.failed { background: rgba(239,68,68,0.15); color: #f87171; }
        .meta { font-size: 0.78rem; color: var(--muted); margin-top: 0.35rem; word-break: break-word; }
        .actions { display: flex; gap: 0.4rem; margin-top: 0.5rem; }
        .hint { font-size: 0.75rem; color: var(--muted); margin-top: 0.3rem; }
    </style>
</head>
<body>
<div class="container">
    <div class="topbar">
        <div>
            <h1 style="font-size: 1.25rem;">⏰ Jadwal & Upload Mandiri</h1>
            <p class="hint">Konten otomatis dihapus dari server setelah semua task pada tanggal batch selesai terbit.</p>
        </div>
        <div class="nav-links">
            <a href="daily.php" class="nav-link">📅 Jadwal Harian</a>
            <a href="index.php" class="nav-link">📄 Naskah Hub</a>
            <a href="schedule.php" class="nav-link active">⏰ Antrean & Upload</a>
            <a href="create.php" class="nav-link">➕ Tambah Naskah</a>
        </div>
    </div>

    <div class="status-bar">
        <span class="pill <?= $igReady ? 'ok' : 'bad' ?>">IG Token: <?= $igReady ? 'SIAP' : 'BELUM ADA' ?></span>
        <span class="pill <?= $thReady ? 'ok' : 'bad' ?>">Threads Token: <?= $thReady ? 'SIAP' : 'BELUM ADA' ?></span>
        <span class="pill">Server: <?= htmlspecialchars(date('Y-m-d H:i:s')) ?></span>
    </div>

    <?php if ($msg !== ''): ?><div class="alert ok"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
    <?php if ($err !== ''): ?><div class="alert err"><?= htmlspecialchars($err) ?></div><?php endif; ?>

    <div class="grid">
        <div class="card">
            <h2>📤 Upload & Jadwalkan Mandiri</h2>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="enqueue_manual">

                <div class="form-group">
                    <label for="channel">Kanal</label>
                    <select name="channel" id="channel" onchange="toggleFields()">
                        <option value="ig_reels">IG Reels (1 video .mp4)</option>
                        <option value="ig_carousel">IG Carousel (2–10 gambar .png/.jpg)</option>
                        <option value="ig_story">IG Story (1–10 gambar .png/.jpg)</option>
                        <option value="threads">Threads (teks / utas)</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="publish_at">Tanggal & Jam Tayang (WIB)</label>
                    <input type="datetime-local" name="publish_at" id="publish_at" value="<?= htmlspecialchars($defaultPublishAt) ?>" required>
                </div>

                <div class="form-group" id="media-wrap">
                    <label for="media" id="media-label">File Media</label>
                    <input type="file" name="media[]" id="media" multiple accept=".mp4,.png,.jpg,.jpeg">
                    <div class="hint" id="media-hint">Carousel/Story diurutkan sesuai nama file (mis. 01.png, 02.png).</div>
                </div>

                <div class="form-group" id="caption-wrap">
                    <label for="caption">Caption Instagram</label>
                    <textarea name="caption" id="caption" placeholder="Tulis caption..."></textarea>
                </div>

                <div class="form-group" id="pinned-wrap">
                    <label for="pinned_comment">Komentar Pertama / Seeding (opsional)</label>
                    <input type="text" name="pinned_comment" id="pinned_comment" placeholder='Kosongkan untuk default seeding "QILA"'>
                </div>

                <div class="form-group" id="threads-wrap" style="display:none;">
                    <label for="threads_text">Isi Utas Threads</label>
                    <textarea name="threads_text" id="threads_text" placeholder="Post 1&#10;---&#10;Post 2 (pisahkan tiap post dengan --- di baris baru)"></textarea>
                </div>

                <button type="submit" class="btn btn-primary">Jadwalkan ke Antrean Cron</button>
            </form>
        </div>

        <div>
            <div class="card" style="margin-bottom: 1.5rem;">
                <h2>📋 Antrean Terjadwal (<?= count($queue) ?> Batch)</h2>
                <?php if (empty($queue)): ?>
                    <p class="hint">Antrean kosong. Belum ada konten terjadwal.</p>
                <?php else: ?>
                    <?php foreach ($queue as $batch): ?>
                        <?php $bDate = (string)($batch['batch_date'] ?? '-'); ?>
                        <div class="batch">
                            <div class="batch-head">
                                <span>📅 Batch <?= htmlspecialchars($bDate) ?></span>
                                <span class="hint">Masuk: <?= htmlspecialchars((string)($batch['enqueued_at'] ?? '-')) ?></span>
                            </div>
                            <?php foreach (($batch['tasks'] ?? []) as $tKey => $task): ?>
                                <?php $st = (string)($task['status'] ?? 'unknown'); ?>
                                <div class="task">
                                    <div class="task-top">
                                        <strong><?= htmlspecialchars((string)$tKey) ?></strong>
                                        <span class="badge <?= htmlspecialchars($st) ?>"><?= htmlspecialchars(strtoupper($st)) ?></span>
                                    </div>
                                    <div class="meta">Tayang: <?= htmlspecialchars((string)($task['publish_at'] ?? '-')) ?></div>
                                    <?php if (!empty($task['caption'])): ?>
                                        <div class="meta">Caption: <?= htmlspecialchars(mb_strimwidth((string)$task['caption'], 0, 120, '...')) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($task['posts']) && is_array($task['posts'])): ?>
                                        <div class="meta">Utas: <?= count($task['posts']) ?> post — "<?= htmlspecialchars(mb_strimwidth((string)($task['posts'][0] ?? ''), 0, 100, '...')) ?>"</div>
                                    <?php endif; ?>
                                    <?php if (!empty($task['image_urls'])): ?>
                                        <div class="meta">Gambar: <?= count((array)$task['image_urls']) ?> file</div>
                                    <?php elseif (!empty($task['video_url'])): ?>
                                        <div class="meta">Video: <?= htmlspecialchars(basename((string)$task['video_url'])) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($task['last_error'])): ?>
                                        <div class="meta" style="color:#f87171;">Error: <?= htmlspecialchars((string)$task['last_error']) ?></div>
                                    <?php endif; ?>
                                    <div class="actions">
                                        <?php if ($st === 'failed'): ?>
                                            <form method="POST" style="display:inline;">
                                                <input type="hidden" name="action" value="retry_task">
                                                <input type="hidden" name="batch_date" value="<?= htmlspecialchars($bDate) ?>">
                                                <input type="hidden" name="task_key" value="<?= htmlspecialchars((string)$tKey) ?>">
                                                <button type="submit" class="btn btn-sm btn-warn">Retry</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($st !== 'published'): ?>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus task ini dari antrean?');">
                                                <input type="hidden" name="action" value="delete_task">
                                                <input type="hidden" name="batch_date" value="<?= htmlspecialchars($bDate) ?>">
                                                <input type="hidden" name="task_key" value="<?= htmlspecialchars((string)$tKey) ?>">
                                                <button type="submit" class="btn btn-sm btn-danger">Hapus</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="card">
                <h2>✅ Riwayat Selesai (15 Terakhir)</h2>
                <?php if (empty($history)): ?>
                    <p class="hint">Belum ada riwayat publish selesai.</p>
                <?php else: ?>
                    <?php foreach ($history as $h): ?>
                        <div class="batch">
                            <div class="batch-head">
                                <span>Batch <?= htmlspecialchars((string)($h['batch_date'] ?? '-')) ?></span>
                                <span class="hint">Selesai: <?= htmlspecialchars((string)($h['cleaned_at'] ?? '-')) ?></span>
                            </div>
                            <?php foreach (($h['results'] ?? []) as $tKey => $res): ?>
                                <div class="meta">
                                    <strong><?= htmlspecialchars((string)$tKey) ?></strong> — <?= htmlspecialchars((string)($res['published_at'] ?? '-')) ?>
                                    <?php if (!empty($res['result']['permalink'])): ?>
                                        · <a href="<?= htmlspecialchars((string)$res['result']['permalink']) ?>" target="_blank" style="color:#34d399;">Lihat Post ↗</a>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
function toggleFields() {
    const ch = document.getElementById('channel').value;
    const isThreads = ch === 'threads';
    const isReels = ch === 'ig_reels';
    const isStory = ch === 'ig_story';
    document.getElementById('media-wrap').style.display = isThreads ? 'none' : 'block';
    document.getElementById('caption-wrap').style.display = (isThreads || isStory) ? 'none' : 'block';
    document.getElementById('pinned-wrap').style.display = isReels ? 'block' : 'none';
    document.getElementById('threads-wrap').style.display = isThreads ? 'block' : 'none';
    const mediaInput = document.getElementById('media');
    mediaInput.accept = isReels ? '.mp4' : '.png,.jpg,.jpeg';
    mediaInput.multiple = !isReels;
}
toggleFields();
</script>
</body>
</html>
