@extends('emails.layouts.master')

@section('title', 'ภารกิจสุ่มตรวจวันนี้')
@section('header_title', 'ภารกิจสุ่มตรวจวันนี้')
@section('header_subtitle', '(Today\'s Random Audits)')

@section('content')
<p style="margin-top: 0; font-size: 16px;">เรียน <strong>หัวหน้างานที่เกี่ยวข้อง</strong>,</p>
<p>วันนี้ระบบสุ่มภารกิจตรวจไว้ <strong>{{ $audits->count() }} แผนก</strong> ดังนี้:</p>

<table width="100%" cellpadding="12" cellspacing="0" border="0" style="border-collapse: collapse; text-align: left; background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 6px; overflow: hidden; margin-top: 20px;">
    <thead>
        <tr style="background-color: #f9fafb; border-bottom: 2px solid #e5e7eb;">
            <th style="font-size: 13px; color: #4b5563; font-weight: 600;">แผนก (Dept)</th>
            <th style="font-size: 13px; color: #4b5563; font-weight: 600;">กะที่สุ่มได้ (Drawn shift)</th>
            <th style="font-size: 13px; color: #4b5563; font-weight: 600;">จำนวนที่ต้องสุ่ม (Sample)</th>
        </tr>
    </thead>
    <tbody>
        @foreach($audits as $audit)
        <tr style="border-bottom: 1px solid #f3f4f6;">
            <td style="font-weight: 500; color: #1f2937;">{{ $audit->department->dept_name ?? '-' }}</td>
            <td style="color: #4b5563;">{{ $audit->shift_label }}</td>
            <td style="color: #1f2937;">{{ $audit->sample_size }} คน</td>
        </tr>
        @endforeach
    </tbody>
</table>

<p style="margin-top: 30px; color: #4b5563;">หากกะที่สุ่มได้ไม่ว่าง สามารถตรวจในช่วงอื่นของวันเดียวกันได้ โดยสุ่มจากคนที่ปฏิบัติงานอยู่ในช่วงนั้นแทน</p>

<div style="text-align: center; margin-top: 30px;">
    <a href="{{ route('audits.index') }}" style="display: inline-block; padding: 12px 24px; background-color: #3b82f6; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 15px;">ดูตารางสุ่มตรวจ (View Schedule)</a>
</div>
@endsection
