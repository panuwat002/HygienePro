<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use App\Channels\LineMessagingChannel;
use App\Models\CorrectiveAction;
use App\Models\InspectionLog;
use App\Models\RandomAudit;

class DailyDigestLineNotification extends Notification
{
    use Queueable;

    private const MAX_AUDITS_LISTED = 5;

    public function via($notifiable)
    {
        return [LineMessagingChannel::class];
    }

    public function toLine($notifiable)
    {
        $overdueCars = CorrectiveAction::where('status', 'open')
            ->where('due_date', '<', now())
            ->count();
            
        $openCars = CorrectiveAction::where('status', 'open')->count();
        
        // The same question the dashboard asks, so the two cannot disagree:
        // inspected, nobody has looked at it yet, and there was something to
        // look at. See InspectionController::index()'s $pendingVerificationCount.
        //
        // This named a column that does not exist, and compared it against
        // 'pending', which was never one of verification_status's values
        // (null, reclean, verified, approved, rejected). It threw every
        // morning at 08:00 and killed the whole digest, so none of it went
        // out. No test caught it because SQLite treats an unknown
        // double-quoted identifier as a string literal and quietly answers 0,
        // where MySQL raises "Unknown column".
        $pendingVerifications = InspectionLog::whereNull('verification_status')
            ->whereNotIn('result', ['no_production', 'absent'])
            ->count();
        
        $message = "🌤️ 📊 [สรุปงานค้างประจำวัน HygienePro]\n";
        $message .= "━━━━━━━━━━━━━━━━━━\n";
        $message .= "อรุณสวัสดิ์ครับ! วันนี้เรามีสถานะงานที่ต้องติดตามดังนี้:\n\n";
        
        $message .= "🔥 งานด่วนที่ต้องรีบจัดการ:\n";
        $message .= "🚨 CAR ที่เลยกำหนด (Overdue): {$overdueCars} ใบ\n";
        $message .= $this->todaysAuditsSection();
        $message .= "\n";
        
        $message .= "📋 งานที่อยู่ระหว่างดำเนินการ:\n";
        $message .= "⚠️ CAR ที่ยังเปิดอยู่: {$openCars} ใบ\n";
        $message .= "⏳ เป้าหมายรอทวนสอบ: {$pendingVerifications} รายการ\n";
        $message .= "━━━━━━━━━━━━━━━━━━\n";
        
        $message .= "💪 ลุยงานกันต่อครับทุกคน!\n";
        $message .= "👉 เข้าสู่ระบบ: " . config('app.url');

        return $message;
    }

    /**
     * Factory-wide list of today's open random audits. Returns '' when there
     * are none: this digest goes out daily, and a "0 แผนก" line is what trains
     * people to stop reading it.
     */
    private function todaysAuditsSection(): string
    {
        $audits = RandomAudit::with('department')->forBusinessDate()->open()->get();

        if ($audits->isEmpty()) {
            return '';
        }

        $section = "🔍 ภารกิจสุ่มตรวจวันนี้: {$audits->count()} แผนก\n";

        foreach ($audits->take(self::MAX_AUDITS_LISTED) as $audit) {
            $section .= "  • {$audit->department?->dept_name} ({$audit->shift_label})\n";
        }

        $rest = $audits->count() - self::MAX_AUDITS_LISTED;
        if ($rest > 0) {
            $section .= "  และอีก {$rest} แผนก\n";
        }

        return $section;
    }
}
