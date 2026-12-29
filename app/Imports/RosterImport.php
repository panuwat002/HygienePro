<?php

namespace App\Imports;

use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\Shift;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStartRow;
use Maatwebsite\Excel\Events\BeforeSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class RosterImport implements ToCollection, WithEvents, WithStartRow
{
    /** Column index the first of the seven days sits in - column E. */
    protected const FIRST_DAY_COLUMN = 4;

    protected $departmentId;
    protected $startDate;

    protected int $employees = 0;
    protected int $daysSet = 0;
    protected int $daysOff = 0;
    protected int $daysCleared = 0;

    public function __construct($departmentId, $startDate)
    {
        $this->departmentId = $departmentId;
        $this->startDate = Carbon::parse($startDate)->startOfDay();
    }

    public function startRow(): int
    {
        return 2; // Skip heading row
    }

    /**
     * What the import actually did, for the caller to report.
     *
     * An import that matched nobody used to look exactly like an import that
     * worked: both returned success and reloaded the page. These counts are how
     * the difference becomes visible.
     */
    public function summary(): array
    {
        return [
            'employees' => $this->employees,
            'days_set' => $this->daysSet,
            'days_off' => $this->daysOff,
            'days_cleared' => $this->daysCleared,
        ];
    }

    public function recognisedNobody(): bool
    {
        return $this->employees === 0;
    }

    /**
     * The message for a file the import could not read.
     *
     * The person holding it has the wrong spreadsheet open - usually one HR
     * keeps by hand, with the code in another column - so say where the code
     * has to be and how to get a file that is already shaped right.
     */
    public static function unreadableFileMessage(): string
    {
        return 'ไม่พบรหัสพนักงานในคอลัมน์แรกของไฟล์เลย จึงยังไม่ได้นำเข้าอะไรทั้งสิ้น '
            . 'ระบบอ่านรหัสพนักงานจากคอลัมน์แรก (A) และอ่านกะของ 7 วันจากคอลัมน์ E ถึง K '
            . 'วิธีที่ง่ายที่สุดคือกดปุ่ม "ส่งออก Excel" ของสัปดาห์นี้ เอาไฟล์ที่ได้ไปกรอกกะ แล้วนำเข้ากลับมา';
    }

    public function registerEvents(): array
    {
        return [
            BeforeSheet::class => function (BeforeSheet $event) {
                $this->refuseAnotherWeek($event->getSheet()->getDelegate());
            },
        ];
    }

    /**
     * Refuse a file whose heading dates belong to a different week.
     *
     * The import writes day i of the file to startDate + i, and startDate comes
     * from whichever week the page happens to be showing - the file has no say.
     * Importing last week's export onto this week's screen moved everybody's
     * shift seven days without a word, and the roster decides who an inspection
     * round covers. RosterExport puts the real date in every day heading, so
     * when the file says which week it is, believe it.
     */
    protected function refuseAnotherWeek(Worksheet $sheet): void
    {
        $heading = $sheet->rangeToArray('A1:K1', null, false, false)[0] ?? [];

        for ($i = 0; $i < 7; $i++) {
            $cell = $heading[self::FIRST_DAY_COLUMN + $i] ?? null;

            if (!is_string($cell) || !preg_match('#(\d{1,2})/(\d{1,2})/(\d{4})#', $cell, $m)) {
                continue;
            }

            $fileWeek = Carbon::createFromDate((int) $m[3], (int) $m[2], (int) $m[1])
                ->startOfDay()
                ->subDays($i);

            if ($fileWeek->isSameDay($this->startDate)) {
                return;
            }

            throw new \Exception(
                'ไฟล์นี้เป็นตารางของสัปดาห์ที่เริ่มวันที่ ' . $fileWeek->format('d/m/Y')
                . ' แต่หน้าจอกำลังเปิดสัปดาห์ที่เริ่มวันที่ ' . $this->startDate->format('d/m/Y')
                . ' โปรดเปลี่ยนสัปดาห์บนหน้าจอให้ตรงกับไฟล์ก่อนนำเข้า'
            );
        }
    }

    public function collection(Collection $rows)
    {
        // Cache shifts to avoid querying for every cell
        $shifts = Shift::where('department_id', $this->departmentId)
            ->orWhereNull('department_id')
            ->get();

        foreach ($rows as $row) {
            $rawEmployeeId = $row[0] ?? null;

            // Fix: Trim employee ID to prevent phantom duplicate employees due to trailing spaces
            $employeeId = trim((string) $rawEmployeeId);
            if ($employeeId === '') continue;

            // Prevent phantom employees: require employee to exist in Master Data
            $employee = Employee::where('employee_id', $employeeId)->where('department_id', $this->departmentId)->first();

            if (!$employee) {
                throw new \Exception("ไม่พบพนักงานรหัส '{$employeeId}' ในแผนกนี้ โปรดเพิ่มข้อมูลพนักงานในระบบ Master Data ก่อนนำเข้า Roster");
            }

            $this->employees++;

            for ($i = 0; $i < 7; $i++) {
                $colIndex = self::FIRST_DAY_COLUMN + $i;
                if (!isset($row[$colIndex])) {
                    // Cell might be completely empty
                    $cellValue = null;
                } else {
                    // Clean non-breaking spaces (NBSP) and regular spaces
                    $cellValue = trim(str_replace("\u{00A0}", ' ', (string) $row[$colIndex]));
                    // Replace En-dash, Em-dash, Minus sign with standard hyphen
                    $cellValue = str_replace(["\u{2013}", "\u{2014}", "\u{2212}"], '-', $cellValue);
                }

                $day = $this->startDate->copy()->addDays($i)->startOfDay();
                $date = $day->toDateString();

                // The model's date cast writes 'Y-m-d H:i:s', and a query is not
                // put through the cast - so matching on 'Y-m-d' matched nothing.
                // Emptying a cell therefore never cleared the day it was meant to:
                // the delete found no row and the updateOrCreate below looked up a
                // row that was already there and did not find it either.
                $dateKey = $day->format('Y-m-d H:i:s');

                if (empty($cellValue)) {
                    // If empty, delete schedule
                    $this->daysCleared += EmployeeSchedule::where('employee_id', $employee->id)
                        ->where('date', $dateKey)
                        ->delete();
                    continue;
                }

                $upperCell = strtoupper($cellValue);
                if ($upperCell === 'OFF' || $upperCell === 'WH' || str_contains($upperCell, 'หยุด')) {
                    EmployeeSchedule::updateOrCreate(
                        [
                            'employee_id' => $employee->id,
                            'date' => $dateKey,
                        ],
                        [
                            'shift_id' => null,
                            'is_day_off' => true,
                        ]
                    );
                    $this->daysOff++;
                    continue;
                }

                $shift = $this->findShift($shifts, $cellValue, $employeeId, $date);

                EmployeeSchedule::updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'date' => $dateKey,
                    ],
                    [
                        'shift_id' => $shift->id,
                        'is_day_off' => false,
                    ]
                );
                $this->daysSet++;
            }
        }
    }

    /**
     * Resolve one roster cell to exactly one shift.
     *
     * Roster cells carry the full time range ("17.00-02.00"), so the reliable comparison is
     * against the shift's own start/end. Substring matching on the name is not: every name
     * has the shape "<type> HH.mm-HH.mm", so "17.00" sits inside both "กะเช้า 08.00-17.00"
     * and "กะบ่าย 17.00-02.00". Taking whichever came first rostered people onto the wrong
     * shift with no error at all, and the roster decides who each inspection round covers.
     *
     * Anything ambiguous is an error now, never a guess.
     */
    protected function findShift(Collection $shifts, string $cellValue, string $employeeId, string $date): Shift
    {
        $where = "(พนักงานรหัส {$employeeId} วันที่ {$date})";
        $needle = $this->normaliseShiftText($cellValue);

        // 1. The cell names the shift outright.
        $exact = $shifts->filter(fn ($s) => $this->normaliseShiftText($s->shift_name) === $needle);
        if ($exact->count() === 1) {
            return $exact->first();
        }
        if ($exact->count() > 1) {
            $this->failAmbiguous($cellValue, $exact, $where);
        }

        // 2. The cell is a time range - compare it against the shift's own hours.
        if (preg_match('/^(\d{1,2})[.](\d{2})-(\d{1,2})[.](\d{2})$/', $needle, $m)) {
            $start = sprintf('%02d:%02d', $m[1], $m[2]);
            $end = sprintf('%02d:%02d', $m[3], $m[4]);

            $byTime = $shifts->filter(fn ($s) => substr((string) $s->start_time, 0, 5) === $start
                && substr((string) $s->end_time, 0, 5) === $end);

            if ($byTime->count() === 1) {
                return $byTime->first();
            }
            if ($byTime->count() > 1) {
                $this->failAmbiguous($cellValue, $byTime, $where);
            }
        }

        // 3. Last resort: the loose match the import used to make - but it has to land on a
        //    single shift. More than one means the cell does not say enough.
        $loose = $needle === '' ? collect() : $shifts->filter(
            fn ($s) => str_contains($this->normaliseShiftText($s->shift_name), $needle)
        );
        if ($loose->count() === 1) {
            return $loose->first();
        }
        if ($loose->count() > 1) {
            $this->failAmbiguous($cellValue, $loose, $where);
        }

        throw new \Exception("ไม่พบกะเวลา '{$cellValue}' ในระบบ {$where} โปรดเพิ่มกะเวลานี้ในระบบก่อนนำเข้า");
    }

    protected function failAmbiguous(string $cellValue, Collection $candidates, string $where): void
    {
        $names = $candidates->pluck('shift_name')->implode(', ');

        throw new \Exception(
            "กะเวลา '{$cellValue}' ตรงกับหลายกะในระบบ {$where}: {$names} "
            . 'โปรดระบุเป็นช่วงเวลาเต็ม เช่น 17.00-02.00'
        );
    }

    /**
     * Strip the unicode invisible spaces Excel leaves behind, and treat ':' and '.' as the
     * same separator, so "17:00 - 02:00" and "17.00-02.00" compare equal.
     */
    protected function normaliseShiftText(?string $value): string
    {
        return str_replace(
            ':',
            '.',
            preg_replace('/[\s\x{200B}-\x{200D}\x{FEFF}]+/u', '', mb_strtolower((string) $value))
        );
    }
}
