<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class LoginVerificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $code,
        public string $browser,
        public string $device,
        public string $ipAddress,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Mission-Lokal sign-in verification code');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.auth.login-verification',
            with: [
                'code' => $this->code,
                'browser' => $this->browser,
                'device' => $this->device,
                'ipAddress' => $this->ipAddress,
            ],
        );
    }
}
