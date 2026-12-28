<x-app-layout>
    @section('header', 'รายงานมูลค่าความเสียหาย (Money Report)')

    <div class="py-4">
        <div class="container-fluid">
            <!-- Filter Header -->
            <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                <div class="card-body p-4">
                    <form action="{{ route('reports.money') }}" method="GET" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label fw-bold text-muted small">ประจำเดือน (Month)</label>
                            <input type="month" name="month" value="{{ $month }}" class="form-control form-control-lg rounded-3">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold text-muted small">แผนก (Department)</label>
                            <select name="department_id" class="form-select form-select-lg rounded-3">
                                <option value="">-- รวมทุกแผนก (All Departments) --</option>
                                @foreach($departments as $dept)
                                    <option value="{{ $dept->id }}" {{ $departmentId == $dept->id ? 'selected' : '' }}>
                                        {{ $dept->dept_code }} - {{ $dept->dept_name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4 d-flex gap-2">
                            <button type="submit" class="btn btn-primary btn-lg rounded-pill px-4 flex-grow-1 shadow-sm">
                                <i class="bi bi-search me-1"></i> ค้นหา
                            </button>
                            <a href="{{ route('reports.money.pdf', ['month' => $month, 'department_id' => $departmentId]) }}" target="_blank" class="btn btn-danger btn-lg rounded-pill px-4 shadow-sm">
                                <i class="bi bi-file-pdf me-1"></i> PDF
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            @if($unpricedCount > 0)
                {{-- Most findings have no price at all: neither the corrective
                     action's recorded loss nor the checkpoint's standing cost is
                     set, and no form in the app writes either one. Printing those
                     rows as ฿0.00 reads as "this defect cost nothing". Say what
                     the total does and does not include. The figure itself is
                     worked out in ReportController::moneyReport(), once. --}}
                <div class="alert alert-warning border-0 shadow-sm rounded-4 mb-4 d-flex align-items-start gap-3 p-4">
                    <i class="bi bi-exclamation-circle-fill fs-4 text-warning"></i>
                    <div>
                        <div class="fw-bold mb-1">ยังไม่ได้ตั้งมูลค่าความเสียหาย {{ number_format($unpricedCount) }} รายการ</div>
                        <div class="small">
                            ยอดรวมด้านล่างยังไม่ได้รวมรายการเหล่านี้ เพราะยังไม่มีใครระบุว่าจุดตรวจนั้นเสียหายเท่าไร
                            ตัวเลขที่เห็นจึงเป็นยอด<strong>ขั้นต่ำ</strong> ไม่ใช่ความเสียหายจริงทั้งหมด
                        </div>
                    </div>
                </div>
            @endif

            <!-- KPI Cards -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm rounded-4 bg-danger bg-opacity-10 border border-danger border-opacity-25 h-100">
                        <div class="card-body p-4 d-flex align-items-center">
                            <div class="bg-danger text-white rounded-circle p-3 me-3 d-flex align-items-center justify-content-center shadow-sm" style="width: 60px; height: 60px;">
                                <i class="bi bi-currency-dollar fs-2"></i>
                            </div>
                            <div>
                                <small class="text-muted fw-bold text-uppercase d-block mb-1">มูลค่าความสูญเสียประเมินรวม (Total Financial Loss)</small>
                                <h2 class="fw-bold text-danger mb-0">฿{{ number_format($totalLoss, 2) }}</h2>
                                <div class="small text-muted mt-1">
                                    บันทึกจริง ฿{{ number_format($recordedLoss, 2) }} ·
                                    ประเมิน ฿{{ number_format($estimatedLoss, 2) }}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm rounded-4 bg-warning bg-opacity-10 border border-warning border-opacity-25 h-100">
                        <div class="card-body p-4 d-flex align-items-center">
                            <div class="bg-warning text-dark rounded-circle p-3 me-3 d-flex align-items-center justify-content-center shadow-sm" style="width: 60px; height: 60px;">
                                <i class="bi bi-exclamation-triangle-fill fs-2"></i>
                            </div>
                            <div>
                                <small class="text-muted fw-bold text-uppercase d-block mb-1">จำนวนจุดบกพร่องที่เกิดความเสียหาย (Failed Defects)</small>
                                <h2 class="fw-bold text-dark mb-0">{{ number_format($logs->count()) }} รายการ</h2>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm rounded-4 bg-info bg-opacity-10 border border-info border-opacity-25 h-100">
                        <div class="card-body p-4 d-flex align-items-center">
                            <div class="bg-info text-white rounded-circle p-3 me-3 d-flex align-items-center justify-content-center shadow-sm" style="width: 60px; height: 60px;">
                                <i class="bi bi-pie-chart-fill fs-2"></i>
                            </div>
                            <div>
                                <small class="text-muted fw-bold text-uppercase d-block mb-1">เฉลี่ยต่อรายการ (Avg Loss per Defect)</small>
                                <h2 class="fw-bold text-info mb-0">฿{{ $logs->count() > 0 ? number_format($totalLoss / $logs->count(), 2) : '0.00' }}</h2>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Department Breakdowns & Data Table -->
            <div class="row g-4 mb-4">
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm rounded-4 h-100">
                        <div class="card-header bg-white py-3 border-0">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-building me-2 text-primary"></i>มูลค่าความเสียหายแยกตามแผนก</h6>
                        </div>
                        <div class="card-body p-0">
                            <ul class="list-group list-group-flush rounded-bottom-4">
                                @forelse($deptLosses as $rowName => $amt)
                                    <li class="list-group-item px-4 py-3">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <span class="fw-bold text-dark">{{ $rowName }}</span>
                                            <span class="badge bg-danger bg-opacity-10 text-danger fs-6 px-3 py-2 rounded-pill">฿{{ number_format($amt, 2) }}</span>
                                        </div>
                                        {{-- A share bar, so the biggest line is visible without reading every number. --}}
                                        <div class="progress rounded-pill" style="height: 6px;">
                                            <div class="progress-bar bg-danger bg-opacity-50"
                                                 style="width: {{ $totalLoss > 0 ? round(($amt / $totalLoss) * 100) : 0 }}%;"></div>
                                        </div>
                                    </li>
                                @empty
                                    <li class="list-group-item text-center text-muted py-4">ไม่มีข้อมูลความเสียหาย</li>
                                @endforelse
                            </ul>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm rounded-4 h-100">
                        <div class="card-header bg-white py-3 border-0">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-tags me-2 text-primary"></i>มูลค่าความเสียหายแยกตามหมวดปัญหา</h6>
                        </div>
                        <div class="card-body p-0">
                            <ul class="list-group list-group-flush rounded-bottom-4">
                                @forelse($categoryLosses as $rowName => $amt)
                                    <li class="list-group-item px-4 py-3">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <span class="fw-bold text-dark">{{ $rowName }}</span>
                                            <span class="badge bg-danger bg-opacity-10 text-danger fs-6 px-3 py-2 rounded-pill">฿{{ number_format($amt, 2) }}</span>
                                        </div>
                                        {{-- A share bar, so the biggest line is visible without reading every number. --}}
                                        <div class="progress rounded-pill" style="height: 6px;">
                                            <div class="progress-bar bg-danger bg-opacity-50"
                                                 style="width: {{ $totalLoss > 0 ? round(($amt / $totalLoss) * 100) : 0 }}%;"></div>
                                        </div>
                                    </li>
                                @empty
                                    <li class="list-group-item text-center text-muted py-4">ไม่มีข้อมูลความเสียหาย</li>
                                @endforelse
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Detail Logs Table -->
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-header bg-white py-3 border-bottom">
                    <h6 class="fw-bold text-dark mb-0"><i class="bi bi-list-check me-2 text-primary"></i>รายละเอียดรายการความเสียหาย</h6>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-4">วัน-เวลา</th>
                                <th>แผนก</th>
                                <th>เป้าหมาย</th>
                                <th>หัวข้อที่ตก (Defect)</th>
                                <th>การแก้ไข & มาตรการป้องกัน</th>
                                <th class="text-end pe-4">มูลค่าความเสียหาย (THB)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($logs as $log)
                                @php
                                    $target = $log->employee ? $log->employee->fullname : ($log->machine ? $log->machine->name : ($log->location ? $log->location->location_name : '-'));
                                @endphp
                                <tr>
                                    <td class="ps-4 small text-muted">{{ $log->inspected_at ? $log->inspected_at->format('d/m/Y H:i') : '-' }}</td>
                                    {{-- The department that owns the room, so this column agrees with
                                         the breakdown above it. It used to name the round's department,
                                         which for an area round is always QA. --}}
                                    <td class="fw-bold text-dark">{{ $departmentNames[$log->owningDepartmentId()] ?? '-' }}</td>
                                    <td>{{ $target }}</td>
                                    <td class="text-danger fw-bold">{{ $log->checkpoint->title ?? '-' }}</td>
                                    <td>
                                        @if($log->correctiveAction && $log->correctiveAction->action_taken)
                                            <div class="small text-success fw-bold"><i class="bi bi-tools me-1"></i>{{ $log->correctiveAction->action_taken }}</div>
                                        @endif
                                        @if($log->correctiveAction && $log->correctiveAction->preventive_action)
                                            <div class="small text-dark mt-1"><span class="badge bg-warning bg-opacity-25 text-dark border border-warning"><i class="bi bi-shield-check me-1"></i>มาตรการป้องกัน: {{ $log->correctiveAction->preventive_action }}</span></div>
                                        @elseif($log->note)
                                            <div class="small text-muted">{{ $log->note }}</div>
                                        @else
                                            <span class="text-muted small">-</span>
                                        @endif
                                    </td>
                                    <td class="text-end pe-4">
                                        @if($log->loss_source === 'unpriced')
                                            <span class="text-muted">—</span>
                                            <div class="small text-muted">ยังไม่ได้กำหนดมูลค่า</div>
                                        @else
                                            <span class="fw-bold text-danger">฿{{ number_format($log->loss_amount, 2) }}</span>
                                            <div class="small">
                                                @if($log->loss_source === 'recorded')
                                                    <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25">บันทึกจริง</span>
                                                @else
                                                    <span class="badge bg-secondary bg-opacity-10 text-secondary border border-secondary border-opacity-25">ประเมินจากจุดตรวจ</span>
                                                @endif
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center py-5 text-muted">ไม่พบข้อมูลความเสียหายตามเงื่อนไขที่เลือก</td>
                                </tr>
                            @endforelse
                        </tbody>
                        @if($logs->isNotEmpty())
                            <tfoot class="border-top">
                                <tr>
                                    <td colspan="5" class="ps-4 py-3 fw-bold text-end">รวม {{ number_format($logs->count()) }} รายการ</td>
                                    <td class="text-end pe-4 py-3 fw-bold text-danger fs-5">฿{{ number_format($totalLoss, 2) }}</td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
