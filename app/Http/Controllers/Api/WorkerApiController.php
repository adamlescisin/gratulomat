<?php

namespace App\Http\Controllers\Api;

use App\Domain\Backup\BackupService;
use App\Domain\Guest\MediaProcessing;
use App\Domain\Show\FilmRender;
use App\Domain\Show\OfflinePackage;
use App\Http\Controllers\Controller;
use App\Mail\InvoiceIssued;
use App\Models\Invoice;
use App\Models\Media;
use App\Models\Setting;
use App\Models\WorkerJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * API pro pomocný worker na Mac Mini (Bearer WORKER_TOKEN). Worker si úlohy vyzvedává (pull),
 * Mac Mini proto nepotřebuje veřejnou adresu a token MyÚčta neopouští Mac Mini.
 */
class WorkerApiController extends Controller
{
    /** Kontrola spojení a heartbeat workeru (bez zamykání úloh). */
    public function ping(Request $request): JsonResponse
    {
        $this->heartbeat($request);

        return response()->json([
            'ok' => true, 'server_time' => now()->toIso8601String(),
            'queued' => WorkerJob::whereIn('status', ['queued', 'failed'])->count(),
            'failed' => WorkerJob::where('status', 'failed')->count(),
        ]);
    }

    private function heartbeat(Request $request): void
    {
        Setting::put('worker_heartbeat', [
            'at' => now()->toIso8601String(),
            'host' => mb_substr((string) $request->header('X-Worker-Host', ''), 0, 60),
            'version' => mb_substr((string) $request->header('X-Worker-Version', ''), 0, 20),
        ]);
    }

    /** Záloha: výpis databáze (gzip), vzniká při stažení. */
    public function backupDatabase(Request $request, BackupService $backup): BinaryFileResponse
    {
        $this->heartbeat($request);
        @set_time_limit(600);
        $file = $backup->dumpDatabase(sys_get_temp_dir().'/gratulomat-db-'.bin2hex(random_bytes(4)).'.sql.gz');

        return response()->download($file, 'gratulomat-'.now()->format('Ymd-His').'.sql.gz', ['Content-Type' => 'application/gzip'])->deleteFileAfterSend();
    }

    /** Záloha: seznam souborů (cesta, velikost, čas změny) pro zrcadlení na Mac Mini. */
    public function backupManifest(BackupService $backup): JsonResponse
    {
        return response()->json(['data' => $backup->manifest()]);
    }

    public function backupFile(Request $request, BackupService $backup): BinaryFileResponse
    {
        $path = $backup->resolve((string) $request->query('path'));
        abort_unless($path, 404);

        return response()->file($path, ['Content-Type' => 'application/octet-stream']);
    }

    public function backupReport(Request $request): JsonResponse
    {
        BackupService::report($request->validate([
            'ok' => 'required|boolean', 'db_bytes' => 'nullable|integer', 'files' => 'nullable|integer',
            'files_bytes' => 'nullable|integer', 'downloaded' => 'nullable|integer', 'error' => 'nullable|string',
        ]));

        return response()->json(['ok' => true]);
    }

    public function jobs(Request $request): JsonResponse
    {
        $this->heartbeat($request);
        $types = array_filter(explode(',', (string) $request->query('types', 'invoice,credit_note')));
        $jobs = DB::transaction(function () use ($types) {
            $jobs = WorkerJob::whereIn('type', $types)
                ->where(fn ($q) => $q->where('status', 'queued')
                    ->orWhere(fn ($q) => $q->where('status', 'running')->where('locked_until', '<', now()))
                    ->orWhere(fn ($q) => $q->where('status', 'failed')->where('attempts', '<', 5)->where('updated_at', '<', now()->subMinutes(10))
                        ->where(fn ($q) => $q->where('type', '!=', 'mp4')->orWhere('attempts', '<', FilmRender::MAX_ATTEMPTS))))
                ->orderBy('id')->limit(10)->lockForUpdate()->get()
                // dobropis až po vystavení původního dokladu
                ->filter(fn ($j) => $j->type !== 'credit_note' || Invoice::find($j->payload['invoice_id'] ?? 0)?->myucto_id);
            foreach ($jobs as $job) {
                // převod videa trvá déle než doklad, nahrávání filmu tak dlouho jako film sám
                $minutes = ['video' => 60, 'mp4' => 240][$job->type] ?? 10;
                $job->update(['status' => 'running', 'locked_until' => now()->addMinutes($minutes), 'attempts' => $job->attempts + 1]);
                if ($job->type === 'mp4') {
                    FilmRender::picked($job);
                }
            }

            return $jobs;
        });

        return response()->json(['data' => $jobs->map(fn ($j) => $j->type === 'mp4' ? [
            'id' => $j->id, 'type' => $j->type,
            'payload' => [...$j->payload, 'package' => "/api/worker/jobs/{$j->id}/package", 'chunk' => "/api/worker/jobs/{$j->id}/chunk", 'chunk_mb' => FilmRender::chunkMb()],
        ] : ($j->type === 'video' ? [
            'id' => $j->id, 'type' => $j->type,
            'payload' => [...$j->payload, 'source' => "/api/worker/jobs/{$j->id}/source", 'mime' => $j->subject?->mime],
        ] : [
            'id' => $j->id, 'type' => $j->type,
            'payload' => $j->type === 'credit_note'
                ? [...$j->payload, 'invoice_myucto_id' => Invoice::find($j->payload['invoice_id'])->myucto_id,
                    ...($j->result['myucto_id'] ?? null ? ['credit_note_myucto_id' => $j->result['myucto_id']] : [])]
                : [...$j->payload, ...($j->result['myucto_id'] ?? null ? ['myucto_id' => $j->result['myucto_id']] : [])],
        ]))->values()]);
    }

