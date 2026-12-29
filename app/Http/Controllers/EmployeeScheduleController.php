<?php

namespace App\Http\Controllers;

use App\Models\EmployeeSchedule;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class EmployeeScheduleController extends Controller
{
    public function index(Department $department, Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasGlobalVisibility() && $user->department_id !== $department->id) {
            abort(403, 'Unauthorized access to this department roster.');
        }

        $startDate = $request->get('start_date') ? Carbon::parse($request->get('start_date')) : now()->startOfWeek();
        $endDate = $startDate->copy()->addDays(6);

        $employees = Employee::where('department_id', $department->id)->where('is_active', true)->get();
        $shifts = Shift::where('department_id', $department->id)->orWhereNull('department_id')->get();

        $rawSchedules = EmployeeSchedule::whereIn('employee_id', $employees->pluck('id'))
            ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get();
            
        $schedules = [];
        foreach ($rawSchedules as $schedule) {
            $dateStr = is_string($schedule->date) ? $schedule->date : $schedule->date->toDateString();
            $schedules[$schedule->employee_id][$dateStr] = $schedule;
        }

        return view('departments.roster', compact('department', 'employees', 'shifts', 'schedules', 'startDate', 'endDate'));
    }

    public function print(Department $department, Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasGlobalVisibility() && $user->department_id !== $department->id) {
            abort(403, 'Unauthorized access to this department roster.');
        }

        $startDate = $request->get('start_date') ? Carbon::parse($request->get('start_date')) : now()->startOfWeek();
        $endDate = $startDate->copy()->addDays(6);

        $employees = Employee::where('department_id', $department->id)->where('is_active', true)->get();
        $shifts = Shift::where('department_id', $department->id)->orWhereNull('department_id')->get();

        $rawSchedules = EmployeeSchedule::whereIn('employee_id', $employees->pluck('id'))
            ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get();
            
        $schedules = [];
        foreach ($rawSchedules as $schedule) {
            $dateStr = is_string($schedule->date) ? $schedule->date : $schedule->date->toDateString();
            $schedules[$schedule->employee_id][$dateStr] = $schedule;
        }

        return view('departments.roster-print', compact('department', 'employees', 'shifts', 'schedules', 'startDate', 'endDate'));
    }

    public function store(Request $request, Department $department)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasGlobalVisibility() && $user->department_id !== $department->id) {
            abort(403);
        }

        // No `exists:` rules on the rows. Laravel runs those once per array
        // element, and a week for 120 people is 840 elements - 520 of the 525
        // queries one save cost were the validator checking the same handful
        // of ids over and over. The two checks below ask the same questions
        // once each, and ask them more strictly.
        $data = $request->validate([
            'schedules' => 'required|array',
            'schedules.*.employee_id' => 'required|integer',
            'schedules.*.date' => 'required|date',
            'schedules.*.shift_id' => 'nullable|integer',
            'schedules.*.is_day_off' => 'boolean',
        ]);

        // Prevent Cross-Department Schedule Hijacking. This also covers
        // existence: an id that matches no employee cannot be counted here.
        $employeeIds = collect($data['schedules'])->pluck('employee_id')->unique();
        $validEmployeeCount = Employee::whereIn('id', $employeeIds)
            ->where('department_id', $department->id)
            ->count();

        if ($validEmployeeCount !== $employeeIds->count()) {
            abort(403, 'Unauthorized. One or more employees do not belong to this department.');
        }

        // Only the shifts this department's roster page actually offers: its
        // own and the global ones. `exists:shifts,id` accepted any shift in
        // the plant, including another department's.
        $shiftIds = collect($data['schedules'])->pluck('shift_id')->filter()->unique();

        if ($shiftIds->isNotEmpty()) {
            $validShiftCount = Shift::whereIn('id', $shiftIds)
                ->where(fn ($q) => $q->where('department_id', $department->id)
                    ->orWhereNull('department_id'))
                ->count();

            if ($validShiftCount !== $shiftIds->count()) {
                abort(403, 'Unauthorized. One or more shifts do not belong to this department.');
            }
        }

        // Setting a fresh week means every cell changed, and the page posts
        // every changed cell, so one save from a 120-person department
        // carried 840 of them. A updateOrCreate each - a SELECT then an INSERT
        // or UPDATE - came to 3,243 queries for a single request, growing with
        // headcount. Two statements now, whatever the size.
        //
        // In a transaction because a roster half old and half new is worse
        // than one that did not save: the inspection rounds read it to decide
        // who each round covers. The Excel import has always been atomic -
        // Maatwebsite wraps imports in a transaction by default - and the
        // hand-edited path should not be the weaker of the two.
        $now = now();
        $clearByEmployee = [];
        $rows = [];

        foreach ($data['schedules'] as $sch) {
            // The page prints a Carbon into data-date, so the date arrives as
            // 'Y-m-d H:i:s' while the import sends 'Y-m-d'. Both are stored
            // the same way by the model's date cast, and upsert() bypasses
            // casts - so normalise here or the unique key will not match the
            // rows already in the table.
            $date = Carbon::parse($sch['date'])->startOfDay()->format('Y-m-d H:i:s');

            if (empty($sch['shift_id']) && empty($sch['is_day_off'])) {
                $clearByEmployee[$sch['employee_id']][] = $date;
                continue;
            }

            $rows[] = [
                'employee_id' => $sch['employee_id'],
                'date' => $date,
                'shift_id' => $sch['shift_id'] ?? null,
                'is_day_off' => (int) ($sch['is_day_off'] ?? false),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        try {
            DB::transaction(function () use ($clearByEmployee, $rows) {
                if (! empty($clearByEmployee)) {
                    EmployeeSchedule::where(function ($q) use ($clearByEmployee) {
                        foreach ($clearByEmployee as $employeeId => $dates) {
                            $q->orWhere(fn ($w) => $w->where('employee_id', $employeeId)
                                ->whereIn('date', $dates));
                        }
                    })->delete();
                }

                // Chunked so one week of a very large department cannot build
                // a statement past the driver's placeholder limit.
                foreach (array_chunk($rows, 500) as $chunk) {
                    EmployeeSchedule::upsert(
                        $chunk,
                        ['employee_id', 'date'],
                        ['shift_id', 'is_day_off', 'updated_at']
                    );
                }
            });
        } catch (\Throwable $e) {
            report($e);

            // Say what happened. The page used to replace every failure with
            // one fixed sentence, so a user could only report "จัดกะไม่ได้"
            // and nobody could tell them why.
            return response()->json([
                'success' => false,
                'message' => 'บันทึกตารางกะไม่สำเร็จ: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json(['success' => true]);
    }
    public function export(Request $request, Department $department)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasGlobalVisibility() && $user->department_id !== $department->id) {
            abort(403);
        }

        $startDate = $request->get('start_date') ? Carbon::parse($request->get('start_date')) : now()->startOfWeek();
        $employeeIds = $request->get('employee_ids', []);
        
        $fileName = 'Roster_' . $department->dept_name . '_' . $startDate->format('Y-m-d') . '.xlsx';
        
        return \Maatwebsite\Excel\Facades\Excel::download(new \App\Exports\RosterExport($department->id, $startDate, $employeeIds), $fileName);
    }

    public function import(Request $request, Department $department)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->hasGlobalVisibility() && $user->department_id !== $department->id) {
            abort(403);
        }

        $request->validate([
            'file' => 'required|mimes:xlsx,xls,csv',
            'start_date' => 'required|date',
        ]);

        $startDate = Carbon::parse($request->get('start_date'));

        $import = new \App\Imports\RosterImport($department->id, $startDate);

        try {
            \Maatwebsite\Excel\Facades\Excel::import($import, $request->file('file'));
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }

        // An import that matched nobody wrote nothing, so there is nothing to undo -
        // but it must not be reported as a success. It used to be, and the only
        // thing the person could tell us afterwards was that the roster was empty.
        if ($import->recognisedNobody()) {
            return response()->json([
                'success' => false,
                'message' => \App\Imports\RosterImport::unreadableFileMessage(),
            ], 500);
        }

        $summary = $import->summary();

        return response()->json([
            'success' => true,
            'message' => "นำเข้าแล้ว: พนักงาน {$summary['employees']} คน · ลงกะ {$summary['days_set']} วัน"
                . " · วันหยุด {$summary['days_off']} วัน · ล้างออก {$summary['days_cleared']} วัน",
            'summary' => $summary,
        ]);
    }
}
