# Random Audit ทั้งวัน + แจ้งเตือน LINE/Email — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** ให้ภารกิจสุ่มตรวจของวันนี้ทำได้ทุกเวลาของวัน โดยไปสุ่มจาก**คนที่ปฏิบัติงานอยู่จริง ณ เวลานั้น** บันทึกว่าลงมือตรวจช่วงกะไหน และแจ้งเตือนผู้รับผิดชอบทาง email + LINE

**Architecture:** แยกสองคำถามที่เดิมตอบรวมกันจนผิด — *ตรวจใคร* ตอบด้วยการ์ดกะที่ช่วงเวลาครอบคลุม `now()` (`Shift::onDutyAt()` ตัวใหม่) ส่วน *ตรวจตอนช่วงไหน* ตอบด้วย `actual_shift = Shift::detectCurrent()` การผ่อนปรนเรื่องกะใน `coversShift()` เปิดให้เฉพาะรอบที่ `is_sampling = true` และไม่ใช่รอบย้อนหลัง เพื่อไม่ให้รอบประจำวันของแผนกปิดภารกิจที่ตั้งมาตรวจสอบแผนกนั้นเอง แจ้งเตือนเป็น command ตามเวลา 2 ตัว โดย LINE เช้าแทรกใน digest เดิมเพื่อไม่เปลืองโควตา

**Tech Stack:** Laravel 11, Pest, MySQL (UAT) / SQLite in-memory (test), LINE Messaging API push, Laravel Mail (markdown mailables)

**Spec:** [docs/superpowers/specs/2026-12-08-random-audit-all-day-design.md](../specs/2026-12-08-random-audit-all-day-design.md) — อ่าน §5, §6.2, §6.4 และ §9 ให้ครบก่อนเริ่ม ส่วนเหล่านี้ถูกแก้หลังการทวนสอบ

## Global Constraints

- คำศัพท์กะในคอลัมน์ `shift` และ `actual_shift` ใช้ชุดเดียวกัน: `'morning' | 'afternoon' | 'night'` (ไม่ใช่ `Shift::TYPE_*` ซึ่งเป็นภาษาไทย)
- `actual_shift` เก็บ**ค่าเดียวเสมอ** ห้ามเป็น list แม้ session จะคลุมการ์ดหลายใบที่ type ต่างกัน
- ตาราง `shifts` ไม่ได้มี 3 แถว แต่มี **42 การ์ด** กะละ 9 ชม. ทุกครึ่งชั่วโมงตั้งแต่ 03:00 ถึง 23:30 ([ShiftSeeder](../../../database/seeders/ShiftSeeder.php)) — กะบ่ายอย่างเดียวมี 12 ใบ ตั้งแต่ 12:30-21:30 ถึง 18:00-03:00 **ห้ามเลือกการ์ดด้วย `shift_type` เพื่อหาว่าใครทำงานอยู่**
- วันของภารกิจใช้ `RandomAudit::currentBusinessDate()` ไม่ใช่วันปฏิทิน
- สิทธิ์การทำภารกิจคงเดิมที่ `RandomAuditLoop::MIN_LEVEL = 4` — ห้ามแก้
- unique key `(department_id, audit_date, shift)` คงเดิม — ห้ามแก้
- **ห้ามแตะเส้นทาง claim เดิมที่กะตรงกัน** — `tests/Feature/BackdatedRoundRevivesAuditTest.php` ต้องเขียวตลอด
- `extension=snmp` ใน php.ini ต้องคงไว้ (แอปอื่นบนเครื่องใช้อยู่)
- PHP CLI บนเครื่องนี้พ่น SNMP MIB warning ออก stderr — ต่อท้ายคำสั่ง artisan ด้วย `2>nul` (PowerShell/cmd) หรือ `2>/dev/null` (bash)
- U: คือ UAT — แก้ไฟล์ = deploy ทันที commit ทุก task **และดู Task 1 Step 7 เรื่อง migration**

## Review Focus

จุดที่ spec บอกเป็นนัยแต่ไม่มี task ไหนทดสอบตรง ๆ — แต่ละข้อถูกผูกเป็นเทสต์ไว้ใน task ที่เป็นเจ้าของโค้ดแล้ว

1. **การ์ดกะข้ามเที่ยงคืน** — `onDutyAt()` ต้องจับการ์ด 18:00-03:00 ว่ากำลังทำงานอยู่ตอน 01:00 ถ้าพลาดข้อนี้ กะดึกจะตรวจไม่ได้ทั้งกะ → Task 2
2. **กะปัจจุบันไม่มีพนักงานลงเลย** — ต้องปฏิเสธ ไม่ใช่เปิดรอบเป้าหมาย 0 คน ซึ่งพอกดจบจะปิดภารกิจเป็น "ตรวจแล้ว" ทั้งที่ไม่ได้ตรวจใคร → Task 5
3. **รอบประจำวันของแผนกต้องไม่ปิดภารกิจผ่านเส้นทางข้ามกะ** — `MIN_LEVEL` เช็คแค่ระดับ หัวหน้าฝ่ายผลิตระดับ 4 เข้าเกณฑ์ → Task 3
4. **รอบย้อนหลังต้องไม่ได้ `actual_shift` จากนาฬิกาวันนี้** — จะกลายเป็นหลักฐานเท็จ → Task 3
5. **เตือน 15:00 กับภารกิจที่สุ่มได้กะบ่าย** — ตอนนั้นยังอยู่ในกะตัวเอง ห้ามส่งข้อความว่า "กะที่สุ่มได้ผ่านไปแล้ว" → Task 10

