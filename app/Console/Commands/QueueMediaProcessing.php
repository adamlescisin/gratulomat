<?php

namespace App\Console\Commands;

use App\Domain\Guest\MediaProcessing;
use App\Models\Media;
use Illuminate\Console\Command;

/** Zařadí k převodu videa a hlas nahrané před zapnutím převodu (nebo po neúspěšném pokusu). */
class QueueMediaProcessing extends Command
{
    protected $signature = 'gratulomat:queue-media {--event= : jen jedna událost (slug)} {--failed : znovu i ty, jejichž převod selhal} {--dry-run}';

    protected $description = 'Zařazení videí a hlasových nahrávek k převodu na Mac Mini';

    public function handle(): int
    {
        $statuses = $this->option('failed') ? ['ready', 'failed'] : ['ready'];
        $q = Media::with('memory.event')->whereIn('kind', ['video', 'audio'])->whereIn('processing_status', $statuses);
        if ($slug = $this->option('event')) {
            $q->whereHas('memory.event', fn ($e) => $e->where('slug', $slug));
        }
        $n = 0;
        foreach ($q->lazyById() as $media) {
            if (! MediaProcessing::needs($media)) {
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
