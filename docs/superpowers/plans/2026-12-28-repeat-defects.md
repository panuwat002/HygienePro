# ปัญหาซ้ำซาก Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** Make a repeating defect visible — a "ซ้ำครั้งที่ N" badge on the Corrective Action a department head is already working, and a ปัญหาซ้ำซาก view grouping failures by checkpoint × department for QA.

**Architecture:** One class, `App\Support\RepeatDefects`, owns the counting. It answers two questions from the same grouped query — "how many times has this CAR's checkpoint failed in this department" and "what are all the repeating checkpoint × department pairs". The CAR page and the new report page both read from it; neither counts anything itself.

**Tech Stack:** Laravel 11, Eloquent, Blade, Pest. Tests run on SQLite in-memory; UAT runs MySQL — no raw SQL that only one of them accepts.

**Status:** implemented 2026-12-28. Task 1 `3f0496a`, report `c924da0`, badge `67587e9`, plus `2a0f6fe` for a pre-existing bug the drill-down uncovered.

**Spec:** `docs/superpowers/specs/2026-12-28-repeat-defects-design.md` — read §7.1, §7.2 and §12 before Task 1. §12 records a builder check that corrected the group key; an earlier draft of §7.1 named the wrong column, and that correction is the reason for several decisions below.

## Global Constraints

- A repeat group is `(checkpoint_id, owning department)` over `inspection_logs` where `result = 'fail'`.
- **The owning department is `InspectionLog::owningDepartmentId()`** — the employee's department for a personnel finding, the room's for a machine or area finding, the session's only as a fallback. **Not** `session.department_id`: that is the bug `owningDepartmentId()`'s own docblock records being fixed, and it would file Production's room defects under QA.
- **Rows with `parent_id` not null are excluded from every count.** They are re-clean rechecks of a problem already counted.
- **One "ครั้ง" is one session, not one row.** The headline figure is `COUNT(DISTINCT session_id)`; total failed points is a secondary figure.
- Group by `checkpoint_id`; display the `checkpoint_title_snapshot` of the most recent occurrence in the group.
- Default window: **90 days**. Selectable on the report page: 30 / 90 / 180.
- All three kinds of failure count: personnel, machine, area. No filter on target type.
- Sub-departments are their own rows, never rolled into the parent.
- Every department comparison uses `$user->scopedDepartmentId()`, never the raw nullable `$user->department_id`. **An empty department list is a restriction matching nothing, never "see everything"** — unrestricted visibility is a separate explicit flag.
- Dates render `d/m/Y`.
- No N+1: the CAR page resolves every badge from one query.

## Review Focus

1. **The group key.** A machine finding in a Production room, walked by a QA inspector, belongs to Production. `session.department_id` says QA. A test must pin the owning department using a session whose department differs, so a later reader cannot "simplify" the joins back into the bug. → Task 1.
2. **A recheck that fails again.** One stubborn defect, re-cleaned and re-inspected twice, is three `result='fail'` rows. It must read as one occurrence, not "ซ้ำครั้งที่ 3". → Task 1.
3. **An area round that fails one checkpoint at twelve machines.** Twelve rows, one morning. The badge must say one occurrence and twelve points, not "ซ้ำครั้งที่ 12". → Task 1.
4. **A user with no department.** `users.department_id` is nullable and `departmentsAnsweredFor()` returns `[]` for it; a plain list-means-filter API would show that user the whole plant. They must see zero rows. → Task 1, Task 3.
5. **A level-4 department head following the badge's link.** They are the audience for Goal 1 and they fail `view-reports`. The link must open, scoped to their own department tree. → Task 3.

---

### Task 1: The counting class

