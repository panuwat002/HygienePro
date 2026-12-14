<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

class RandomAuditTodayReport extends Mailable
{
    use Queueable, SerializesModels;

    public Collection $audits;

    public function __construct(Collection $audits)
    {
        $this->audits = $audits;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '🎯 ภารกิจสุ่มตรวจวันนี้ (' . date('d/m/Y') . ')',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.audits.today',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
