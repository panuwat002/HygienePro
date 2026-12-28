<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InspectionLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'session_id',
        'recorded_by', // who typed this line - the session says who opened the round
        'location_id',
        'machine_id',
        'checkpoint_id',
        'employee_id',
        'result',
        'parent_id',
        'note',
        'correction_action',
        'photo_path',
        'inspected_at',
        'checkpoint_title_snapshot',
        'dept_snapshot',
        'verified_at',
        'verifier_id',
        'verification_status',
        'verification_comment',
        'approved_by',  // The QA manager who approved — never verifier_id, see migration
        'approved_at',
        'acknowledged_by', // Gap 3: Dept Head acknowledgement
        'acknowledged_at', // Gap 3: Dept Head acknowledgement
    ];

    protected $casts = [
        'inspected_at' => 'datetime',
        'verified_at' => 'datetime',
        'approved_at' => 'datetime',
        'acknowledged_at' => 'datetime', // Gap 3
    ];

    /**
     * A log belongs to the day its round covers, not to the day it was typed.
     *
     * Nine separate places write a log with `'inspected_at' => now()` - the
     * personnel flow, the bulk pass, and seven branches of the area flow - and
     * a backdated round needs every one of them to land on the round's own
     * date instead. Two places decide "has this target already been covered?"
     * by matching inspected_at against the session's inspection_date, so a log
     * left on the wrong day would make a round re-list people it had just
     * inspected.
     *
     * Done here rather than at each call site because there are nine of them
     * and the tenth would be written without remembering. The clock time is
     * kept, and when the row was really typed is still in its own created_at.
     *
     * Not covered: InspectionLog::insert(), which bypasses model events -
     * InspectionService::bulkPassRemaining() therefore asks the session for
     * the moment itself.
     */
    protected static function booted(): void
    {
        static::creating(function (self $log) {
            // Who entered this line. An area round is one round per department,
            // shift and day, and the system hands it to whoever opens it next,
            // so several people contribute to one session. Reading "who
            // inspected this" off the session therefore named whoever pressed
            // Start, for every line in the round.
            if (! $log->recorded_by && \Illuminate\Support\Facades\Auth::check()) {
                $log->recorded_by = \Illuminate\Support\Facades\Auth::id();
            }

            if (! $log->session_id) {
                return;
            }

            $session = $log->relationLoaded('session')
                ? $log->getRelation('session')
                : InspectionSession::find($log->session_id);

            if ($session?->isBackdated()) {
                $log->inspected_at = $session->inspectionMoment();
            }
        });
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * The department a finding against this log belongs to - who has to fix it.
     *
     * A person belongs to a department, so a personnel finding has always had
     * an owner. An area or a machine did not: nothing in the data said whose
     * room it was, so the corrective action fell back to the session's
     * department, and an area round takes that from whoever walked it. That is
     * always QA, so every area finding landed on QA to repair - the department
     * that inspects became the department that fixes, and the people who run
     * the room were never told.
     *
     * Rooms now carry a department. The session remains the fallback for rooms
     * nobody has assigned yet, so nothing changes until somebody says who owns
     * what.
     */
    public function owningDepartmentId(): ?int
    {
        if ($this->employee_id) {
            return $this->employee?->department_id ?? $this->session?->department_id;
        }

        // A machine belongs wherever it stands.
        $location = $this->location ?? $this->machine?->location;

        return $location?->department_id ?? $this->session?->department_id;
    }

    /**
     * Findings that belong to one of these departments.
     *
     * The filter half of owningDepartmentId(), kept beside it so the two
     * cannot drift: same priority, same answer, one as a value and one as a
     * WHERE clause. RepeatDefectsOwnershipTest walks every shape of log and
     * asserts they agree.
     *
     * Reports used to ask this question as
     * whereHas('session', fn ($q) => $q->where('department_id', $id)), which
     * is the department that WALKED the round, not the one that owns what was
     * found. An area round is stamped with whoever walked it, and that is QA -
     * so Production's rooms, Production's machines and the cost of repairing
     * them were all being reported as QA's, on every summary chart, the
     * offenders ranking and the money report alike.
     *
     * An empty list matches nothing rather than everything. A list is always a
     * restriction here; callers that mean "no filter" must not call this.
     *
     * @param  array<int, int>  $departmentIds
     */
    public function scopeOwnedByDepartments($query, array $departmentIds)
    {
        $ids = array_values(array_filter(array_map('intval', $departmentIds)));

        if (empty($ids)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($q) use ($ids) {
            // A finding against a person belongs to that person's department.
            // employees.department_id is NOT NULL, so this never falls through.
            $q->where(function ($person) use ($ids) {
                $person->whereNotNull('employee_id')
                    ->whereHas('employee', fn ($e) => $e->whereIn('department_id', $ids));
            })
            // Anything else belongs to the room it was found in; to the room
            // the machine stands in, when it names a machine; and only when no
            // room has been given an owner, to the round that found it.
            ->orWhere(function ($place) use ($ids) {
                $place->whereNull('employee_id')->where(function ($p) use ($ids) {
                    $p->whereHas('location', fn ($l) => $l->whereIn('department_id', $ids))
                        ->orWhere(function ($viaMachine) use ($ids) {
                            $viaMachine
                                ->whereDoesntHave('location', fn ($l) => $l->whereNotNull('department_id'))
                                ->whereHas('machine.location', fn ($l) => $l->whereIn('department_id', $ids));
                        })
                        ->orWhere(function ($viaSession) use ($ids) {
                            $viaSession
                                ->whereDoesntHave('location', fn ($l) => $l->whereNotNull('department_id'))
                                ->whereDoesntHave('machine.location', fn ($l) => $l->whereNotNull('department_id'))
                                ->whereHas('session', fn ($ss) => $ss->whereIn('department_id', $ids));
                        });
                });
            });
        });
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function checkpoint()
    {
        return $this->belongsTo(Checkpoint::class);
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function machine()
    {
        return $this->belongsTo(Machine::class);
    }

    public function session()
    {
        return $this->belongsTo(InspectionSession::class);
    }

    public function parentLog()
    {
        return $this->belongsTo(InspectionLog::class, 'parent_id');
    }

    public function rechecks()
    {
        return $this->hasMany(InspectionLog::class, 'parent_id');
    }

    public function verifier()
    {
        return $this->belongsTo(User::class, 'verifier_id');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function correctiveAction()
    {
        return $this->hasOne(CorrectiveAction::class);
    }

    /**
     * Check if this failed inspection log has been resolved.
     *
     * @return bool
     */
    public function isResolved(): bool
    {
        if ($this->result !== 'fail') {
            return false;
        }

        if (!$this->correctiveAction) {
            return false;
        }

        return in_array($this->correctiveAction->status, ['resolved', 'closed', 'verified']);
    }

    // Gap 3: Acknowledgement relationship
    public function acknowledgedBy()
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
