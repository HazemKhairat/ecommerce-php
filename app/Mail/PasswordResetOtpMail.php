<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordResetOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $code)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your Password Reset Verification Code',
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: "
                <div style='font-family: Arial, sans-serif; padding: 20px;'>
                    <h2>Password Reset Request</h2>
                    <p>Use the following 6-digit verification code to reset your password:</p>
                    <h1 style='letter-spacing: 5px; color: #2563eb;'>{$this->code}</h1>
                    <p>This code will expire in <strong>15 minutes</strong>.</p>
                    <p>If you did not request a password reset, please ignore this email.</p>
                </div>
            ",
        );
    }
}