@extends('layouts.app')
@section('title', 'Import users')
@section('heading', 'Import users')
@section('subheading', 'Loan portal CSV — preview first, create only after you confirm')
@section('actions')
<a class="btn btn-outline" href="{{ route('admin.users.import.template') }}">Download template</a>
<a class="btn btn-outline" href="{{ route('admin.users.index') }}">Back to users</a>
@endsection
@section('content')
<div class="panel">
<p class="help">Upload the NNMFB Loan Portal user export. The header must be exactly <code>name,email,phone,role,branch,staff_id,officer_code,status</code>. The file is UTF-8 CSV (a leading BOM is removed). CSV only — this portal does not include a spreadsheet library, so <code>.xlsx</code> and <code>.xls</code> are rejected.</p>
<p class="help">Nothing is created on upload. The next screen classifies every row. People are created only after you confirm, using the same onboarding as Add user: a generated temporary password, a welcome email sent immediately (not queued), and a required password change on first sign-in. The temporary password is never shown here.</p>
<p class="help"><code>role</code> is one or more loan-portal role names, separated by commas. <code>status</code> is <code>active</code> or <code>inactive</code>. Inactive rows are skipped: they are not created and no welcome email is sent. Any other status is an error. Branches match by name, ignoring case. <code>officer_code</code> is shown in the preview and the report only — this portal has no officer-code field, so it is not saved. <code>staff_id</code> is saved.</p>
<form method="POST" action="{{ route('admin.users.import.store') }}" enctype="multipart/form-data" class="form-grid">
@csrf
<div class="full">
<label for="file">CSV file</label>
<input id="file" type="file" name="file" accept=".csv,text/csv" required>
</div>
<div><button class="btn btn-primary" type="submit">Upload and preview</button></div>
</form>
</div>
@endsection
