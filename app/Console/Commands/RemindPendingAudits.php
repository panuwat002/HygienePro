<?php

namespace App\Console\Commands;

use App\Channels\LineMessagingChannel;
use App\Mail\RandomAuditPendingReminder;
use App\Models\RandomAudit;
use App\Notifications\PendingRandomAuditLineNotification;
use App\Support\RandomAuditRecipients;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

class RemindPendingAudits extends Command
{
    protected $signature = 'audit:remind-pending';

    protected $description = 'Remind about today\'s random audits that nobody has started';

    public function handle(): int
    {
        // PENDING only: IN_PROGRESS means somebody is part-way through the round,
        // and pestering them is worse than silence.
        $audits = RandomAudit::with('department')
            ->forBusinessDate()
            ->where('status', RandomAudit::PENDING)
            ->get();

        if ($audits->isEmpty()) {
            $this->info('No untouched random audits today.');

            return self::SUCCESS;
        }

        $sent = 0;

        foreach (RandomAuditRecipients::resolve($audits) as $recipient) {
            $user = $recipient['user'];

            if (! $user->email || ! $user->wantsEmailFor('email_random_audit')) {
                continue;
            }

            Mail::to($user->email)->send(new RandomAuditPendingReminder($recipient['audits']));
            $sent++;
        }

        // One broadcast for every department, not one per department or recipient.
        Notification::route(LineMessagingChannel::class, '')
            ->notify(new PendingRandomAuditLineNotification($audits));

        $this->info("Sent the pending-audit reminder to {$sent} recipient(s) and the LINE group.");

        return self::SUCCESS;
    }
}
