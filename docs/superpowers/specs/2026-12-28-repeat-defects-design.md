# ปัญหาซ้ำซาก — making a repeating defect visible

**Status:** draft, awaiting approval
**Date:** 2026-12-28
**Asked for by:** HygienePro end users, relayed via Panuwat

---

## 1. Why this exists

A user asked for the rows in รายงานผู้ผิดระเบียบสูงสุด to be clickable, so
they could see what a person keeps getting wrong and analyse it.

Asked what happens today when QA notices someone failing the same thing
repeatedly, the answer was:

> "ยังไม่เคยมีใครทำอะไรเลยครับ เพราะดูไม่ออกว่าซ้ำ"

Nobody has ever acted on a repeating defect, because nobody can tell one is
repeating. That is the actual problem. A page you have to remember to open
would fail for exactly the same reason it fails today.

Asked further whether the worry is a repeat-offending person or a defect that
keeps recurring across a department, the answer was the second: a checkpoint
that keeps failing in one department points at training, equipment or a badly
written standard — something fixable at source — rather than at an individual.

**The thing being built is therefore: make "this has happened before" visible
at the moment someone is already obliged to act, and give QA a surface to see
the pattern across departments.**

## 2. What the system already does

Three findings from reading the code shaped this design.

**Every failure already becomes a Corrective Action.**
`InspectionService.php:774` and `AreaInspectionController.php:510` both call
`CorrectiveAction::firstOrCreate(['inspection_log_id' => $log->id], [...])`
whenever `result === 'fail'`. The CAR routes to the owning department and the
department head already works through them.

So the department head is *already told* about every individual failure. What
they are never told is that it is the fourth time this quarter. The missing
thing is context on something they already receive — not a new channel.

**A CAR's department comes from the session.**
`CorrectiveAction::getApprovalDepartmentId()` returns
`$this->log?->session?->department_id`. Parent/child rollup is handled by
`CorrectiveActionController::departmentsAnsweringFor()` (lines 160–175), which
returns the department, its children, and its parent.

**Aggregation by checkpoint already exists, and is blind to department.**
`ReportController::index()` builds `commonDefects` (line 93, grouped by
`checkpoint_id`) and `recurringAreas` (line 114, grouped by
`location_id + checkpoint_id`). Both are fixed at 30 days, capped at top-5, and
rendered as a chart. Critically, the department filter only applies when
`$isIsolated` is true — so an admin or QA user sees every department melted
together. "เล็บสั้น failed 12 times" cannot be told apart from "เล็บสั้น failed 12
times, all of them in ห้องเจาะมะพร้าว", which are completely different problems.

`ReportController::offenders()` (line 16) is the page the request came from. It
eager-loads every failing log per person/machine/area, then
`calculateOffenders()` (line 68) discards all of it except `count()`. It is
scoped to a single calendar month.

## 3. Goals

1. A department head, working a CAR, can see at a glance that this checkpoint
   has failed in their department before, how many times, and when — and can
   reach the previous occurrences in one click.
2. QA can see, across all departments, which checkpoint × department pairs keep
   recurring, over a window they choose, and drill into the occurrences.
3. The two share one definition of "a repeat" and one piece of counting code.

## 4. Non-goals

- No new notification channel. See §6, approach 3.
- No automatic escalation, severity change, or disciplinary record.
- No change to how CARs are created, assigned, resolved, verified or closed.
- No change to the existing `commonDefects` / `recurringAreas` charts. They stay
  as they are; the new view sits alongside them.
- Not per-person repeat tracking. The user explicitly redirected away from it.

## 5. Anti-goals — what would make this a failure even if it worked

- **A number nobody reads.** If the repeat badge is one more grey pill among
  many on a crowded CAR card, this changes nothing.
- **Alert fatigue.** The data is sparse (October 2026 had three employee
  failures in the whole month). Anything that fires constantly, or fires empty,
  gets muted and takes the real signal with it.
- **A second place to look.** If QA has to remember the new page exists, we have
  rebuilt the problem.

## 6. Approaches considered

**1. Mark repetition where the work already lands (chosen, with 2).**
Count prior occurrences of the same checkpoint in the same department and show
it on the CAR and on หน้าติดตามการแก้ไข.
*Trades off:* no new channel, no LINE quota cost, lands exactly when the
department head is obliged to act. But it is one CAR at a time — no cross-
department picture.

