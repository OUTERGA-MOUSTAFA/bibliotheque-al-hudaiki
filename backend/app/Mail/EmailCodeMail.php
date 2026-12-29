<?php

namespace App\Mail;

use App\Models\User;
use App\Services\VerificationEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

// Code de confirmation de l'adresse e-mail (inscription ou changement d'adresse), dans la langue du lecteur
class EmailCodeMail extends Mailable
{
    use Queueable;

    public function __construct(public User $user, public string $code, public string $but) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Votre code de confirmation : :code', ['code' => $this->code]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.email-code', with: [
            'prenom' => $this->user->prenom,
            'changement' => $this->but === VerificationEmail::CHANGEMENT,
            'minutes' => VerificationEmail::CODE_VALIDE_MINUTES,
        ]);
    }
}
