<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Code exigé une seule fois avant d'enregistrer le premier jeton d'un compte antérieur à la bascule. */
class CodeCoffreAncienMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $code,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirmez l’ouverture de votre coffre Soldier');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.code-coffre-ancien');
    }
}
