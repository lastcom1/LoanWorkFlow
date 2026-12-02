@extends('layouts.app')
@section('title', 'Import preview')
@section('heading', 'Import preview')
@section('subheading', $upload['filename'] ?: 'Review each row before creating accounts')
@section('actions')
<a class="btn btn-outline" href="{{ route('admin.users.import.show') }}">Upload a different file</a>
@endsection
@section('content')
<div class="stats">
<div class="stat"><div class="label">New</div><div class="value">{{ $classified['summary']['new'] }}</div></div>
<div class="stat"><div class="label">Skipped</div><div class="value">{{ $classified['summary']['skipped'] }}</div></div>
<div class="stat"><div class="label">Error</div><div class="value">{{ $classified['summary']['error'] }}</div></div>
</div>

<form method="POST" action="{{ route('admin.users.import.refresh') }}">
@csrf
<input type="hidden" name="token" value="{{ $upload['token'] }}">

<div class="panel">
<h2>Role mapping</h2>
<p class="help">Each loan-portal role name is mapped here. A comma-separated cell is several roles for one person, and this portal keeps a single role. <code>admin</code>, <code>supervisor</code>, <code>md_ceo</code>, and <code>audit</code> (Auditor) are pre-filled when you can assign them. Every other name, including <code>super_admin</code>, starts on Skip. Super Admin is never selected automatically. A row is created from the roles you map. If those mappings point at more than one portal role, the row stays an error until you skip the extras or point them at the same role.</p>
@if($classified['roles'] === [])
<p class="help">No role values were found in the file.</p>
@else
<div class="table-wrap">
<table class="data">
<thead><tr><th>Incoming role</th><th>Rows</th><th>Map to</th></tr></thead>
<tbody>
@foreach($classified['roles'] as $role)
<tr>
<td>{{ $role['label'] }}</td>
<td>{{ $role['count'] }}</td>
<td>
<select name="role_map[{{ $role['input'] }}]">
<option value="" @selected($role['selected'] === '')>Not mapped — leave those rows as errors</option>
<option value="{{ \App\Services\UserImportService::ROLE_SKIP }}" @selected($role['selected'] === \App\Services\UserImportService::ROLE_SKIP)>Skip this role</option>
@foreach($roleOptions as $value => $label)
<option value="{{ $value }}" @selected($role['selected'] === $value)>{{ $label }}</option>
@endforeach
</select>
<div class="help">{{ $role['hint'] }}</div>
</td>
</tr>
@endforeach
</tbody>
</table>
</div>
@endif
</div>

<div class="panel">
<h2>Branches</h2>
@if($classified['unknown_branches'] !== [])
<div class="alert alert-warning">Unknown branch name(s): {{ implode(', ', $classified['unknown_branches']) }}. Those rows are errors unless you pick a fallback. The fallback is used only when the name does not match. An empty branch cell stays empty.</div>
@else
<p class="help">Every non-empty branch name matches an existing branch, or you have already chosen a fallback. Matching ignores case. An empty branch cell is allowed and leaves the user without a branch.</p>
@endif
<div>
<label for="branch_fallback">Fallback for unknown branches</label>
<select id="branch_fallback" name="branch_fallback">
<option value="" @selected(empty($classified['branch_fallback']))>No fallback — unknown branches are errors</option>
@foreach($branches as $branch)
<option value="{{ $branch->id }}" @selected((int) $classified['branch_fallback'] === (int) $branch->id)>{{ $branch->name }}{{ $branch->is_active ? '' : ' (inactive)' }}</option>
@endforeach
</select>
</div>
</div>

<div class="panel">
<h2>Rows</h2>
<p class="help">New rows are the only ones that will be created. Skipped rows (email already exists, inactive status, or a role you set to skip) are left untouched. Errors are not imported. Update preview applies the mapping above without creating anyone. Confirm import uses the mapping selected in this form, including changes you have not refreshed yet.</p>
<div class="table-wrap">
<table class="data">
<thead>
<tr>
<th>Row</th><th>Result</th><th>Name</th><th>Email</th><th>Phone</th><th>Role</th><th>Mapped role</th><th>Branch</th><th>Will use</th><th>Staff ID</th><th>Officer code</th><th>Status</th><th>Reason</th>
</tr>
</thead>
<tbody>
@foreach($classified['rows'] as $row)
@php
    $badge = ['new' => 'badge-completed', 'skipped' => 'badge-duplicate', 'error' => 'badge-rejected'][$row['outcome']] ?? 'badge-rejected';
    $mapped = $row['mapped_role'] !== '' ? (\App\Models\User::roleOptions()[$row['mapped_role']] ?? $row['mapped_role']) : '—';
@endphp
<tr data-outcome="{{ $row['outcome'] }}" data-email="{{ $row['email'] }}">
<td>{{ $row['row_number'] }}</td>
<td><span class="badge {{ $badge }}">{{ ucfirst($row['outcome']) }}</span></td>
<td>{{ $row['name'] !== '' ? $row['name'] : '—' }}</td>
<td>{{ $row['email'] !== '' ? $row['email'] : '—' }}</td>
<td>{{ $row['phone'] !== '' ? $row['phone'] : '—' }}</td>
<td>{{ $row['role'] !== '' ? $row['role'] : '—' }}</td>
<td>{{ $mapped }}</td>
<td>{{ $row['branch'] !== '' ? $row['branch'] : '—' }}</td>
<td>{{ $row['resolved_branch'] !== '' ? $row['resolved_branch'] : '—' }}</td>
<td>{{ $row['staff_id'] !== '' ? $row['staff_id'] : '—' }}</td>
<td>{{ $row['officer_code'] !== '' ? $row['officer_code'] : '—' }}</td>
<td>{{ $row['status'] !== '' ? $row['status'] : '—' }}</td>
<td>{{ $row['reason'] !== '' ? $row['reason'] : '—' }}</td>
</tr>
@endforeach
</tbody>
</table>
</div>
</div>

<div class="panel">
<h2>Confirm</h2>
<p class="help">Confirming creates only rows marked New. Each account gets a generated temporary password and must change it on first sign-in. Active accounts receive the existing welcome email, sent immediately. If one email fails, the account still exists and the report lists that address. Inactive rows are not created. Passwords are not shown in this report.</p>
<label style="display:flex;gap:.5rem;align-items:flex-start;font-weight:500;margin:0.75rem 0 1rem">
<input type="checkbox" name="confirm" value="1" style="width:auto;margin-top:.2rem">
<span>I confirm creating the users currently classified as new with the role mapping and branch fallback above.</span>
</label>
<button class="btn btn-outline" type="submit">Update preview</button>
<button class="btn btn-primary" type="submit" formaction="{{ route('admin.users.import.commit') }}">Confirm import</button>
</div>
</form>
@endsection
