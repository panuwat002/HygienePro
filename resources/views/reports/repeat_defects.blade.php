<x-app-layout>
    @section('header', 'ปัญหาซ้ำซาก')

    <div class="container-fluid py-4">

        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-body p-4">
                <h5 class="fw-bold mb-1">จุดตรวจที่ไม่ผ่านซ้ำ ๆ</h5>
                <p class="small text-slate-600 mb-3" style="line-height: 1.6;">
                    นับตาม “จุดตรวจ × แผนกที่รับผิดชอบ” หนึ่ง “ครั้ง” คือหนึ่งรอบตรวจ
                    ไม่ใช่หนึ่งบรรทัด ถ้ารอบเดียวไม่ผ่านหลายเครื่อง จะนับเป็น 1 ครั้ง
                    แล้วบอกจำนวนจุดไว้ข้าง ๆ การตรวจซ้ำหลังทำความสะอาดใหม่ไม่นับเป็นครั้งใหม่
                </p>

                <form method="GET" class="row g-3 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label fw-bold">ช่วงเวลา</label>
                        <select name="days" class="form-select" onchange="this.form.submit()">
                            @foreach ([30 => '30 วันล่าสุด', 90 => '90 วันล่าสุด', 180 => '180 วันล่าสุด'] as $value => $label)
                                <option value="{{ $value }}" {{ $days === $value ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </form>
            </div>
        </div>

        @if ($expanded)
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                        <div>
                            <h5 class="fw-bold mb-1">{{ $expanded->checkpoint_title }}</h5>
                            <div class="small text-slate-600">
                                {{ $expanded->department_name }} ·
                                ไม่ผ่าน {{ $expanded->occasions }} ครั้ง ({{ $expanded->points }} จุด) ใน {{ $days }} วัน
                            </div>
                        </div>
                        <a href="{{ route('reports.repeat-defects', ['days' => $days]) }}" class="btn btn-sm btn-outline-secondary rounded-3">
                            <i class="bi bi-arrow-left"></i> กลับไปทั้งหมด
                        </a>
                    </div>

                    @if ($expanded->occasions > 1)
                        <div class="alert alert-warning border-0 rounded-3 small mb-3">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i>
                            เรื่องนี้เกิดซ้ำ การแก้ไขครั้งก่อนจึงยังไม่ได้ผล
                            ดู “สาเหตุ / การแก้ไข / การป้องกัน” ของแต่ละครั้งด้านล่าง
                            แล้วพิจารณาว่าต้องแก้ที่ต้นเหตุอะไร
                        </div>
                    @endif

                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 110px;">วันที่</th>
                                    <th style="width: 110px;">รอบ</th>
                                    <th>เป้าหมาย</th>
                                    <th>สิ่งที่พบ</th>
                                    <th>สาเหตุ / การแก้ไข / การป้องกัน</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($occurrences as $log)
                                    <tr>
                                        <td class="small">{{ $log->inspected_at?->format('d/m/Y') ?? '-' }}</td>
                                        <td class="small text-slate-600">{{ $log->session?->shift ?? '-' }}</td>
                                        <td class="small">
                                            @if ($log->employee)
                                                <i class="bi bi-person"></i> {{ $log->employee->fullname }}
                                            @elseif ($log->machine)
                                                <i class="bi bi-gear"></i> {{ $log->machine->name }}
                                                <span class="text-slate-500">({{ $log->machine->location?->location_name }})</span>
                                            @elseif ($log->location)
                                                <i class="bi bi-door-open"></i> {{ $log->location->location_name }}
                                            @else
                                                -
                                            @endif
                                            @if ($log->recorder)
                                                <div class="text-slate-500" style="font-size: .75rem;">
                                                    ตรวจโดย {{ $log->recorder->name }}
                                                </div>
                                            @endif
                                            @if ($log->rechecks->isNotEmpty())
                                                <div class="text-slate-500" style="font-size: .75rem;">
                                                    <i class="bi bi-arrow-repeat"></i>
                                                    ตรวจซ้ำอีก {{ $log->rechecks->count() }} ครั้ง (นับเป็นเรื่องเดียวกัน)
                                                </div>
                                            @endif
                                        </td>
                                        <td class="small">{{ $log->note ?: '-' }}</td>
                                        <td class="small">
                                            @if ($log->correctiveAction)
                                                <div><span class="text-slate-500">สาเหตุ:</span> {{ $log->correctiveAction->root_cause ?: '—' }}</div>
                                                <div><span class="text-slate-500">แก้ไข:</span> {{ $log->correctiveAction->action_taken ?: '—' }}</div>
                                                <div><span class="text-slate-500">ป้องกัน:</span> {{ $log->correctiveAction->preventive_action ?: '—' }}</div>
                                            @else
                                                <span class="text-slate-500">ยังไม่มีใบแก้ไข</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="text-center text-slate-500 py-3">ไม่พบรายการ</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>จุดตรวจ</th>
                                <th>แผนก</th>
                                <th class="text-center" style="width: 110px;">ครั้ง</th>
                                <th class="text-center" style="width: 100px;">จุด</th>
                                <th style="width: 120px;">ล่าสุด</th>
                                <th style="width: 60px;"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($rows as $row)
                                <tr class="{{ $row->occasions > 1 ? '' : 'text-slate-500' }}">
                                    <td>
                                        <span class="{{ $row->occasions > 1 ? 'fw-semibold' : '' }}">{{ $row->checkpoint_title }}</span>
                                        <span class="badge rounded-pill ms-1 {{ $row->checkpoint_type === 'person' ? 'bg-info-subtle text-info-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">
                                            {{ $row->checkpoint_type === 'person' ? 'บุคคล' : 'พื้นที่/เครื่องจักร' }}
                                        </span>
                                    </td>
                                    <td>{{ $row->department_name }}</td>
                                    <td class="text-center">
                                        @if ($row->occasions > 1)
                                            <span class="badge rounded-pill bg-warning text-dark">🔁 {{ $row->occasions }}</span>
                                        @else
                                            {{ $row->occasions }}
                                        @endif
                                    </td>
                                    <td class="text-center">{{ $row->points }}</td>
                                    <td class="small">{{ $row->last_seen?->format('d/m/Y') ?? '-' }}</td>
                                    <td class="text-end">
                                        <a class="btn btn-sm btn-outline-secondary rounded-3"
                                           href="{{ route('reports.repeat-defects', ['checkpoint' => $row->checkpoint_id, 'department' => $row->department_id, 'days' => $days]) }}">
                                            <i class="bi bi-chevron-right"></i>
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-slate-500 py-4">
                                        ไม่พบจุดตรวจที่ไม่ผ่านในช่วงเวลานี้
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
