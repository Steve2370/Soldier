<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Lien pour choisir un nouveau mot de passe du compte. Sans lien : le compte n'y a pas droit, et le courriel dit pourquoi. */
class MotDePasseOublieMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public ?string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Mot de passe oublié — Soldier');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.mot-de-passe-oublie', with: [
            'fournisseur' => match ($this->user->oauth_provider) {
                'google' => 'Google', 'github' => 'GitHub', default => null,
            },
        ]);
    }
}
