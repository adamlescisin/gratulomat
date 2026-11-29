<?php

namespace App\Console\Commands;

use App\Domain\Guest\MediaProcessing;
use App\Models\Media;
use App\Models\WorkerJob;
use Illuminate\Console\Command;

/** Zařadí k převodu videa a hlas nahrané před zapnutím převodu (nebo po neúspěšném pokusu). */
class QueueMediaProcessing extends Command
{
    protected $signature = 'gratulomat:queue-media {--event= : jen jedna událost (slug)} {--failed : znovu i ty, jejichž převod selhal} {--dry-run}';

    protected $description = 'Zařazení videí a hlasových nahrávek k převodu na Mac Mini';

    public function handle(): int
    {
        if (! $this->option('dry-run') && ($closed = MediaProcessing::closeStale())) {
            $this->line("Uzavřeno starých chybných úloh (médium už převedené nebo smazané): {$closed}");
        }
        $statuses = $this->option('failed') ? ['ready', 'failed', 'queued'] : ['ready'];
        $q = Media::with('memory.event')->whereIn('kind', ['video', 'audio'])->whereIn('processing_status', $statuses);
        if ($slug = $this->option('event')) {
            $q->whereHas('memory.event', fn ($e) => $e->where('slug', $slug));
        }
        $n = 0;
        foreach ($q->lazyById() as $media) {
            if (! MediaProcessing::needs($media)) {
                continue;
            }
            // uvízlé „queued“ bez živé úlohy (--failed) zařadit znovu, jinak nechat běžet
            if ($media->processing_status === 'queued' && WorkerJob::where('type', 'video')->where('subject_type', Media::class)
                ->where('subject_id', $media->id)->whereIn('status', ['queued', 'running'])->exists()) {
                continue;
            }
            $n++;
            if (! $this->option('dry-run')) {
                MediaProcessing::queue($media);
            }
        }
        $this->info(($this->option('dry-run') ? 'K převodu: ' : 'Zařazeno: ').$n);

        return self::SUCCESS;
    }
}
