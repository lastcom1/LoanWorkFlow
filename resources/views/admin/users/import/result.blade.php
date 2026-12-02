@extends('layouts.app')
@section('title', 'Import result')
@section('heading', 'Import result')
@section('subheading', $result['filename'] ?: 'Bulk user import')
@section('actions')
<a class="btn btn-outline" href="{{ route('admin.users.import.download') }}">Download CSV report</a>
<a class="btn btn-outline" href="{{ route('admin.users.index') }}">Back to users</a>
@endsection
@section('content')
<div class="stats">
<div class="stat"><div class="label">Created</div><div class="value">{{ $result['counts']['created'] }}</div></div>
<div class="stat"><div class="label">Skipped</div><div class="value">{{ $result['counts']['skipped'] }}</div></div>
<div class="stat"><div class="label">Failed</div><div class="value">{{ $result['counts']['failed'] }}</div></div>
</div>

@if(($result['counts']['welcome_failed'] ?? 0) > 0)
<div class="alert alert-warning">
<strong>{{ $result['counts']['welcome_failed'] }} welcome email(s) could not be sent.</strong>
The accounts were still created and must change password on first sign-in. Use Resend welcome on the user list to try again. The failure is in the application log.
<ul style="margin:0.5rem 0 0;padding-left:1.1rem">
@foreach($result['welcome_failed_emails'] as $email)
<li>{{ $email }}</li>
@endforeach
</ul>
</div>
@endif

<div class="panel">
<p class="help">Created accounts use the same onboarding as Add user: a generated password that must be changed on first sign-in. That password is placed only in the welcome email. It is not shown on this page or in the CSV. Skipped rows were not changed. Failed rows were not created. Officer codes are listed here and were not stored.</p>
<div class="table-wrap">
<table class="data">
<thead>
<tr>
<th>Row</th><th>Result</th><th>Name</th><th>Email</th><th>Role</th><th>Branch used</th><th>Staff ID</th><th>Officer code</th><th>Welcome email</th><th>Reason</th><th></th>
</tr>
</thead>
<tbody>
@foreach($result['rows'] as $row)
@php
    $badge = ['created' => 'badge-completed', 'skipped' => 'badge-duplicate', 'failed' => 'badge-rejected'][$row['outcome']] ?? 'badge-rejected';
    $mapped = ($row['mapped_role'] ?? '') !== '' ? (\App\Models\User::roleOptions()[$row['mapped_role']] ?? $row['mapped_role']) : '—';
@endphp
<tr data-outcome="{{ $row['outcome'] }}" data-email="{{ $row['email'] }}">
<td>{{ $row['row_number'] }}</td>
<td><span class="badge {{ $badge }}">{{ ucfirst($row['outcome']) }}</span></td>
<td>{{ $row['name'] !== '' ? $row['name'] : '—' }}</td>
<td>{{ $row['email'] !== '' ? $row['email'] : '—' }}</td>
<td>{{ $mapped }}</td>
<td>{{ ($row['resolved_branch'] ?? '') !== '' ? $row['resolved_branch'] : '—' }}</td>
<td>{{ $row['staff_id'] !== '' ? $row['staff_id'] : '—' }}</td>
<td>{{ ($row['officer_code'] ?? '') !== '' ? $row['officer_code'] : '—' }}</td>
<td>{{ $row['welcome_email'] ?? 'not_sent' }}</td>
<td>{{ ($row['reason'] ?? '') !== '' ? $row['reason'] : '—' }}</td>
<td>
@if(!empty($row['user_id']))
<a class="btn btn-sm btn-outline" href="{{ route('admin.users.edit', $row['user_id']) }}">Edit</a>
@endif
</td>
</tr>
@endforeach
</tbody>
</table>
</div>
</div>
@endsection
