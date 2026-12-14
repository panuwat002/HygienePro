@extends('emails.layouts.master')

@section('title', 'ภารกิจสุ่มตรวจยังไม่ได้ทำ')
@section('header_title', 'ภารกิจสุ่มตรวจยังไม่ได้ทำ')
@section('header_subtitle', '(Pending Random Audits)')

@php
    [$gone, $inside] = $audits->partition(fn ($audit) => $audit->isCrossShiftNow());
@endphp

@section('content')
<p style="margin-top: 0; font-size: 16px;">เรียน <strong>หัวหน้างานที่เกี่ยวข้อง</strong>,</p>
<p>ภารกิจสุ่มตรวจต่อไปนี้ยังไม่มีใครเริ่มทำ:</p>

@foreach ([
    ['rows' => $gone, 'title' => 'กะที่สุ่มได้ผ่านไปแล้ว', 'note' => 'ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้แทนได้'],
    ['rows' => $inside, 'title' => 'ยังอยู่ในกะที่สุ่มได้', 'note' => 'ยังไม่ได้ตรวจ'],
] as $group)
@if ($group['rows']->isNotEmpty())
<h3 style="margin: 24px 0 4px; color: #1f2937;">{{ $group['title'] }}</h3>
<p style="margin: 0 0 8px; color: #4b5563;">{{ $group['note'] }}</p>
<table width="100%" cellpadding="12" cellspacing="0" border="0" style="border-collapse: collapse; text-align: left; background-color: #ffffff; border: 1px solid #e5e7eb;">
    <thead>
        <tr style="background-color: #f9fafb; border-bottom: 2px solid #e5e7eb;">
            <th style="font-size: 13px; color: #4b5563; font-weight: 600;">แผนก (Dept)</th>
            <th style="font-size: 13px; color: #4b5563; font-weight: 600;">กะที่สุ่มได้ (Drawn shift)</th>
            <th style="font-size: 13px; color: #4b5563; font-weight: 600;">จำนวนที่ต้องสุ่ม (Sample)</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($group['rows'] as $audit)
        <tr style="border-bottom: 1px solid #f3f4f6;">
            <td style="font-weight: 500; color: #1f2937;">{{ $audit->department->dept_name ?? '-' }}</td>
            <td style="color: #4b5563;">{{ $audit->shift_label }}</td>
            <td style="color: #1f2937;">{{ $audit->sample_size }} คน</td>
        </tr>
        @endforeach
    </tbody>
</table>
@endif
@endforeach

<div style="text-align: center; margin-top: 30px;">
    <a href="{{ route('audits.index') }}" style="display: inline-block; padding: 12px 24px; background-color: #3b82f6; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 15px;">ดูตารางสุ่มตรวจ (View Schedule)</a>
</div>
@endsection