---

## Task 1: คอลัมน์ `actual_shift` และ label บน `RandomAudit`

**Files:**
- Create: `database/migrations/2026_12_08_090000_add_actual_shift_to_random_audits.php`
- Modify: `app/Models/RandomAudit.php`
- Test: `tests/Unit/RandomAuditShiftForNowTest.php`

**Interfaces:**
- Produces:
  - `RandomAudit::shiftForNow(): string` — ช่วงนาฬิกาปัจจุบัน `'morning'|'afternoon'|'night'` (คืน `Shift::detectCurrent()`)
  - `RandomAudit::isCrossShiftNow(): bool` — `shiftForNow() !== $this->shift`
  - `RandomAudit::labelForShiftKey(string $key): string` — label ไทยของคีย์กะใด ๆ
  - `$audit->actual_shift` (string, nullable), `$audit->actual_shift_label`

**หมายเหตุ:** `shiftForNow()` ใช้ตอบว่า *ลงมือตรวจช่วงไหน* เท่านั้น **ห้ามเอาไปใช้เลือกตัวพนักงาน** — นั่นเป็นงานของ `Shift::onDutyAt()` ใน Task 2

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
use App\Models\RandomAudit;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

it('reports the clock window the audit would be carried out in', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');
    expect(RandomAudit::factory()->make(['shift' => 'morning'])->shiftForNow())->toBe('morning');

    Carbon::setTestNow('2026-12-08 14:00:00');
    expect(RandomAudit::factory()->make(['shift' => 'morning'])->shiftForNow())->toBe('afternoon');
});

it('calls it cross-shift only when the clock window differs from the drawn shift', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');

    expect(RandomAudit::factory()->make(['shift' => 'morning'])->isCrossShiftNow())->toBeFalse()
        ->and(RandomAudit::factory()->make(['shift' => 'afternoon'])->isCrossShiftNow())->toBeTrue();
});

it('reads actual_shift back as a Thai label, and says nothing when it is unset', function () {
    expect(RandomAudit::factory()->make(['actual_shift' => 'afternoon'])->actual_shift_label)->toBe('กะบ่าย');
    expect(RandomAudit::factory()->make(['actual_shift' => null])->actual_shift_label)->toBe('');
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Unit/RandomAuditShiftForNowTest.php 2>nul`
Expected: FAIL — `Call to undefined method App\Models\RandomAudit::shiftForNow()`

- [ ] **Step 3: เขียน migration เพิ่ม `actual_shift`**

`Schema::table('random_audits', ...)` เพิ่ม `string('actual_shift')->nullable()->after('shift')`
คอมเมนต์ไว้ว่า NULL แปลว่า "ยังไม่มีใครเปิดภารกิจ" ไม่ใช่ "ตรวจตรงกะ" — แถวทั้งหมดก่อนหน้านี้เป็น NULL
`down()` ทำ `dropColumn`

- [ ] **Step 4: เพิ่มเมธอดใน `app/Models/RandomAudit.php`**

- ใส่ `'actual_shift'` ใน `$fillable`
- `labelForShiftKey(string $key): string` — ย้าย `match` จาก `getShiftLabelAttribute()` มาไว้ที่นี่
  แล้วให้ `getShiftLabelAttribute()` และ `getActualShiftLabelAttribute()` เรียกร่วมกัน (NULL → `''`)
- `shiftForNow()`, `isCrossShiftNow()`

- [ ] **Step 5: รันเทสต์ให้ผ่าน**

Run: `php artisan test tests/Unit/RandomAuditShiftForNowTest.php 2>nul`
Expected: PASS (3 tests)

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_12_08_090000_add_actual_shift_to_random_audits.php app/Models/RandomAudit.php tests/Unit/RandomAuditShiftForNowTest.php
git commit -m "feat(audit): record which shift a random audit was actually done in"
```

- [ ] **Step 7: รัน migration บนฐานข้อมูล UAT ทันที**

Run: `php artisan migrate 2>nul`
Expected: `2026_12_08_090000_add_actual_shift_to_random_audits` DONE
U: คือ UAT และการบันทึกไฟล์คือการ deploy — ถ้าโค้ด Task 4 ขึ้นก่อนที่คอลัมน์จะมีจริง ทุกการเปิดภารกิจจะ 500
**ถ้าคำสั่งนี้เข้าฐานข้อมูลไม่ได้ ให้หยุดและแจ้งผู้ใช้ อย่าทำ Task ต่อไป**

---

## Task 2: `Shift::onDutyAt()` — การ์ดกะที่กำลังปฏิบัติงานอยู่

**Files:**
- Modify: `app/Models/Shift.php`
- Test: `tests/Unit/ShiftOnDutyAtTest.php`

**Interfaces:**
- Produces: `Shift::onDutyAt(?int $departmentId = null, ?\Illuminate\Support\Carbon $at = null): \Illuminate\Database\Eloquent\Collection`
  — การ์ดกะที่ช่วง `start_time`–`end_time` ครอบคลุมเวลาที่ให้ (ค่าเริ่มต้น `now()`) กรองเฉพาะการ์ดกลาง (`department_id` NULL) กับการ์ดของแผนกนั้น และตัด `is_dayoff` ออก

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
use App\Models\Shift;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->morning = Shift::create(['shift_name' => 'กะเช้า 06.00-15.00', 'shift_type' => Shift::TYPE_MORNING, 'start_time' => '06:00:00', 'end_time' => '15:00:00']);
    $this->afternoon = Shift::create(['shift_name' => 'กะบ่าย 12.30-21.30', 'shift_type' => Shift::TYPE_AFTERNOON, 'start_time' => '12:30:00', 'end_time' => '21:30:00']);
    $this->late = Shift::create(['shift_name' => 'กะบ่าย 18.00-03.00', 'shift_type' => Shift::TYPE_AFTERNOON, 'start_time' => '18:00:00', 'end_time' => '03:00:00']);
});

