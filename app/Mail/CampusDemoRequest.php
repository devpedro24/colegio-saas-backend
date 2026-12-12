<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class CampusDemoRequest extends Mailable
{
    public function __construct(public readonly array $solicitud) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'GirCampus · Solicitud de demo');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.campus-demo-request');
    }
}
