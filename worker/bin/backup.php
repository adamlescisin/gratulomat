<?php

/**
 * Ruční záloha hned teď (jinak ji worker dělá sám každou noc):
 *   php worker/bin/backup.php
 */

use Worker\BackupJob;

require __DIR__.'/../src/bootstrap.php';

$config = worker_config();
if (empty($config['backup_dir'])) {
    fwrite(STDERR, "V config.php chybí backup_dir (např. '~/GratulomatZaloha').\n");
    exit(1);
}
$dir = worker_expand_path($config['backup_dir']);
$api = worker_api($config);
echo "Záloha do {$dir}\n";
try {
    $r = (new BackupJob($dir, (int) ($config['backup_keep_days'] ?? 30)))->run($api, fn ($l) => print ("  {$l}\n"));
    $api('POST', '/api/worker/backup/report', array_map('strval', $r + ['ok' => '1']));
    printf("✓ hotovo: databáze %.1f MB, %d souborů (%.0f MB), nově staženo %d\n", $r['db_bytes'] / 1048576, $r['files'], $r['files_bytes'] / 1048576, $r['downloaded']);
} catch (Throwable $e) {
    $api('POST', '/api/worker/backup/report', ['ok' => '0', 'error' => mb_substr($e->getMessage(), 0, 300)]);
    fwrite(STDERR, "✗ {$e->getMessage()}\n");
    exit(1);
}
