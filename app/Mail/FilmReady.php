<?php

namespace App\Mail;

use App\Mail\Concerns\UsesMailTemplate;
use App\Models\Event;
use Illuminate\Mail\Mailable;

/** Film MP4 je hotový. Text: back-office → E-maily → Šablony („film_ready“). */
class FilmReady extends Mailable
{
    use UsesMailTemplate;

    public function __construct(public Event $event) {}

    public function templateKey(): string
    {
        return 'film_ready';
    }

    public function templateData(): array
    {
        $film = $this->event->settings['film'] ?? [];

        return [
            'vars' => [
                'nazev_udalosti' => $this->event->title,
                'delka' => isset($film['duration']) ? gmdate($film['duration'] >= 3600 ? 'G:i:s' : 'i:s', (int) $film['duration']) : '',
                'velikost' => isset($film['bytes']) ? number_format($film['bytes'] / 1048576, 0, ',', ' ').' MB' : '',
            ],
            'buttons' => ['administrace' => route('organizer.admin', $this->event).'#film'],
        ];
    }
}
