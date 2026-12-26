<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class PipelineDigestMail extends Mailable
{
    /** @param list<array{id:int, document:int, kind:string, reason:string}> $issues */
    public function __construct(public array $issues)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Dokumentide töötlemine vajab tähelepanu');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.pipeline-digest', with: ['url' => route('pipeline.index')]);
    }
}