**Files:**
- Create: `app/Support/RepeatDefects.php`
- Test: `tests/Feature/RepeatDefectsTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces:
  - `RepeatDefects::forLogs(Collection $logs, int $windowDays = 90): array` — keyed by `inspection_logs.id`, each value `['occurrence' => int, 'occasions' => int, 'points' => int, 'checkpoint_id' => int, 'department_id' => ?int]`. `occasions` is the number of distinct sessions in the group within the window; `points` is the number of failed rows; `occurrence` is the 1-based rank of **this log's session** among the group's distinct sessions ordered by their earliest `inspected_at`. A log in a group of one gets `occasions => 1`.
  - `RepeatDefects::grouped(bool $unrestricted, array $departmentIds = [], int $windowDays = 90): Collection` — one row per group, each carrying `checkpoint_id`, `checkpoint_title`, `checkpoint_type`, `department_id`, `department_name`, `occasions`, `points`, `last_seen` (Carbon). Sorted by `occasions` descending, then `last_seen` descending. `$unrestricted = true` ignores `$departmentIds`; `$unrestricted = false` restricts to them, and an empty list matches nothing.
  - `RepeatDefects::occurrences(int $checkpointId, ?int $departmentId, int $windowDays = 90): Collection` — the parent `InspectionLog` records behind one group, newest first, with `employee`, `machine.location`, `location`, `session`, `rechecks` and `correctiveAction` loaded.

- [x] **Step 1: Write the failing tests**

```php
// tests/Feature/RepeatDefectsTest.php
it('groups failures by checkpoint and owning department', ...)
    // two fails, same checkpoint, same department → one group, occasions 2

it('attributes a machine finding to the room department, not the session department', ...)
    // session.department_id = QA, machine's location.department_id = Production
    // → the group's department_id is Production          ← Review Focus 1

it('attributes a personnel finding to the employee department', ...)
    // employee.department_id = Packing, session.department_id = QA → Packing

it('falls back to the session department for a room with no department', ...)
    // location.department_id null → the session's department

it('keeps the same checkpoint in two departments apart', ...)
    // → two groups, occasions 1 each

it('counts a sub-department separately from its parent', ...)
    // ห้องแคะ (parent_department_id = Production) → its own row

it('keeps a renamed checkpoint as one group and shows the newer title', ...)
    // snapshots 'เล็บสั้น' then 'เล็บสั้น ตะไบเรียบร้อย'
    // → one group, occasions 2, checkpoint_title is the newer snapshot

it('counts personnel, machine and area failures alike', ...)
    // one of each in one department → three groups, all present

it('ignores anything that is not a fail', ...)
    // pass, no_production, absent → no groups

it('does not count a recheck as its own occurrence', ...)
    // a fail, then a child fail with parent_id set
    // → occasions 1, points 1                            ← Review Focus 2

it('counts one round that failed many machines as a single occurrence', ...)
    // 12 fail rows, one checkpoint, one session
    // → occasions 1, points 12                           ← Review Focus 3

it('includes a failure exactly at the window edge and excludes one past it', ...)
    // subDays(90) counted; subDays(91) not

it('ranks occurrences by their session, oldest first', ...)
    // three sessions in one group → forLogs gives occurrence 1, 2, 3
    // two logs from the same session → the same occurrence number

it('shows every department when told it is unrestricted', ...)
    // grouped(true, []) → all groups

it('shows nothing for a restricted caller with an empty department list', ...)
    // grouped(false, []) → empty                         ← Review Focus 4
```

- [x] **Step 2: Run them to verify they fail**

Run: `php artisan test tests/Feature/RepeatDefectsTest.php 2>/dev/null`
Expected: FAIL — `Class "App\Support\RepeatDefects" not found`

- [x] **Step 3: Implement `App\Support\RepeatDefects`**

One grouped query over `inspection_logs`, with `result = 'fail'`, `parent_id` null, and `inspected_at >= now()->subDays($windowDays)`. Inner-join `inspection_sessions`; left-join `employees`, `locations` directly, and `locations` again through `machines`. The owning department is this expression, which mirrors `InspectionLog::owningDepartmentId()` exactly — the personnel branch must not consult a location, or a personnel log that also carries `location_id` will disagree with the PHP:

```sql
CASE WHEN inspection_logs.employee_id IS NOT NULL
     THEN COALESCE(employees.department_id, inspection_sessions.department_id)
     ELSE COALESCE(direct_loc.department_id, machine_loc.department_id, inspection_sessions.department_id)
