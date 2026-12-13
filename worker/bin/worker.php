<?php

use Worker\BackupJob;
use Worker\InvoiceJobHandler;
use Worker\Mp4JobHandler;
use Worker\MyUctoClient;
use Worker\VideoJobHandler;

/*
 * Pomocný worker Gratulomatu – smyčka na Mac Mini.
 * Úlohy si vyzvedává z API Gratulomatu (pull), takže Mac Mini nepotřebuje veřejnou adresu.
 * Úlohy: invoice, credit_note (MyÚčto), video (ffmpeg – převod videí a hlasu hostů),
 * mp4 (film z videoprezentace – Chrome + ffmpeg, worker/render).
 */

require __DIR__.'/../src/bootstrap.php';
$config = worker_config();
$once = in_array('--once', $argv, true); // jeden průchod (ruční test, ladění)

$myucto = new MyUctoClient($config['myucto_url'], $config['myucto_token'], $config['myucto_supplier_id']);
$invoices = new InvoiceJobHandler($myucto, $config['consumer_client_address'], $config['branding_profile_id']);

$videos = new VideoJobHandler($config['ffmpeg'] ?? 'ffmpeg', $config['ffprobe'] ?? 'ffprobe');
$types = ['invoice', 'credit_note'];
if (($config['video'] ?? true) && $videos->available()) {
    $types[] = 'video';
} else {
    fwrite(STDERR, date('c')." ffmpeg nenalezen nebo vypnutý – převod videí se přeskakuje (brew install ffmpeg)\n");
}

$films = new Mp4JobHandler($config['node'] ?? 'node', $config['ffmpeg'] ?? 'ffmpeg', $config['ffprobe'] ?? 'ffprobe',
    $config['chrome'] ?? null, (bool) ($config['render_headed'] ?? false), $config['render_codec'] ?? 'h264');
if ($config['mp4'] ?? true) {
    if ($problem = $films->problem()) {
        fwrite(STDERR, date('c')." film MP4 se přeskakuje: {$problem}\n");
    } else {
        $types[] = 'mp4';
    }
}

$backupDir = ($config['backup_dir'] ?? null) ? worker_expand_path($config['backup_dir']) : null;
$backup = $backupDir ? new BackupJob($backupDir, (int) ($config['backup_keep_days'] ?? 30)) : null;

$api = worker_api($config);
fwrite(STDOUT, date('c').' worker '.WORKER_VERSION.' spuštěn ('.implode(', ', $types).'), server '.$config['gratulomat_url']
    .($backupDir ? ", záloha do {$backupDir}" : ', záloha vypnutá').PHP_EOL);