**2. A ปัญหาซ้ำซาก view: checkpoint × department (chosen, with 1).**
A grouped table with a selectable window, drill-down to the real occurrences,
and the department dimension the existing charts lack.
*Trades off:* gives QA the analysis surface they asked for and fixes the
department blindness. But it is passive — someone must open it, which is the
failure mode we are trying to escape. It is not sufficient alone, which is why
it ships with 1.

**3. Weekly digest to LINE/email (rejected for now).**
*Rejected because:* the LINE channel allows 300 messages a month and had ~136
left when last checked, and the underlying data is thin enough that most weeks
would produce an empty message. A channel that is usually empty is a channel
people mute. Revisit after two or three months of real usage, when §9 tells us
the actual volume.

**Decision:** 1 + 2 together, 3 deferred. Chosen by Panuwat on 2026-12-28.

## 7. The design

### 7.1 One definition of a repeat

A **repeat group** is `(checkpoint_id, department_id)` over a time window,
counting `inspection_logs` where `result = 'fail'`.

- **Grouped by `checkpoint_id`, not by `checkpoint_title_snapshot`.** *(my call)*
  Checkpoint titles get edited; grouping by the snapshot text would split one
  checkpoint's history in two the day somebody fixes a typo. The display uses
  the snapshot from the most recent occurrence, so the row reads as the
  checkpoint is worded today.
- **Department comes from `InspectionLog::owningDepartmentId()`** — the
  employee's department for a personnel finding, the room's department for a
  machine or area finding, and the session's department only as a fallback for
  a room nobody has assigned. *(Corrected 2026-12-28 after the builder check.
  An earlier draft of this section said `session.department_id` and cited
  `getApprovalDepartmentId()`; that was wrong on both counts.
  `getApprovalDepartmentId()` has one caller, `app/Traits/HasApprovals.php:37`,
  while the CAR page this badge appears on routes, authorises and counts by
  `owningDepartmentId()` throughout `CorrectiveActionController::index()`. The
  two genuinely differ: `InspectionController::startSession()` falls back to
  the inspector's own department, which is why `owningDepartmentId()`'s
  docblock records every area finding once landing on QA. Grouping by session
  would reintroduce exactly that bug inside the new report — Production's
  recurring room defects filed under QA, and a badge contradicting the
  department its own page routed the CAR to.)*
- **A re-clean recheck does not count as a separate occurrence.** A failed log
  re-inspected in a later session creates a new row with `parent_id` set
  (`InspectionService.php:737`, `AreaInspectionController.php:489`); if the
  recheck also fails there are two `result='fail'` rows for one unresolved
  problem. Only rows with `parent_id` null are counted; rechecks appear in the
  drill-down nested under the occurrence they belong to. *(my call — counting
  them would turn one stubborn defect re-checked twice into "ซ้ำครั้งที่ 3",
  which is the alert fatigue §5 names as a failure condition.)*
- **One "ครั้ง" is one occasion, not one failed row.** An area round writes one
  row per location × machine × checkpoint, so a single checkpoint failing at
  twelve machines in one morning is twelve rows but one event. The headline
  number counts **distinct sessions**; the total failed points rides alongside
  it as a secondary figure ("4 ครั้ง · 27 จุด"). *(my call — the badge says
  "ซ้ำครั้งที่ N", and that sentence is only true if N counts times. Breadth
  within one round still matters to Panuwat's "จุดตรวจเดิมพังทั้งแผนก", so it
  is reported, not discarded.)*
- Sub-departments are their own rows, not rolled into the parent. ห้องแคะ is an
  operational unit in its own right; merging it into Production would hide
  precisely the distinction this feature exists to show. A parent-department
  viewer still sees its children's rows via `departmentsAnsweringFor()`.
- **All three kinds of failure count toward a department's tally: personnel,
  machine and area.** *(Panuwat, 2026-12-28.)* A personnel checkpoint such as
  เล็บสั้น failing repeatedly in one department is a training signal about that
  department, which is the whole point of grouping this way — so there is no
  filter on target type. Checkpoints already carry a `type`, and grouping by
  `checkpoint_id` keeps person, machine and area checkpoints in separate rows
  on its own.
- The table shows each row's checkpoint type as a chip. *(my call — with all
  three kinds mixed in one list, "เล็บสั้น" and "พื้นสะอาด" need to be
  tellable apart at a glance.)*

### 7.2 The badge (approach 1)

On a CAR, when its checkpoint × department has more than one failure in the
window:

