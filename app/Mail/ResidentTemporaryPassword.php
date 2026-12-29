<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ResidentTemporaryPassword extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $rawPassword,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Mission-Lokal: Resident account credentials');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.resident-temporary-password');
    }
}
