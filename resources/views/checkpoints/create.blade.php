<x-app-layout>
    @section('header', 'เพิ่มจุดตรวจใหม่')

    <div class="row">
        <div class="col-12">
            <div class="mb-4">
                <a href="{{ route('checkpoints.index') }}" class="text-decoration-none text-muted mb-2 d-inline-block">
                    <i class="bi bi-arrow-left me-1"></i>กลับไปรายการจุดตรวจ
                </a>
            </div>

            <div class="row">
                <div class="col-md-7">
                    <div class="card border-0 shadow-sm rounded-4 p-4">
                        <form action="{{ route('checkpoints.store') }}" method="POST" enctype="multipart/form-data">
                            @csrf
                            <div class="mb-3">
                                <label class="form-label fw-bold">หมวดหมู่จุดตรวจ</label>
                                <select name="category_id" class="form-select">
                                    <option value="">-- ไม่ระบุหมวดหมู่ --</option>
                                    @foreach($categories as $cat)
                                        <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-bold">ชื่อจุดตรวจ <span class="text-danger">*</span></label>
                                <input type="text" name="title" class="form-control" placeholder="เช่น เล็บสะอาดและสั้น, สวมหมวกคลุมผมเรียบร้อย" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-bold">คำอธิบาย</label>
                                <textarea name="description" class="form-control" rows="3" placeholder="ระบุรายละเอียด หรือ สิ่งที่ต้องการให้ตรวจสอบ"></textarea>
                            </div>

                            {{-- The money report prices a finding from the corrective
                                 action's own recorded loss when there is one, and from
                                 this standing figure otherwise. Left blank it stays
                                 unpriced, and the report says so rather than printing
                                 the finding as ฿0.00. --}}
                            <div class="mb-3">
                                <label class="form-label fw-bold">มูลค่าความเสียหายมาตรฐาน (บาท)</label>
                                <div class="input-group">
                                    <span class="input-group-text">฿</span>
                                    <input type="number" name="default_cost_impact" step="0.01" min="0"
                                           class="form-control @error('default_cost_impact') is-invalid @enderror"
                                           value="{{ old('default_cost_impact', '') }}"
                                           placeholder="0.00">
                                </div>
                                @error('default_cost_impact')
                                    <div class="text-danger small mt-1">{{ $message }}</div>
                                @enderror
                                <div class="form-text">
                                    ใช้ประเมินมูลค่าความเสียหายในรายงาน Money Report เมื่อจุดตรวจนี้ไม่ผ่าน
                                    เว้นว่างไว้ได้ถ้ายังไม่ทราบ รายงานจะขึ้นว่า “ยังไม่ได้กำหนดมูลค่า”
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold text-success"><i class="bi bi-check-circle-fill me-1"></i>รูปตัวอย่างที่ถูกต้อง (Good)</label>
                                        <input type="file" name="image_good" class="form-control" accept="image/*">
                                        <div class="form-text small">แสดงเมื่อกดดูมาตรฐาน</div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold text-danger"><i class="bi bi-x-circle-fill me-1"></i>รูปตัวอย่างที่ไม่ถูกต้อง (Bad)</label>
                                        <input type="file" name="image_bad" class="form-control" accept="image/*">
                                        <div class="form-text small">แสดงเมื่อกดดูมาตรฐาน</div>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-4 pt-3 border-top">
                                <button type="submit" class="btn btn-primary px-5 rounded-pill shadow-sm">
                                    <i class="bi bi-save me-2"></i>บันทึกข้อมูล
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