while (true) {
    // noční záloha mimo Hostinger (jednou denně po backup_hour)
    if ($backup && $backup->due((int) ($config['backup_hour'] ?? 3))) {
        try {
            $r = $backup->run($api, fn ($l) => fwrite(STDOUT, date('c')." záloha: {$l}\n"));
            $api('POST', '/api/worker/backup/report', array_map('strval', $r + ['ok' => '1']));
            fwrite(STDOUT, date('c')." záloha hotová\n");
        } catch (Throwable $e) {
            fwrite(STDERR, date('c')." záloha selhala: {$e->getMessage()}\n");
            try {
                $api('POST', '/api/worker/backup/report', ['ok' => '0', 'error' => mb_substr($e->getMessage(), 0, 300)]);
            } catch (Throwable) {
            }
        }
    }
    try {
        foreach ($api('GET', '/api/worker/jobs?types='.implode(',', $types))['data'] ?? [] as $job) {
            try {
                if ($job['type'] === 'mp4') {
                    $zip = tempnam(sys_get_temp_dir(), 'gmpkg');
                    $res = null;
                    $log = fn ($line) => fwrite(STDOUT, date('c')." film {$job['payload']['slug']}: {$line}\n");
                    try {
                        $log('stahuji balíček');
                        $api('GET', $job['payload']['package'], [], $zip, 1800);
                        $res = $films->handle($zip, $log);
                        // po částech – Cloudflare pustí nejvýš 100 MB v jednom požadavku
                        $size = filesize($res['output']);
                        $chunk = ($job['payload']['chunk_mb'] ?? 90) * 1048576;
                        $in = fopen($res['output'], 'rb');
                        for ($i = 0; ! feof($in); $i++) {
                            $data = fread($in, $chunk);
                            if ($data === '' || $data === false) {
                                break;
                            }
                            $part = $res['dir'].'/part';
                            file_put_contents($part, $data);
                            $api('POST', $job['payload']['chunk'], ['index' => (string) $i, 'chunk' => new CURLFile($part, 'application/octet-stream', "part{$i}")], null, 900);
                            $log('nahráno '.round(min($size, ($i + 1) * $chunk) / 1048576).' / '.round($size / 1048576).' MB');
                        }
                        fclose($in);
                        $api('POST', "/api/worker/jobs/{$job['id']}/done", [
                            'bytes' => (string) $size, 'sha256' => hash_file('sha256', $res['output']), 'duration' => (string) ($res['duration'] ?? ''),
                        ], null, 300);
                        $log('hotovo');
                    } finally {
                        @unlink($zip);
                        if ($res) {
                            Mp4JobHandler::cleanup($res['dir']);
                        }
                    }

                    continue;
                }
                if ($job['type'] === 'video') {
                    $src = tempnam(sys_get_temp_dir(), 'gmsrc');
                    $res = null;
                    try {
                        $api('GET', $job['payload']['source'], [], $src, 900);
                        $res = $videos->handle($job['payload'], $src);
                        $fields = ['output' => new CURLFile($res['output'], str_ends_with($res['output'], '.mp4') ? 'video/mp4' : 'audio/mp4', basename($res['output']))];
                        if ($res['poster']) {
                            $fields['poster'] = new CURLFile($res['poster'], 'image/jpeg', 'poster.jpg');
                        }
                        foreach (['duration', 'width', 'height'] as $k) {
                            if ($res[$k] !== null) {
                                $fields[$k] = (string) $res[$k];
                            }
                        }
                        $api('POST', "/api/worker/jobs/{$job['id']}/done", $fields, null, 900);
                        fwrite(STDOUT, date('c')." úloha {$job['id']} (video) hotová: ".round(filesize($res['output']) / 1048576, 1)." MB\n");
                    } finally {
                        @unlink($src);
                        if ($res) {
                            VideoJobHandler::cleanup($res['dir']);
                        }
                    }

                    continue;
                }
                $result = match ($job['type']) {
                    'invoice' => $invoices->handle($job['payload']),
                    'credit_note' => $invoices->handleCreditNote($job['payload']),
                    default => null,
                };
                if ($result === null) {
                    continue;
                }
                $pdf = tempnam(sys_get_temp_dir(), 'gm').'.pdf';
                file_put_contents($pdf, $result['pdf']);
                $api('POST', "/api/worker/jobs/{$job['id']}/done", [
                    'myucto_id' => $result['myucto_id'],
                    'number' => (string) $result['number'],
                    'pdf' => new CURLFile($pdf, 'application/pdf', ($result['number'] ?: 'doklad').'.pdf'),
                ]);
                unlink($pdf);
                fwrite(STDOUT, date('c')." úloha {$job['id']} ({$job['type']}) hotová: doklad {$result['number']}\n");
            } catch (Throwable $e) {
                fwrite(STDERR, date('c')." úloha {$job['id']}: {$e->getMessage()}\n");
                $api('POST', "/api/worker/jobs/{$job['id']}/failed", ['error' => mb_substr($e->getMessage(), 0, 1000)]);
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, date('c')." {$e->getMessage()}\n");
    }
    if ($once) {
        break;
    }
    sleep($config['poll_seconds']);
}
