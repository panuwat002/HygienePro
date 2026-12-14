<?php

namespace App\Console\Commands;

use App\Mail\RandomAuditTodayReport;
use App\Models\RandomAudit;
use App\Support\RandomAuditRecipients;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class NotifyTodaysAudits extends Command
{
    protected $signature = 'audit:notify-today';

    protected $description = 'Email the people who must act on today\'s random audits';

    public function handle(): int
    {
        $audits = RandomAudit::with('department')->forBusinessDate()->open()->get();

        if ($audits->isEmpty()) {
            $this->info('No random audits are open for today.');

            return self::SUCCESS;
        }

        $sent = 0;

        foreach (RandomAuditRecipients::resolve($audits) as $recipient) {
            $user = $recipient['user'];

            if (! $user->email || ! $user->wantsEmailFor('email_random_audit')) {
                continue;
            }

            Mail::to($user->email)->send(new RandomAuditTodayReport($recipient['audits']));
            $sent++;
        }

        $this->info("Sent today's audit email to {$sent} recipient(s).");

        return self::SUCCESS;
    }
}
