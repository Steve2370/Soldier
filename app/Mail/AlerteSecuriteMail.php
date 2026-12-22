<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Changement sensible sur le compte (passkey, master password) : le titulaire doit pouvoir réagir. */
class AlerteSecuriteMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $titre,
        public string $detail,
        public ?string $ip = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->titre.' — Soldier');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.alerte-securite', with: ['date' => now()->format('d/m/Y à H:i')]);
    }
}