END
```

Repeat that expression in `GROUP BY` alongside `checkpoint_id` rather than grouping by the select alias — both engines accept the expression, only one reliably accepts the alias. Select `COUNT(DISTINCT inspection_logs.session_id)`, `COUNT(*)` and `MAX(inspected_at)`.

`checkpoint_title` comes from the group's newest log's `checkpoint_title_snapshot`, falling back to `checkpoints.title` when null (older rows predate the column).

For `forLogs`, the same query grouped additionally by `session_id` yields each group's session list with its earliest `inspected_at`; rank those to get `occurrence`.

Reuse `CorrectiveActionController::departmentsAnsweredFor()`'s logic rather than writing a third copy — there are already two (that private method, and the `departmentsAnsweringFor()` static on `CorrectiveAction`). Moving one onto this class and having the old caller delegate is in scope.

- [x] **Step 4: Run them to verify they pass**

Run: `php artisan test tests/Feature/RepeatDefectsTest.php 2>/dev/null`
Expected: PASS

- [x] **Step 5: Run the whole suite**

Run: `php artisan test 2>/dev/null | tail -5`
Expected: no regressions — moving `departmentsAnsweredFor()` touches the CAR page

- [x] **Step 6: Commit**

```bash
git add app/Support/RepeatDefects.php app/Http/Controllers/CorrectiveActionController.php app/Models/CorrectiveAction.php tests/Feature/RepeatDefectsTest.php
git commit -m "feat(reports): count how often a checkpoint fails in one department"
```

---

### Task 2: The ปัญหาซ้ำซาก report

**Files:**
- Modify: `app/Providers/AppServiceProvider.php` — new gate beside `view-reports` (around line 119)
- Modify: `routes/web.php` — a route behind the new gate, near the reports group at line 123
- Modify: `app/Http/Controllers/ReportController.php` — new `repeatDefects(Request $request)`
- Create: `resources/views/reports/repeat_defects.blade.php`
- Modify: `resources/views/reports/index.blade.php:413` — a link beside the existing ผู้ผิดระเบียบสูงสุด button
- Test: `tests/Feature/RepeatDefectsReportTest.php`

**Interfaces:**
- Consumes: `RepeatDefects::grouped()` and `RepeatDefects::occurrences()` from Task 1.
- Produces: gate `view-repeat-defects`; route name `reports.repeat-defects`, accepting optional `days`, `checkpoint` and `department` query parameters. Task 3's badge links to this route, so this task comes first.

- [x] **Step 1: Write the failing tests**

```php
it('lists repeating checkpoints with their department, occasions and points', ...)
it('defaults to a 90 day window and honours ?days=', ...)
it('shows a QA supervisor every department', ...)
it('opens to a level 4 department head', ...)               // ← Review Focus 5
it('shows a level 4 head only their own department, its parent and its children', ...)
it('shows a user with no department nothing at all', ...)    // ← Review Focus 4
it('is closed to a level 3 user', ...)                       // expect 403
it('expands a group into its individual occurrences', ...)   // ?checkpoint=&department=
it('shows what was tried last time on each occurrence', ...)
    // the CAR's root_cause / action_taken / preventive_action appear