afterEach(fn () => Carbon::setTestNow());

it('returns every card whose window covers the moment, across shift types', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    expect(Shift::onDutyAt()->pluck('id')->all())
        ->toEqualCanonicalizing([$this->morning->id, $this->afternoon->id]);
});

// Review Focus #1
it('counts a card that runs past midnight as on duty in the small hours', function () {
    Carbon::setTestNow('2026-12-09 01:00:00');

    expect(Shift::onDutyAt()->pluck('id')->all())->toContain($this->late->id);
});

it('leaves out a card that has not started yet', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    expect(Shift::onDutyAt()->pluck('id')->all())->not->toContain($this->late->id);
});

it('keeps a department to its own cards and the global ones', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');
    $other = Shift::create(['shift_name' => 'กะเช้า 06.00-15.00 (อีกแผนก)', 'shift_type' => Shift::TYPE_MORNING, 'start_time' => '06:00:00', 'end_time' => '15:00:00', 'department_id' => 999]);

    expect(Shift::onDutyAt(1)->pluck('id')->all())->not->toContain($other->id);
});

it('never offers a day-off card', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');
    $off = Shift::create(['shift_name' => 'วันหยุด', 'shift_type' => Shift::TYPE_DAYOFF, 'start_time' => '00:00:00', 'end_time' => '23:59:00', 'is_dayoff' => true]);

    expect(Shift::onDutyAt()->pluck('id')->all())->not->toContain($off->id);
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Unit/ShiftOnDutyAtTest.php 2>nul`
Expected: FAIL — `Call to undefined method App\Models\Shift::onDutyAt()`

- [ ] **Step 3: เขียน `onDutyAt()`**

ใช้เงื่อนไขช่วงเวลาชุดเดียวกับ `detectCurrentShift()` ที่มีอยู่แล้วในไฟล์นี้ (กะปกติ `start <= end`, กะข้ามคืน `start > end`)
แต่คืนทุกแถวแทน `->first()` เพิ่มการกรองแผนกและ `where('is_dayoff', false)`
ให้ `detectCurrentShift()` เรียก `onDutyAt()` แล้ว `->first()` เพื่อไม่ให้ตรรกะช่วงเวลามีสองสำเนา
**ไม่ต้องใส่ `Log::info` แบบที่ `detectCurrentShift()` ทำ** — เมธอดนี้ถูกเรียกต่อ request

- [ ] **Step 4: รันเทสต์ให้ผ่าน**

Run: `php artisan test tests/Unit/ShiftOnDutyAtTest.php 2>nul`
Expected: PASS (5 tests)

- [ ] **Step 5: Commit**

```bash
git add app/Models/Shift.php tests/Unit/ShiftOnDutyAtTest.php
git commit -m "feat(shift): ask which shift cards are actually on duty at a moment"
```

---

## Task 3: `coversShift()` — ผ่อนปรนเฉพาะรอบที่ตั้งใจ

**Files:**
- Modify: `app/Support/RandomAuditLoop.php` (`coversShift()`)
- Test: `tests/Feature/RandomAuditCrossShiftClaimTest.php`

**Interfaces:**
- Consumes: `Shift::onDutyAt()` จาก Task 2
- Produces: `coversShift()` สองเส้นทางตาม spec §6.2

**เส้นทางที่ 1 (ห้ามเปลี่ยน):** session คลุมกะเป้าหมาย → ผ่าน ไม่มีเงื่อนไขเพิ่ม
**เส้นทางที่ 2 (ใหม่):** session คลุมการ์ดที่ `onDutyAt()` คืนมา → ผ่านก็ต่อเมื่อ `is_sampling === true` **และ** `! $session->isBackdated()`

`beforeEach` ตั้ง `Carbon::setTestNow('2026-12-08 14:00:00')` สร้าง department, QA supervisor level 4,
การ์ดกะเช้า 06:00-15:00 และกะบ่าย 12:30-21:30 และภารกิจ `['shift' => 'morning', 'audit_date' => '2026-12-08']`
โครง setup ลอกจาก `tests/Feature/BackdatedRoundRevivesAuditTest.php`

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
it('is claimed by a sampling round opened on the shift that is on duty', function () {
    $session = $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, true, null);

    expect($this->audit->refresh()->status)->toBe(RandomAudit::IN_PROGRESS)
        ->and($session->refresh()->random_audit_id)->toBe($this->audit->id);
});

// Review Focus #3
it('is not claimed by an ordinary round of the department that happens to be running', function () {
    $session = $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, false, null);

    expect($this->audit->refresh()->status)->toBe(RandomAudit::PENDING)
        ->and($session->refresh()->random_audit_id)->toBeNull();
});

it('is still claimed by an ordinary round of the drawn shift itself', function () {
    $session = $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->morning->id, false, null);

    expect($session->refresh()->random_audit_id)->toBe($this->audit->id);
});

// Review Focus #4
it('does not let a backdated round claim through the cross-shift path', function () {
    $old = RandomAudit::factory()->create([
        'department_id' => $this->dept->id, 'audit_date' => '2026-12-02',
        'shift' => 'morning', 'status' => RandomAudit::MISSED,
    ]);

    $session = $this->service->startSession(
        $this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, true, null,
        '2026-12-02', 'ได้รับตารางกะจากฝ่ายผลิตล่าช้า'
    );

    expect($old->refresh()->status)->toBe(RandomAudit::MISSED)
        ->and($session->refresh()->random_audit_id)->toBeNull();
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Feature/RandomAuditCrossShiftClaimTest.php 2>nul`
Expected: FAIL — เทสต์แรกพัง `random_audit_id` เป็น null

- [ ] **Step 3: แก้ `coversShift()`**

เก็บการเทียบสองชั้นเดิม (raw token แล้วค่อย canonical `shift_type`) ไว้สำหรับกะเป้าหมาย
เพิ่มเส้นทางที่สองที่เทียบ `shift_ids` ของ session กับ id ของการ์ดจาก `Shift::onDutyAt($audit->department_id)`
พร้อมเงื่อนไข `is_sampling` และ `! isBackdated()`
เขียนคอมเมนต์ว่าทำไมเส้นทางที่สองต้องมีเงื่อนไข — ไม่งั้นรอบประจำวันของแผนกจะปิดภารกิจที่ตั้งมาตรวจสอบแผนกนั้นเอง

- [ ] **Step 4: รันเทสต์ให้ผ่าน พร้อมเทสต์เดิมที่ต้องไม่พัง**

Run: `php artisan test tests/Feature/RandomAuditCrossShiftClaimTest.php tests/Feature/BackdatedRoundRevivesAuditTest.php 2>nul && php artisan test --filter=RandomAudit 2>nul`
Expected: PASS ทั้งหมด

- [ ] **Step 5: Commit**

```bash
git add app/Support/RandomAuditLoop.php tests/Feature/RandomAuditCrossShiftClaimTest.php
git commit -m "feat(audit): let a deliberate round on the shift now on duty answer for an audit"
```

---

## Task 4: `claim()` บันทึก `actual_shift`

**Files:**
- Modify: `app/Support/RandomAuditLoop.php` (`claim()`)
- Test: `tests/Feature/RandomAuditCrossShiftClaimTest.php` (เพิ่มในไฟล์เดิม)

**Interfaces:**
- Produces: หลัง `claim()` สำเร็จ `random_audits.actual_shift` มีค่าเสมอ

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
it('records the drawn shift when the round covers it', function () {
    $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->morning->id, false, null);

    expect($this->audit->refresh()->actual_shift)->toBe('morning');
});

