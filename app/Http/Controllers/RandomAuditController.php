<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\RandomAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The random audit schedule, and what became of each entry.
 *
 * Until now the schedule existed only as rows nobody could see: the dashboard
 * showed the audits due today and nothing showed the ones that had been, so
 * there was no way to answer "was the sampling plan actually followed?" - the
 * question an external audit asks.
 */
class RandomAuditController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();

        // Weeks are ISO weeks, the same unit audit:generate draws in.
        $week = (int) ($request->query('week') ?: now()->isoWeek());
        $year = (int) ($request->query('year') ?: now()->year);

        $query = RandomAudit::with(['department', 'auditor', 'session'])
            ->where('week_number', $week)
            ->where('year', $year);

        // An isolated user sees their own department's audits and those of any
        // sub-department under it - ห้องแคะ's audit is Production's business.
        if (! $user->isAdmin() && ! $user->hasGlobalVisibility()) {
            // scopedDepartmentId() is 0 for a user with no department; a null
            // binding would match every top-level department (IS NULL).
            $own = $user->scopedDepartmentId();
            $visible = Department::where('id', $own)
                ->orWhere('parent_department_id', $own)
                ->pluck('id');

            $query->whereIn('department_id', $visible);
        }

        $audits = $query->orderBy('audit_date')->get();

        // Retiring an overdue audit is the scheduled command's job, not this
        // page's - a read must not write. What the page can do is say so, so a
        // row reading 'pending' the day after is not mistaken for outstanding.
        $audits->each(function (RandomAudit $audit) {
            $audit->setAttribute('is_overdue', $audit->isMissed());
        });

        return view('audits.index', [
            'audits' => $audits,
            'week' => $week,
            'year' => $year,
            'counts' => $audits->countBy('status'),
            'previousWeek' => now()->setISODate($year, $week)->subWeek(),
            'nextWeek' => now()->setISODate($year, $week)->addWeek(),
            'minLevel' => \App\Support\RandomAuditLoop::MIN_LEVEL,
            'today' => RandomAudit::currentBusinessDate(),
        ]);
    }

    /**
     * Open the round this audit asks for.
     *
     * The schedule could say what to do and offer no way to do it. Satisfying
     * an audit meant going to เริ่มการตรวจ and reproducing it by hand - the
     * right department, the right shift, sampling switched on, the right
     * number typed in - and getting any of that wrong linked nothing, silently.
     * The task stayed รอตรวจ, audit:close-missed wrote it off the next
     * morning, and nothing anywhere said which part had been missed.
     *
     * This starts the round from the audit's own fields, so there is nothing
     * left to get wrong, and says plainly when it cannot.
     */
    public function start(Request $request, RandomAudit $audit)
    {
        $user = Auth::user();

        if ($user->level < \App\Support\RandomAuditLoop::MIN_LEVEL && ! $user->isAdmin()) {
            return back()->with('error',
                'ภารกิจสุ่มตรวจต้องเปิดโดย QA ระดับหัวหน้าขึ้นไป เพราะเป็นการตรวจซ้ำรอบปกติ '
                . '(ถ้ารอบปกติปิดภารกิจตัวเองได้ การสุ่มตรวจก็ไม่เหลือความหมาย)');
        }

        if ($audit->status === RandomAudit::COMPLETED) {
            return back()->with('error', 'ภารกิจนี้ตรวจเสร็จแล้ว');
        }

        $auditDate = $audit->audit_date->toDateString();
        $today = RandomAudit::currentBusinessDate();

        if ($auditDate > $today) {
            return back()->with('error', 'ภารกิจนี้เป็นของวันที่ ' . $audit->audit_date->format('d/m/Y') . ' ยังไม่ถึงกำหนด');
        }

        if ($auditDate < $today) {
            // Recording a past day is a different act with its own rules - a
            // reason in words, and a limit on how far back. Sending somebody
            // there is better than quietly dating today's round backwards.
            return back()->with('error',
                'ภารกิจนี้เป็นของวันที่ ' . $audit->audit_date->format('d/m/Y')
                . ' ซึ่งผ่านไปแล้ว หากตรวจไปจริงแต่ยังไม่ได้บันทึก ให้ใช้การตรวจย้อนหลังในหน้าเริ่มการตรวจ พร้อมระบุเหตุผล');
        }

        // A personnel round must name the shift cards, never a generic key -
        // 'morning' spans every morning shift at once. The shifts table holds
        // dozens of overlapping 9-hour cards, so "the cards of the drawn type"
        // is the wrong crew at most hours. Sample from the cards that are on
        // duty right now, whatever their label, so the people inspected are
        // the people actually standing on the floor.
        $shiftKeys = \App\Models\Shift::onDutyAt($audit->department_id)
            ->pluck('id')
            ->map(fn ($id) => 'custom_' . $id)
            ->implode(',');

        if ($shiftKeys === '') {
            return back()->with('error',
                'ขณะนี้ไม่มีกะใดปฏิบัติงานอยู่ในแผนกนี้ จึงเปิดรอบสุ่มตรวจให้ไม่ได้ '
                . 'กรุณาลองใหม่ในเวลาทำการ');
        }

        // A round with nobody to draw would finish having inspected no one and
        // still mark the audit ตรวจแล้ว. Ask the roster the round itself will
        // use (schedule for the day first, then default shift) before opening.
        $probe = new \App\Models\InspectionSession([
            'department_id' => $audit->department_id,
            'shift' => $shiftKeys,
            'inspection_date' => $audit->audit_date,
        ]);

        if ($probe->getTargetEmployees()->isEmpty()) {
            return back()->with('error',
                'ขณะนี้ไม่มีพนักงานลงกะในแผนกนี้ จึงเปิดรอบสุ่มตรวจให้ไม่ได้ '
                . 'กรุณาตรวจสอบตารางกะของพนักงาน หรือลองใหม่เมื่อมีผู้ปฏิบัติงาน');
        }

        try {
            $session = app(\App\Services\InspectionService::class)->startSession(
                $user,
                $audit->department_id,
                'personnel',
                false,
                $shiftKeys,
                true,
                $audit->sample_size ?: null,
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        // startSession claims the audit on the way through. If it did not, the
        // round does not answer for this task and saying so now is the whole
        // point - it used to be discovered the next morning, as 'ไม่ได้ตรวจ'.
        if ($session->fresh()->random_audit_id !== $audit->id) {
            return back()->with('error',
                'เปิดรอบตรวจแล้ว แต่ระบบเชื่อมรอบนี้เข้ากับภารกิจสุ่มตรวจไม่ได้ '
                . 'กรุณาแจ้งผู้ดูแลระบบ (รอบที่ ' . $session->round . ' แผนก ' . ($session->department->dept_name ?? '-') . ')');
        }

        return redirect()->route('inspection.browse', $session->id)
            ->with('success', 'เริ่มภารกิจสุ่มตรวจแล้ว — สุ่มพนักงาน ' . ($audit->sample_size ?: '-') . ' คน จาก' . $audit->shift_label
                . ($audit->isCrossShiftNow()
                    ? ' (ภารกิจสุ่มได้' . $audit->shift_label . ' แต่ขณะนี้เป็นช่วง' . RandomAudit::labelForShiftKey($audit->shiftForNow())
                        . ' จึงสุ่มจากพนักงานที่ปฏิบัติงานอยู่ตอนนี้)'
                    : ''));
    }
}