    /** Originál média k převodu (jen pro úlohu „video“). */
    public function source(WorkerJob $job): BinaryFileResponse
    {
        $media = $job->subject;
        abort_unless($job->type === 'video' && $media instanceof Media, 404);
        $path = $media->memory->dir().'/'.$media->file;
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => $media->mime]);
    }

    /** Offline balíček události pro nahrání filmu (jen úloha „mp4“). */
    public function package(WorkerJob $job, OfflinePackage $package): BinaryFileResponse
    {
        $event = $job->type === 'mp4' ? FilmRender::event($job) : null;
        abort_unless($event, 404);
        @set_time_limit(600);
        $file = $package->build($event, sys_get_temp_dir().'/gratulomat-film-'.$job->id.'.zip');

        return response()->download($file, $event->slug.'.zip')->deleteFileAfterSend();
    }

    /** Část hotového filmu (Cloudflare pustí nejvýš 100 MB v jednom požadavku). */
    public function chunk(Request $request, WorkerJob $job): JsonResponse
    {
        abort_unless($job->type === 'mp4', 404);
        $data = $request->validate(['index' => 'required|integer|min:0', 'chunk' => 'required|file|max:'.((FilmRender::chunkMb() + 5) * 1024)]);
        try {
            $bytes = FilmRender::chunk($job, (int) $data['index'], $request->file('chunk'));
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        }

        return response()->json(['ok' => true, 'bytes' => $bytes]);
    }

    public function done(Request $request, WorkerJob $job): JsonResponse
    {
        if ($job->type === 'video') {
            return $this->videoDone($request, $job);
        }
        if ($job->type === 'mp4') {
            $data = $request->validate(['bytes' => 'required|integer|min:1', 'sha256' => 'required|string|size:64', 'duration' => 'nullable|numeric|min:0']);
            try {
                FilmRender::complete($job, (int) $data['bytes'], $data['sha256'], isset($data['duration']) ? (float) $data['duration'] : null);
            } catch (RuntimeException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
            $job->update(['status' => 'done', 'result' => ['bytes' => (int) $data['bytes'], 'duration' => $data['duration'] ?? null], 'error' => null, 'locked_until' => null]);

            return response()->json(['ok' => true]);
        }
        $data = $request->validate(['myucto_id' => 'nullable|integer', 'number' => 'nullable|string|max:40', 'pdf' => 'nullable|file|mimes:pdf|max:10240']);
        $job->update(['status' => 'done', 'result' => array_intersect_key($data, array_flip(['myucto_id', 'number'])), 'error' => null, 'locked_until' => null]);

        if ($job->subject instanceof Invoice) {
            $invoice = $job->subject;
            $path = $request->file('pdf')?->storeAs('invoices', ($data['number'] ?? 'doklad-'.$invoice->id).'.pdf', 'local');
            $invoice->update(['status' => 'issued', 'myucto_id' => $data['myucto_id'] ?? null, 'number' => $data['number'] ?? null, 'pdf_path' => $path]);
            if ($path) {
                try {
                    Mail::to($invoice->order->email)->send(new InvoiceIssued($invoice));
                    $invoice->update(['status' => 'sent', 'sent_at' => now()]);
                } catch (Throwable $e) {
                    Log::error('Doklad se nepodařilo odeslat: '.$e->getMessage(), ['invoice' => $invoice->id]);
                }
            }
        }

        return response()->json(['ok' => true]);
    }

    private function videoDone(Request $request, WorkerJob $job): JsonResponse
    {
        $data = $request->validate([
            'output' => 'required|file|max:614400', 'poster' => 'nullable|file|max:10240',
            'duration' => 'nullable|numeric|min:0', 'width' => 'nullable|integer|min:1', 'height' => 'nullable|integer|min:1',
        ]);
        $media = $job->subject;
        if (! $media instanceof Media) {
            // vzpomínka nebo médium mezitím smazané – výsledek zahodit
            $job->update(['status' => 'done', 'result' => ['discarded' => true], 'error' => null, 'locked_until' => null]);

            return response()->json(['ok' => true]);
        }
        try {
            MediaProcessing::complete($media, $request->file('output'), $request->file('poster'), $data);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        $job->update(['status' => 'done', 'result' => ['file' => $media->file, 'bytes' => $media->bytes], 'error' => null, 'locked_until' => null]);
        MediaProcessing::closeStale($job->id); // starší chybné pokusy o stejné médium

        return response()->json(['ok' => true]);
    }

    public function failed(Request $request, WorkerJob $job): JsonResponse
    {
        $job->update(['status' => 'failed', 'error' => mb_substr((string) $request->input('error'), 0, 2000), 'locked_until' => null]);
        if ($job->type === 'mp4') {
            FilmRender::failed($job, (string) $job->error);
        }
        if ($job->type === 'video' && $job->subject instanceof Media && $job->attempts >= 5) {
            $job->subject->update(['processing_status' => 'failed']); // dál se přehrává originál
        }
        Log::warning('Worker: úloha selhala', ['job' => $job->id, 'type' => $job->type, 'error' => $job->error]);

        return response()->json(['ok' => true]);
    }
}