```

- [x] **Step 2: Run them to verify they fail**

Run: `php artisan test tests/Feature/RepeatDefectsReportTest.php 2>/dev/null`
Expected: FAIL — `Route [reports.repeat-defects] not defined`

- [x] **Step 3: Add the gate, the route, the controller method and the view**

The gate, `view-repeat-defects`: whoever passes `view-reports`, plus any user with `level >= 4`. Spec §7.2 carries the reasoning — `view-reports` needs `level >= 5` or `role = 'manager'`, which excludes the level-4 department head this feature exists for.

The controller decides visibility once: a `view-reports` holder is unrestricted; anyone else is restricted to `departmentsAnsweredFor($user->scopedDepartmentId())`, which is `[]` — and therefore nothing — for a user with no department. That pair becomes `grouped()`'s `$unrestricted` flag and `$departmentIds`.

The view is §7.3's table: window selector (30 / 90 / 180), then checkpoint with a type chip, department, occasions, points, last seen, and a per-row expander listing occurrences with their previous `root_cause` / `action_taken` / `preventive_action` and any rechecks nested beneath. Rows with one occasion render muted; they are shown, not hidden, so a sub-department's single failure can be compared against its parent's many.

- [x] **Step 4: Run them to verify they pass**

Run: `php artisan test tests/Feature/RepeatDefectsReportTest.php 2>/dev/null`
Expected: PASS

- [x] **Step 5: Run the whole suite**

Run: `php artisan test 2>/dev/null | tail -5`
Expected: no regressions

- [x] **Step 6: Commit**

```bash
git add app/Providers/AppServiceProvider.php routes/web.php app/Http/Controllers/ReportController.php resources/views/reports/repeat_defects.blade.php resources/views/reports/index.blade.php tests/Feature/RepeatDefectsReportTest.php
git commit -m "feat(reports): show which checkpoint keeps failing in which department"
```

---

### Task 3: The badge on a Corrective Action

**Files:**
- Modify: `app/Http/Controllers/CorrectiveActionController.php` — `index()`, where `$routableDepartments` is built (around line 101)
- Modify: `resources/views/corrective/index.blade.php:248` — the card header that prints the checkpoint title
- Test: `tests/Feature/RepeatDefectBadgeTest.php`

**Interfaces:**
- Consumes: `RepeatDefects::forLogs()` from Task 1, and the route `reports.repeat-defects` from Task 2.
- Produces: `$repeats`, keyed by `inspection_log_id`, added to the view's existing `compact(...)`.

- [x] **Step 1: Write the failing tests**

```php
it('shows no badge when the checkpoint has failed once', ...)
    // → does not see 'ซ้ำครั้งที่'

it('shows the repeat count from the second occurrence onward', ...)
    // two fails in two sessions, same checkpoint and owning department
    // → sees 'ซ้ำครั้งที่ 2'

it('counts only failures in the same owning department', ...)
    // same checkpoint failing in two departments → no badge on either

it('shows no badge to an operator below level 4', ...)
    // level 3 with one assigned CAR → does not see 'ซ้ำครั้งที่'

it('resolves every badge without a query per card', ...)
    // 10 CARs with repeats; assert the index request's query count stays
    // within a fixed budget of the one-CAR case plus a constant
```

- [x] **Step 2: Run them to verify they fail**

Run: `php artisan test tests/Feature/RepeatDefectBadgeTest.php 2>/dev/null`
Expected: FAIL — the badge text is absent

- [x] **Step 3: Build the map in `index()` and render it**

One call in the controller: `$repeats = RepeatDefects::forLogs($actions->pluck('log')->filter());`, guarded by the same viewer test `index()` already applies for department-wide visibility (`role` in supervisor/manager/admin, or `level >= 4`) — below that, pass an empty array.

In the view, when `($repeats[$action->inspection_log_id]['occasions'] ?? 1) > 1`, render inside the card header:

```
🔁 ซ้ำครั้งที่ {occurrence} ใน 90 วัน · {points} จุด   [ดูอีก {occasions - 1} ครั้ง]
```

The link goes to `route('reports.repeat-defects', ['checkpoint' => ..., 'department' => ..., 'days' => 90])`.

- [x] **Step 4: Run them to verify they pass**

Run: `php artisan test tests/Feature/RepeatDefectBadgeTest.php 2>/dev/null`
Expected: PASS

- [x] **Step 5: Run the whole suite**

Run: `php artisan test 2>/dev/null | tail -5`
Expected: no regressions

- [x] **Step 6: Commit**

```bash
git add app/Http/Controllers/CorrectiveActionController.php resources/views/corrective/index.blade.php tests/Feature/RepeatDefectBadgeTest.php
git commit -m "feat(car): say on a finding how often this has happened before"
```

---

## Notes for the executor

- **The report comes before the badge.** The badge links to the report's route; building it first leaves `route('reports.repeat-defects')` undefined and every CAR page test red.
- `php artisan test` on this machine takes roughly 3–5 minutes for the full suite. Task-scoped runs take seconds; use those between steps.
- Commands end with `2>/dev/null` because php.ini loads the snmp extension, which writes MIB warnings to stderr on every invocation. In Git Bash it is `2>/dev/null`, never `2>nul`.
- U: is the UAT deployment. Saving a file deploys it. MySQL is not reachable from this workspace — tests run on SQLite, so no `havingRaw` on a non-aggregate query and no MySQL-only syntax.
