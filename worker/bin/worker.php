<?php

use Worker\InvoiceJobHandler;
use Worker\MyUctoClient;
use Worker\VideoJobHandler;

/*
 * Pomocný worker Gratulomatu – smyčka na Mac Mini.
 * Úlohy si vyzvedává z API Gratulomatu (pull), takže Mac Mini nepotřebuje veřejnou adresu.
 * Úlohy: invoice, credit_note (MyÚčto), video (ffmpeg – převod videí a hlasu hostů).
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

$api = worker_api($config);
fwrite(STDOUT, date('c').' worker '.WORKER_VERSION.' spuštěn ('.implode(', ', $types).'), server '.$config['gratulomat_url'].PHP_EOL);

while (true) {
    try {
        foreach ($api('GET', '/api/worker/jobs?types='.implode(',', $types))['data'] ?? [] as $job) {
            try {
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
                    default => null, // mp4: doplní fáze Videoprezentace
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