```
┌────────────────────────────────────────────────────────┐
│ CAR-00124   ห้องเจาะมะพร้าว · Production               │
│ เล็บสั้น ตะไบเรียบร้อย                                  │
│ ┌──────────────────────────────────────────┐           │
│ │ 🔁 ซ้ำครั้งที่ 4 ใน 90 วัน  [ดูอีก 3 ครั้ง] │           │
│ └──────────────────────────────────────────┘           │
│ สาเหตุราก: ______  การแก้ไข: ______                     │
└────────────────────────────────────────────────────────┘
```

- Shown from the **second** occurrence onward. *(my call: the user's whole
  problem is not seeing that something repeats; the second time is when it
  becomes a repeat. Severity is carried by colour, not by hiding the badge.)*
- "ดูอีก N ครั้ง" links into the view from §7.3, pre-filtered to this
  checkpoint and department.
- **Only on หน้าติดตามการแก้ไข** (`/corrective-actions`). §8's looser phrase
  "wherever CARs already appear" is not the instruction; CARs also render on
  `/verification` and are summarised on the dashboard, and each extra surface
  is its own batching, its own authorisation question and its own N+1 risk —
  `/verification` had three N+1 loops removed in `16bcd87`. *(my call: one
  surface. Adding others later is cheap once the counting class exists.)*
- **The badge appears only for a viewer who can follow it, and who can already
  see the findings it aggregates.** `/corrective-actions` sits behind `auth`
  alone, so an ordinary operator (level < 4) with one assigned CAR would
  otherwise see a count drawn from failures they cannot open. The badge renders
  for the same viewer the CAR page already grants department-wide visibility to
  — `role` in supervisor/manager/admin, or `level >= 4`, the test at
  `CorrectiveActionController::index()` — and for nobody else. *(my call.)*
- **The §7.3 view therefore cannot sit behind `view-reports` alone.** That gate
  is `isManager() || (isQA() && isSupervisor()) || isAdmin()`, and
  `isManager()` needs `role = 'manager'` or `level >= 5`. The department head
  in Goal 1 is the **level-4 supervisor** — they would see the badge and get a
  403 on the link, defeating the feature's main goal for its main audience. The
  new route gets its own gate, `view-repeat-defects`: whoever passes
  `view-reports`, plus any `level >= 4` user, with a level-4 viewer's rows
  restricted to `departmentsAnsweredFor()` — their own department, its parent
  and its children. *(my call, and it widens no access: the repeat view is an
  aggregation of exactly the CARs that page already shows that viewer in full.)*
- Counting must not run one query per CAR. The index page loads many CARs; the
  counts are fetched in a single grouped query for the whole page and looked up
  in memory.

### 7.3 The ปัญหาซ้ำซาก view (approach 2)

```
ช่วงเวลา: [90 วันล่าสุด ▾]

จุดตรวจ                  แผนก                 ครั้ง   ล่าสุด
เล็บสั้น ตะไบเรียบร้อย     Production           4     12/12/2026  ▸
เล็บสั้น ตะไบเรียบร้อย     Production (ห้องแคะ)  1     03/11/2026  ▸
พื้นสะอาด ไม่มีน้ำขัง       Packing              3     28/11/2026  ▸
```

Expanding a row lists the individual occurrences: date, shift, who recorded it,
the target (employee / machine / area), the note, and a link to the CAR.

- **Each occurrence also shows what was tried last time** — the CAR's
  `root_cause`, `action_taken` and `preventive_action`, blank where they were
  never filled in. *(my call, and the direct answer to Panuwat's own question,
  "หากเป็นเรื่องเดิมๆ จะทำอย่างไร". A repeat means the previous fix did not
  hold; the resolve form already asks "ระบุวิธีป้องกันไม่ให้เกิดปัญหานี้ซ้ำ"
  (`corrective/index.blade.php:623`), so the material QA needs is already
  recorded. Omitting it would make the drill-down a list of dates and a lot of
  clicking.)*
- A row's rechecks hang under the occurrence they belong to, marked as such,
  so a re-cleaned-and-failed-again target reads as one problem checked twice.

- Window selectable; **default 90 days, confirmed by Panuwat on 2026-12-28**.
  Long enough that a monthly pattern can appear twice, short enough to still be
  current.
- Rows with a count of 1 are shown but visually quiet; the page is about
  repetition, but hiding singletons would make the ห้องแคะ comparison above
  impossible to draw.
- Dates render `d/m/Y`, per the existing convention.

### 7.4 Where the code goes

