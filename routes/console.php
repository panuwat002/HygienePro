<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

Schedule::command('schedule:check-missed')->hourly();

Schedule::command('inspections:auto-close-stale')->everyFifteenMinutes();

Schedule::command('inspection:escalate-verifications')->hourly();

Schedule::command('inspection:send-smart-digest')->hourly();

// แจ้งเตือน QA Manager ว่ามีงานรออนุมัติ — วันละครั้งตอนเช้า ไม่ใช่รายชั่วโมง
// เพราะการอนุมัติเป็นงานที่นั่งทำรอบเดียวจบ ไม่ใช่งานที่ต้องตามทั้งวัน
Schedule::command('inspection:send-approval-digest')->dailyAt('09:00');

// แจ้งเตือน CAR ที่เกินกำหนด (email ถึง admin + LINE) — ส่งวันละครั้งตอนเช้า
Schedule::command('car:check-overdue')->dailyAt('08:30');

Schedule::call(function () {
    \Illuminate\Support\Facades\Notification::route(\App\Channels\LineMessagingChannel::class, '')
        ->notify(new \App\Notifications\DailyDigestLineNotification());
})->dailyAt('08:00');

// ระบบสุ่มตรวจอัตโนมัติ: สร้างตารางการสุ่มตรวจล่วงหน้าทุกๆ เช้ามืดวันจันทร์ เวลา 01:00 น.
Schedule::command('audit:generate')->weeklyOn(1, '01:00');

// ปิดภารกิจสุ่มตรวจที่เลยวันแล้วไม่มีใครทำ → 'missed'
// 07:00 เพราะรอบตรวจที่เริ่มก่อน 06:00 ยังนับเป็นงานของเมื่อวาน — ปิดเร็วกว่านี้
// จะตัดรอบดึกทิ้งทั้งที่เขายังทำอยู่
Schedule::command('audit:close-missed')->dailyAt('07:00');

// แจ้งภารกิจของวันนี้ทางอีเมล — ต้องหลัง 07:00 เพราะ close-missed ต้องปิดของเมื่อวานก่อน
// ไม่งั้นรายการค้างของเมื่อวานจะปนมากับของวันนี้ (และ 06:00-07:00 ยังนับเป็นวันของเมื่อวานอยู่)
Schedule::command('audit:notify-today')->dailyAt('07:30');

// ระบบล้างข้อมูลเก่าที่ไม่ได้ใช้งาน (Prunable Models) ประจำวัน
Schedule::command('model:prune')->dailyAt('02:00');

// ระบบล้างแจ้งเตือน (Notifications) ที่เก่าเกิน 1 เดือน
Schedule::call(function () {
    \Illuminate\Support\Facades\DB::table('notifications')->where('created_at', '<=', now()->subMonth())->delete();
})->dailyAt('02:30');

// เตือนซ้ำตอนบ่ายเฉพาะภารกิจที่ยังไม่มีใครเริ่ม (pending) — คนที่เริ่มแล้วไม่ถูกตามซ้ำ
Schedule::command('audit:remind-pending')->dailyAt('15:00');
