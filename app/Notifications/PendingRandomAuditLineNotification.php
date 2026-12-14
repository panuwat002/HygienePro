<?php

namespace App\Notifications;

use App\Channels\LineMessagingChannel;
use App\Models\RandomAudit;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * The 15:00 nudge about audits nobody has started, split in two.
 *
 * An audit whose drawn shift has already gone by is told it may still be done
 * on whoever is on duty now. An audit still inside its drawn shift is only told
 * it has not been done yet: saying its window "has passed" to somebody who is
 * still inside it is the same wrongly-accusing message that taught the group
 * chat to ignore OverdueCARLineNotification, so that wording is kept out of
 * the second group on purpose.
 */
class PendingRandomAuditLineNotification extends Notification
{
    use Queueable;

    public Collection $audits;

    public function __construct(Collection $audits)
    {
        $this->audits = $audits;
    }

    public function via($notifiable)
    {
        return [LineMessagingChannel::class];
    }

    public function toLine($notifiable)
    {
        [$gone, $inside] = $this->audits->partition(fn (RandomAudit $audit) => $audit->isCrossShiftNow());

        $sections = [];

        if ($gone->isNotEmpty()) {
            $section = "⏰ *ภารกิจสุ่มตรวจที่ยังไม่มีใครเริ่ม — กะที่สุ่มได้ผ่านไปแล้ว*\n";
            $section .= "ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้แทนได้\n\n";
            $sections[] = $section . $this->listOf($gone);
        }

        if ($inside->isNotEmpty()) {
            $section = "⏰ *ภารกิจสุ่มตรวจที่ยังไม่ได้ทำ*\n";
            $section .= "ยังไม่มีใครเริ่มตรวจ — ยังอยู่ในกะที่สุ่มได้\n\n";
            $sections[] = $section . $this->listOf($inside);
        }

        if (empty($sections)) {
            return '';
        }

        return implode("\n", $sections) . 'กรุณาเข้าสู่ระบบ HygienePro เพื่อดำเนินการครับ';
    }

    private function listOf(Collection $audits): string
    {
        $text = '';

        foreach ($audits->values() as $idx => $audit) {
            $num = $idx + 1;
            $text .= "{$num}. " . ($audit->department->dept_name ?? '-') . "\n";
            $text .= "   🕒 {$audit->shift_label} · สุ่ม {$audit->sample_size} คน\n\n";
        }

        return $text;
    }
}