A single class owns the counting — proposed `App\Support\RepeatDefects` — with
two entry points: one that returns counts for a set of CARs (for §7.2) and one
that returns the grouped rows (for §7.3). Neither the controller nor the view
computes anything.

## 8. Constraints

- **Department scoping is the known hazard in this codebase.** The
  `where('department_id', $user->department_id)` shape, with a nullable
  `users.department_id`, has compiled to `IS NULL` and leaked scope five times
  (random audit schedule, audit mail, dashboard card, `canAcknowledge`,
  `ApprovalRequest::pendingForUser`). Every department comparison here uses
  `scopedDepartmentId()` and an explicit `whereNotNull` where the column is
  nullable. A test must cover a user with no department seeing nothing.
- Reports are gated by `can:view-reports` (manager, QA supervisor, admin).
  **The new view gets its own gate instead** — see §7.2, which explains why
  `view-reports` excludes the department head this feature is for. The badge
  renders only for viewers the CAR page already shows the underlying findings
  to, so neither surface adds access to a fact a viewer could not already
  reach.
- **An empty department list must never mean "see everything."**
  `departmentsAnsweredFor()` returns `[]` for a null department, so an API
  where `[]` means "no filter" inverts the hazard above and shows a
  departmentless user every row in the plant. The counting class takes an
  explicit unrestricted flag; a list is always a restriction.
- UAT MySQL is not reachable from the development workspace; tests run on
  SQLite. Any raw SQL must work on both, or be expressed in Eloquent. (A
  `havingRaw` on a non-aggregate query was removed from the dashboard feed on
  2026-12-23 for exactly this reason.)
- The report page must not regress into N+1 queries. There is prior work here:
  three N+1 loops were taken off the verification page in `16bcd87`.

## 9. What we do not know yet

The real volume of repeats is unmeasured. A query was given to Panuwat to run
on a host with database access:

```sql
SELECT il.employee_id, il.checkpoint_title_snapshot, COUNT(*) AS times
FROM inspection_logs il
WHERE il.result = 'fail'
GROUP BY il.employee_id, il.checkpoint_title_snapshot
HAVING times > 1;
```

It has not come back yet. It does not block building either part, but it
decides whether approach 3 is ever worth revisiting, and it may change the
default window in §7.3.

## 10. Left to the builder

- Exact placement of the badge within the CAR card markup, and its colours at
  2, 3 and 4+ occurrences.
- Whether the drill-down in §7.3 expands inline or opens a panel.
- Query shape, as long as it holds to §8.

## 11. Settled with Panuwat

- 2026-12-28 — personnel failures count toward a department's tally alongside
  machine and area (§7.1).
- 2026-12-28 — 90 days is the right default window (§7.3).

Anything the builder check raises that only Panuwat can answer is added here
with its answer before this document is handed over.

## 12. Builder check, 2026-12-28

The check came back after Panuwat had said to start without waiting for it. It
found one error of fact and several under-specified decisions. Every one was
either answerable from the code or settleable without changing what Panuwat
asked for, so none went back as a question:

| Raised | Resolution |
|---|---|
| Department key is `owningDepartmentId()`, not the session | **Corrected in §7.1.** Verified: 9 call sites vs 1, and a docblock recording this exact bug. |
| A recheck (`parent_id`) double-counts one problem | **§7.1** — rechecks excluded from the count, shown nested in the drill-down. |
| One row ≠ one occasion for area rounds | **§7.1** — the headline counts sessions; failed points reported alongside. |
| The badge's audience 403s on its own link | **§7.2** — a `view-repeat-defects` gate, plus the badge rendering only for viewers who already see the findings. |
| Which surfaces get the badge | **§7.2** — หน้าติดตามการแก้ไข only. |
| Drill-down omits what was tried before | **§7.3** — `root_cause`, `action_taken`, `preventive_action` included. |
| Window default unrecorded in §10/§11 | Already settled: §11, 2026-12-28. |
| Badge ordinal on an older CAR | The occurrence's own ordinal, which is what the plan specifies. |
| `[]` from `departmentsAnsweredFor()` | **§8** — found while verifying the above; an empty list must not mean unrestricted. |

Factual correction carried over: §2's citation of "`departmentsAnsweringFor()`
at CorrectiveActionController lines 160-175" names the controller's private
`departmentsAnsweredFor()` (~line 150-172); `departmentsAnsweringFor()` is the
static on the model. Two copies of the same logic; the new support class should
use one of them rather than add a third.
