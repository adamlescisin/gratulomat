<?php

namespace App\Mail;

use App\Mail\Concerns\UsesMailTemplate;
use App\Models\Household;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;

/** Potvrzení hostovi z anonymní pozvánky: osobní odkaz a kód pro návrat. Text: back-office → E-maily → Šablony („guest_return_link“). */
class GuestReturnLink extends Mailable
{
    use Queueable, UsesMailTemplate;

    public function __construct(public Household $household) {}

    public function templateKey(): string
    {
        return 'guest_return_link';
    }

    public function templateData(): array
    {
        $e = $this->household->event;

        return [
            'vars' => [
                'jmeno' => $this->household->label,
                'nazev_udalosti' => $e->title,
                'kod' => $this->household->token,
                'adresa_udalosti' => preg_replace('~^https?://~', '', url('/'.$e->slug)),
                'uzaverka' => $e->collect_until ? $e->collect_until->timezone('Europe/Prague')->locale('cs')->isoFormat('D. MMMM') : '',
            ],
            'flags' => ['smutecni' => $e->isFuneral()],
            'buttons' => ['navrat' => $this->household->inviteUrl()],
        ];
    }

    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => '<'.$this->household->unsubscribeUrl().'>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']);
    }
}