it('records the clock window when the round crosses shifts', function () {
    $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, true, null);

    expect($this->audit->refresh()->actual_shift)->toBe('afternoon');
});

it('does not auto-close a cross-shift round the moment it opens', function () {
    $session = $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, true, null);

    expect($this->service->isStale($session))->toBeFalse();
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Feature/RandomAuditCrossShiftClaimTest.php 2>nul`
Expected: FAIL — `actual_shift` เป็น null

- [ ] **Step 3: เขียน `actual_shift` ใน `claim()`**

ใน `$audit->update([...])` เดิม เพิ่ม `'actual_shift' => $this->shiftInspectedBy($session, $audit)`
เพิ่ม private helper `shiftInspectedBy(InspectionSession $session, RandomAudit $audit): string`:
ถ้า session คลุมกะเป้าหมาย คืน `$audit->shift` มิฉะนั้นคืน `$audit->shiftForNow()`
**ห้ามใช้ `??=` แบบ `started_at`** — รอบใหม่ที่เปิดทับรอบที่ถูกทิ้ง ต้องเขียนค่าของรอบใหม่ลงไป

- [ ] **Step 4: รันเทสต์ให้ผ่าน**

Run: `php artisan test tests/Feature/RandomAuditCrossShiftClaimTest.php 2>nul`
Expected: PASS (7 tests)

- [ ] **Step 5: Commit**

```bash
git add app/Support/RandomAuditLoop.php tests/Feature/RandomAuditCrossShiftClaimTest.php
git commit -m "feat(audit): record the clock window a round actually inspected in"
```

---

## Task 5: ปุ่มเริ่มภารกิจเปิดรอบจากคนที่ปฏิบัติงานอยู่จริง

**Files:**
- Modify: `app/Http/Controllers/RandomAuditController.php` (`start()`)
- Test: `tests/Feature/StartRandomAuditCrossShiftTest.php`

**Interfaces:**
- Consumes: `Shift::onDutyAt()` (Task 2), `RandomAudit::isCrossShiftNow()`, `labelForShiftKey()`, `shiftForNow()` (Task 1)

`beforeEach` สร้าง department, QA supervisor level 4, การ์ดกะเช้า 06:00-15:00 และกะบ่าย 12:30-21:30,
ภารกิจ `['shift' => 'morning', 'audit_date' => '2026-12-08']` และ employee อย่างน้อยหนึ่งคนในแต่ละการ์ด

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
it('opens the round on every card on duty, not on the cards of one shift type', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit))->assertRedirect();

    $session = InspectionSession::latest('id')->first();
    $keys = explode(',', $session->shift);

    expect($keys)->toEqualCanonicalizing(['custom_' . $this->morning->id, 'custom_' . $this->afternoon->id])
        ->and($session->random_audit_id)->toBe($this->audit->id);
});

it('says on screen that the round is crossing shifts', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit))
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'กะเช้า') && str_contains($m, 'กะบ่าย'));
});

// Review Focus #2
it('refuses rather than open a round with nobody to inspect', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');
    \App\Models\Employee::where('department_id', $this->dept->id)->update(['is_active' => false]);

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit))
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'ไม่มีพนักงาน'));

    expect(InspectionSession::count())->toBe(0)
        ->and($this->audit->refresh()->status)->toBe(RandomAudit::PENDING);
});

it('refuses when no shift card is on duty at all', function () {
    Carbon::setTestNow('2026-12-08 04:30:00');

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit))
        ->assertSessionHas('error');

    expect(InspectionSession::count())->toBe(0);
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Feature/StartRandomAuditCrossShiftTest.php 2>nul`
Expected: FAIL — session เปิดบนการ์ดกะเช้าทุกใบ

- [ ] **Step 3: แก้ `start()`**

- แทนที่ query `Shift::where('shift_type', $audit->shiftType())` ด้วย `Shift::onDutyAt($audit->department_id)`
  แล้ว map เป็น `'custom_' . $id` เหมือนเดิม
- ว่างเปล่า → error ว่าขณะนี้ไม่มีกะใดปฏิบัติงานอยู่ ให้ลองใหม่ในเวลาทำการ
- **ตรวจก่อนเปิดรอบว่ามีคนให้สุ่มจริง** โดยไม่ต้อง refactor `getTargetEmployees()`:
  สร้าง `InspectionSession` แบบยังไม่บันทึก แล้วถามมันตรง ๆ

```php
$probe = new \App\Models\InspectionSession([
    'department_id' => $audit->department_id,
    'shift' => $shiftKeys,
    'inspection_date' => $audit->audit_date,
]);

if ($probe->getTargetEmployees()->isEmpty()) {
    return back()->with('error', 'ขณะนี้ไม่มีพนักงานลงกะในแผนกนี้ จึงเปิดรอบสุ่มตรวจให้ไม่ได้ ...');
}
```

- ข้อความ success: เมื่อ `isCrossShiftNow()` ต่อท้ายว่าภารกิจสุ่มได้กะอะไรและตอนนี้เป็นช่วงกะอะไร
- เช็ค `$auditDate > $today` / `< $today` ที่มีอยู่เดิม **ห้ามแก้**

- [ ] **Step 4: รันเทสต์ให้ผ่าน**

Run: `php artisan test tests/Feature/StartRandomAuditCrossShiftTest.php tests/Feature/StartRandomAuditFromScheduleTest.php 2>nul`
Expected: PASS ทั้งสองไฟล์

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/RandomAuditController.php tests/Feature/StartRandomAuditCrossShiftTest.php
git commit -m "feat(audit): sample from the people actually on duty when the round opens"
```

---

## Task 6: การ์ดหน้า dashboard ต่อเข้ากับ `audits.start`

**Files:**
- Modify: `resources/views/dashboard.blade.php:66-80`
- Test: `tests/Feature/DashboardRandomAuditCardTest.php`

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
it('posts the personnel button to the audit start route', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');

    $this->actingAs($this->supervisor)->get('/dashboard')
        ->assertSee(route('audits.start', $this->audit), false);
});

it('tells the supervisor the round will use whoever is on duty once the drawn shift has gone by', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    $this->actingAs($this->supervisor)->get('/dashboard')->assertSee('ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้ได้');
});

it('says nothing about crossing shifts while the drawn shift is still the clock window', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');

    $this->actingAs($this->supervisor)->get('/dashboard')->assertDontSee('ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้ได้');
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Feature/DashboardRandomAuditCardTest.php 2>nul`
Expected: FAIL — ไม่เจอ route ในหน้า

- [ ] **Step 3: แก้การ์ด**

- ปุ่ม **ตรวจพนักงาน** เปลี่ยนเป็น `<form method="POST" action="{{ route('audits.start', $audit) }}">` + `@csrf`
  พร้อม `onsubmit` confirm แบบเดียวกับ `resources/views/audits/index.blade.php:140`
- ปุ่ม **ตรวจเครื่องจักร** / **ตรวจพื้นที่** คงเป็นลิงก์เดิม (spec §8 — นอกขอบเขต)
- บรรทัดกะ: เมื่อ `$audit->isCrossShiftNow()` ต่อท้าย `· เลยกะที่สุ่มได้แล้ว → ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้ได้`

- [ ] **Step 4: รันเทสต์ให้ผ่าน**

Run: `php artisan test tests/Feature/DashboardRandomAuditCardTest.php 2>nul`
Expected: PASS (3 tests)

- [ ] **Step 5: Commit**

```bash
git add resources/views/dashboard.blade.php tests/Feature/DashboardRandomAuditCardTest.php
git commit -m "fix(audit): wire the dashboard card's personnel button to the audit it names"
```

---

## Task 7: ตารางสัปดาห์แสดงช่วงกะที่ลงมือตรวจจริง

**Files:**
- Modify: `resources/views/audits/index.blade.php:79`
- Test: `tests/Feature/RandomAuditPageTest.php` (เพิ่มในไฟล์เดิม)

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
it('shows the window actually inspected beside the drawn shift when they differ', function () {
    RandomAudit::factory()->create([
        'department_id' => $this->dept->id, 'shift' => 'morning',
        'actual_shift' => 'afternoon', 'status' => RandomAudit::COMPLETED,
    ]);

    $this->actingAs($this->supervisor)->get(route('audits.index'))
        ->assertSee('ตรวจจริง: กะบ่าย')->assertSee('ข้ามกะ');
});

it('does not claim a cross-shift round when the shifts match', function () {
    RandomAudit::factory()->create([
        'department_id' => $this->dept->id, 'shift' => 'morning',
        'actual_shift' => 'morning', 'status' => RandomAudit::COMPLETED,
    ]);

    $this->actingAs($this->supervisor)->get(route('audits.index'))->assertDontSee('ข้ามกะ');
});

it('says nothing about the actual shift for rows recorded before the column existed', function () {
    RandomAudit::factory()->create([
        'department_id' => $this->dept->id, 'shift' => 'morning',
        'actual_shift' => null, 'status' => RandomAudit::COMPLETED,
    ]);

    $this->actingAs($this->supervisor)->get(route('audits.index'))
        ->assertDontSee('ข้ามกะ')->assertDontSee('ตรวจจริง:');
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Feature/RandomAuditPageTest.php 2>nul`
Expected: FAIL — ไม่เจอ "ตรวจจริง:"

- [ ] **Step 3: แก้คอลัมน์ "กะ"**

แสดง `{{ $audit->shift_label }}` เหมือนเดิม และเฉพาะเมื่อ `actual_shift` ไม่ใช่ null **และ** ต่างจาก `shift`
ให้เพิ่มบรรทัดรอง `ตรวจจริง: {{ $audit->actual_shift_label }}` พร้อม badge `ข้ามกะ`
เลือกสีให้เข้ากับชุด `$badges` ด้านบนของไฟล์

- [ ] **Step 4: รันเทสต์ให้ผ่าน**

Run: `php artisan test tests/Feature/RandomAuditPageTest.php 2>nul`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add resources/views/audits/index.blade.php tests/Feature/RandomAuditPageTest.php
git commit -m "feat(audit): show on the weekly schedule which window was actually inspected"
```

---

## Task 8: email แจ้งภารกิจของวันนี้ ตอน 07:30

**Files:**
- Create: `app/Mail/RandomAuditTodayReport.php`
- Create: `resources/views/emails/audits/today.blade.php`
- Create: `app/Console/Commands/NotifyTodaysAudits.php`
- Modify: `app/Models/User.php`, `routes/console.php`
- Test: `tests/Feature/RandomAuditTodayEmailTest.php`

**Interfaces:**
- Produces: artisan `audit:notify-today`; `new RandomAuditTodayReport(\Illuminate\Support\Collection $audits)`; preference key `email_random_audit` (default `true`)

**ผู้รับ:** user ที่ `level >= RandomAuditLoop::MIN_LEVEL` หรือ `isAdmin()` ที่มี email และ `wantsEmailFor('email_random_audit')`
กรองรายการต่อผู้รับตามขอบเขตที่เขาเห็น: `isAdmin()`/`hasGlobalVisibility()` เห็นทุกแผนก คนอื่นเห็นแผนกตัวเอง + sub-department
ผู้รับที่ไม่เหลือภารกิจในขอบเขตตัวเอง ไม่ต้องส่ง — หัวหน้าฝ่ายผลิตระดับ 4 จึงได้เมลเฉพาะของแผนกตัวเอง ไม่ใช่ทั้งโรงงาน

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
use Illuminate\Support\Facades\Mail;

it('mails QA supervisors the audits drawn for today', function () {
    Mail::fake();

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($this->supervisor->email));
});

it('sends nothing when no audit is drawn for today', function () {
    Mail::fake();
    $this->audit->delete();

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNothingSent();
});

it('respects a supervisor who has switched this email off', function () {
    Mail::fake();
    $this->supervisor->update(['notification_preferences' => ['email_random_audit' => false]]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNotSent(RandomAuditTodayReport::class);
});

it('leaves out an inspector below the level that may satisfy an audit', function () {
    Mail::fake();
    $inspector = User::create([
        'name' => 'Inspector', 'email' => 'insp@example.com', 'password' => bcrypt('x'),
        'role' => 'inspector', 'level' => 2, 'department_id' => $this->dept->id,
    ]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNotSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($inspector->email));
});

it('does not mail a department head about another department\'s audit', function () {
    Mail::fake();
    $otherDept = Department::create(['dept_name' => 'Warehouse', 'dept_code' => 'WH', 'visibility_type' => 'isolated']);
    $head = User::create([
        'name' => 'WH Head', 'email' => 'wh@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $otherDept->id,
    ]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNotSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($head->email));
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Feature/RandomAuditTodayEmailTest.php 2>nul`
Expected: FAIL — `The command "audit:notify-today" does not exist.`

- [ ] **Step 3: เพิ่ม `'email_random_audit' => true` ใน `$defaults` ของ `User::wantsEmailFor()`**

- [ ] **Step 4: สร้าง Mailable และ view**

`RandomAuditTodayReport extends Mailable` รับ `$audits` เป็น public property
subject `'🎯 ภารกิจสุ่มตรวจวันนี้ (' . date('d/m/Y') . ')'`, `markdown: 'emails.audits.today'`
โครงตาม `app/Mail/CAROverdueReport.php`
view ลิสต์ แผนก / กะที่สุ่มได้ / จำนวนที่ต้องสุ่ม และปุ่มลิงก์ไป `route('audits.index')`
บอกด้วยว่าถ้าไม่ว่างตามกะที่สุ่มได้ ตรวจช่วงอื่นของวันเดียวกันได้

- [ ] **Step 5: สร้าง command `NotifyTodaysAudits`**

signature `audit:notify-today`
`RandomAudit::with('department')->where('audit_date', RandomAudit::currentBusinessDate())->open()->get()`
ว่าง → `info()` แล้ว return SUCCESS

- [ ] **Step 6: เพิ่ม `Schedule::command('audit:notify-today')->dailyAt('07:30');` ใน `routes/console.php`**

วางใกล้ `audit:close-missed` พร้อมคอมเมนต์ว่าทำไมต้องหลัง 07:00

- [ ] **Step 7: รันเทสต์ให้ผ่าน**

Run: `php artisan test tests/Feature/RandomAuditTodayEmailTest.php 2>nul`
Expected: PASS (5 tests)

- [ ] **Step 8: Commit**

```bash
git add app/Mail/RandomAuditTodayReport.php resources/views/emails/audits/today.blade.php app/Console/Commands/NotifyTodaysAudits.php app/Models/User.php routes/console.php tests/Feature/RandomAuditTodayEmailTest.php
git commit -m "feat(audit): mail QA supervisors the audits drawn for today"
```

---

## Task 9: LINE digest เช้าพูดถึงภารกิจสุ่มตรวจ

**Files:**
- Modify: `app/Notifications/DailyDigestLineNotification.php`
- Test: `tests/Feature/DailyDigestMentionsAuditsTest.php`

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
it('names today\'s random audits in the morning digest', function () {
    $message = (new DailyDigestLineNotification())->toLine(null);

    expect($message)->toContain('ภารกิจสุ่มตรวจวันนี้')->toContain($this->dept->dept_name);
});

it('leaves the audit section out entirely when there is none today', function () {
    $this->audit->delete();

    expect((new DailyDigestLineNotification())->toLine(null))->not->toContain('ภารกิจสุ่มตรวจวันนี้');
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Feature/DailyDigestMentionsAuditsTest.php 2>nul`
Expected: FAIL — ไม่มีข้อความนั้นใน digest

- [ ] **Step 3: แทรกหัวข้อภารกิจสุ่มตรวจใน `toLine()`**

query เดียวกับ Task 8 วางใน block "🔥 งานด่วนที่ต้องรีบจัดการ"
ไม่มี → ข้ามทั้งหัวข้อ ห้ามพิมพ์ "0 แผนก" เพราะ digest นี้ออกทุกวัน และบรรทัดที่เป็นศูนย์คือสิ่งที่ทำให้คนเลิกอ่าน
ลิสต์ชื่อแผนกกับกะที่สุ่มได้ ไม่เกิน 5 แผนก เกินนั้นสรุปเป็นจำนวน

- [ ] **Step 4: รันเทสต์ให้ผ่าน**

Run: `php artisan test tests/Feature/DailyDigestMentionsAuditsTest.php 2>nul`
Expected: PASS (2 tests)

- [ ] **Step 5: Commit**

```bash
git add app/Notifications/DailyDigestLineNotification.php tests/Feature/DailyDigestMentionsAuditsTest.php
git commit -m "feat(audit): name today's audits in the 08:00 LINE digest"
```

---

## Task 10: เตือนซ้ำตอน 15:00 — สองถ้อยคำ เฉพาะที่ยังไม่มีใครแตะ

**Files:**
- Create: `app/Console/Commands/RemindPendingAudits.php`
- Create: `app/Notifications/PendingRandomAuditLineNotification.php`
- Create: `app/Mail/RandomAuditPendingReminder.php`
- Create: `resources/views/emails/audits/pending_reminder.blade.php`
- Modify: `routes/console.php`
- Test: `tests/Feature/RandomAuditAfternoonReminderTest.php`

**Interfaces:**
- Consumes: `RandomAudit::isCrossShiftNow()`, `labelForShiftKey()` (Task 1); preference `email_random_audit` (Task 8)
- Produces: artisan `audit:remind-pending`; `new PendingRandomAuditLineNotification(\Illuminate\Support\Collection $audits)`

- [ ] **Step 1: เขียนเทสต์ที่ยังไม่ผ่าน**

```php
it('reminds by email and LINE when an audit is still untouched', function () {
    Mail::fake(); Notification::fake();
    Carbon::setTestNow('2026-12-08 15:00:00');

    $this->artisan('audit:remind-pending')->assertSuccessful();

    Mail::assertSent(RandomAuditPendingReminder::class);
    Notification::assertSentOnDemand(PendingRandomAuditLineNotification::class);
});

it('tells a supervisor whose drawn shift has gone by that they may inspect whoever is on duty', function () {
    Carbon::setTestNow('2026-12-08 15:00:00');
    $audits = RandomAudit::with('department')->where('shift', 'morning')->get();

    expect((new PendingRandomAuditLineNotification($audits))->toLine(null))
        ->toContain('ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้แทนได้');
});

// Review Focus #5
it('does not tell a supervisor still inside the drawn shift that it has gone by', function () {
    Carbon::setTestNow('2026-12-08 15:00:00');
    $this->audit->update(['shift' => 'afternoon']);
    $audits = RandomAudit::with('department')->get();

    expect((new PendingRandomAuditLineNotification($audits))->toLine(null))
        ->not->toContain('ผ่านไปแล้ว');
});

it('sends nothing at all when every audit has been completed', function () {
    Mail::fake(); Notification::fake();
    $this->audit->update(['status' => RandomAudit::COMPLETED]);

    $this->artisan('audit:remind-pending')->assertSuccessful();

    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

it('does not pester somebody who is part-way through the round', function () {
    Mail::fake(); Notification::fake();
    $this->audit->update(['status' => RandomAudit::IN_PROGRESS]);

    $this->artisan('audit:remind-pending')->assertSuccessful();

    Mail::assertNothingSent();
    Notification::assertNothingSent();
});
```

- [ ] **Step 2: รันเทสต์ให้เห็นว่าไม่ผ่าน**

Run: `php artisan test tests/Feature/RandomAuditAfternoonReminderTest.php 2>nul`
Expected: FAIL — `The command "audit:remind-pending" does not exist.`

- [ ] **Step 3: สร้าง `PendingRandomAuditLineNotification`**

`via()` คืน `[LineMessagingChannel::class]`, constructor รับคอลเลกชันภารกิจที่ค้าง
**แยกสองกลุ่มด้วย `isCrossShiftNow()`**:
- เลยกะเป้าหมายแล้ว → ประโยค **"ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้แทนได้"**
- ยังอยู่ในกะเป้าหมาย → เตือนเฉย ๆ ว่ายังไม่ได้ทำ **ห้ามมีคำว่า "ผ่านไปแล้ว"**
กลุ่มไหนว่างให้ข้ามทั้งหัวข้อ รูปแบบตาม `app/Notifications/OverdueCARLineNotification.php`
ซึ่งมีคอมเมนต์อธิบายไว้แล้วว่าทำไมข้อความที่กล่าวหาผิดคนทำให้กลุ่มเลิกอ่าน

- [ ] **Step 4: สร้าง Mailable + view เตือนซ้ำ**

`RandomAuditPendingReminder` subject `'⏰ ภารกิจสุ่มตรวจยังไม่ได้ทำ (' . date('d/m/Y') . ')'`
แยกสองกลุ่มด้วยเกณฑ์เดียวกับ Step 3

- [ ] **Step 5: สร้าง command `RemindPendingAudits`**

signature `audit:remind-pending`
ดึงภารกิจของ `currentBusinessDate()` ที่ `status = RandomAudit::PENDING` เท่านั้น
ว่าง → return SUCCESS โดยไม่ส่งอะไร รวมถึง**ไม่แตะ LINE** (โควตา)
email: ผู้รับและการกรองขอบเขตแผนกเหมือน Task 8
LINE: `Notification::route(LineMessagingChannel::class, '')->notify(...)` ครั้งเดียว รวมทุกแผนก

- [ ] **Step 6: เพิ่ม `Schedule::command('audit:remind-pending')->dailyAt('15:00');` ใน `routes/console.php`**

- [ ] **Step 7: รันเทสต์ให้ผ่าน**

Run: `php artisan test tests/Feature/RandomAuditAfternoonReminderTest.php 2>nul`
Expected: PASS (5 tests)

- [ ] **Step 8: รันเทสต์ทั้งชุด**

Run: `php artisan test 2>nul`
Expected: PASS ทั้งหมด ไม่มี regression

- [ ] **Step 9: Commit**

```bash
git add app/Console/Commands/RemindPendingAudits.php app/Notifications/PendingRandomAuditLineNotification.php app/Mail/RandomAuditPendingReminder.php resources/views/emails/audits/pending_reminder.blade.php routes/console.php tests/Feature/RandomAuditAfternoonReminderTest.php
git commit -m "feat(audit): remind at 15:00 about audits nobody has started"
```

---

## Task 11: ทำให้ LINE ส่งออกได้จริงบนเครื่อง UAT (ops)

ไม่มีเทสต์อัตโนมัติ — เป็นการตั้งค่าเครื่อง ตรวจผลด้วยคำสั่งจริง

**Files:**
- Modify: php.ini ของเครื่อง UAT (หา path ด้วย `php --ini`)
- Create: ไฟล์ CA bundle ที่ path ที่ php.ini ชี้อยู่

- [ ] **Step 1: ยืนยันอาการเดิม**

Run: `php artisan line:check 2>nul`
Expected: ล้มเหลวด้วย `cURL error 77 ... C:\PHP\cacert.pem`

- [ ] **Step 2: วางไฟล์ CA bundle**

ดาวน์โหลด `cacert.pem` จาก https://curl.se/ca/cacert.pem วางที่ `C:\PHP\cacert.pem`
วางที่ path เดิมแทนการแก้ path เพื่อแตะ php.ini ให้น้อยที่สุด

- [ ] **Step 3: ยืนยันว่า php.ini ชี้ถูกทั้งสองคีย์**

Run: `php -i 2>nul | grep -i "curl.cainfo\|openssl.cafile"`
Expected: ทั้งสองคีย์ชี้ไปไฟล์ที่เพิ่งวาง
`openssl.cafile` ว่าง → เพิ่มบรรทัดใน php.ini **ห้ามแตะบรรทัด `extension=snmp`**

- [ ] **Step 4: restart PHP และ queue worker แล้วทดสอบส่งจริง**

Run: `php artisan line:test 2>nul`
Expected: ส่งสำเร็จ ไม่มี error 77 และเห็นข้อความทดสอบในกลุ่ม LINE
ขึ้น `monthly limit` = TLS ผ่านแล้วแต่โควตาหมด → **บันทึกไว้ แจ้งผู้ใช้ และอย่าประกาศว่าส่วน LINE ตรวจรับแล้ว**

- [ ] **Step 5: ยิง command ใหม่ด้วยมือเพื่อดูข้อความจริง**

Run: `php artisan audit:notify-today 2>nul && php artisan audit:remind-pending 2>nul`
Expected: email ถึงกล่องจริง และ (ถ้าโควตาเหลือ) ข้อความใน LINE group อ่านรู้เรื่อง

- [ ] **Step 6: บันทึกผลลง spec §6.9 แล้ว commit**

php.ini และ cacert.pem อยู่นอก repo — ไม่ต้อง commit

```bash
git add docs/superpowers/specs/2026-12-08-random-audit-all-day-design.md
git commit -m "docs(audit): record the CA bundle fix that put LINE back in service"
```
