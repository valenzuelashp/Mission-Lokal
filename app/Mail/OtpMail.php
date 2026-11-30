<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $otp, public bool $securitySettings = false) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->securitySettings
                ? 'Mission-Lokal Security Settings Verification Code'
                : 'Mission-Lokal Password Reset Code',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.auth.otp',
            with: [
                'otp' => $this->otp,
                'securitySettings' => $this->securitySettings,
            ],
        );
    }
}