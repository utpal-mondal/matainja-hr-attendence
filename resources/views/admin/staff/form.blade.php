@extends('admin.layout')
@section('title', $staff->exists ? 'Edit employee' : 'Add employee')

@section('content')
    @php
        $v = fn ($field, $default = null) => old($field, $staff->{$field} ?? $default);
        $joining = old('joining_date', $staff->joining_date?->format('Y-m-d'));
        $dateValue = fn (string $field) => old($field, $staff->{$field}?->format('Y-m-d'));
        $interviewTime = old('interview_time', $staff->interview_time ? substr($staff->interview_time, 0, 5) : null);
        $hasLogin = (bool) $staff->user;
    @endphp

    <div class="page-head">
        <div>
            <a class="small" href="{{ route('admin.staff.index') }}">← Employees</a>
            <h1 style="margin-top:4px">{{ $staff->exists ? $staff->full_name : 'Add employee' }}</h1>
            <p>{{ $staff->exists ? 'Update details, reporting line, shift and app access.' : 'Create the employee record and, optionally, their mobile app login.' }}</p>
        </div>
        @if ($staff->exists)
            <div class="actions">
                @unless (in_array($staff->employment_status, ['resigned', 'terminated'], true))
                    <button type="button" class="btn" data-open-dialog="leave-dialog">Add leave</button>
                    <button type="button" class="btn" data-open-dialog="wfh-dialog">Add WFH</button>
                @endunless
                <a class="btn" href="{{ route('admin.staff.salary', $staff) }}">Salary</a>
                <a class="btn" href="{{ route('admin.attendance.index', ['q' => $staff->employee_code ?: $staff->full_name]) }}">Attendance</a>
            </div>
        @endif
    </div>

    <form method="POST" action="{{ $staff->exists ? route('admin.staff.update', $staff) : route('admin.staff.store') }}" enctype="multipart/form-data">
        @csrf
        @if ($staff->exists) @method('PUT') @endif

        <div class="grid grid-2" style="align-items:start">
            <div class="stack">
                <div class="card">
                    <div class="card-head"><h2>Personal details</h2></div>
                    <div class="card-body form-grid">
                        <div class="field wide">
                            <label for="photo">Profile photo</label>
                            <div class="photo-field">
                                @if ($staff->exists && $staff->photo_path)
                                    <img class="photo-preview" id="photo-preview" src="{{ route('admin.staff.photo', ['staff' => $staff, 'v' => $staff->photoVersion()]) }}" alt="{{ $staff->full_name }}">
                                @else
                                    <img class="photo-preview" id="photo-preview" alt="" hidden>
                                    <span class="photo-preview photo-initials" id="photo-initials">{{ $staff->exists ? $staff->initials : '?' }}</span>
                                @endif
                                <div>
                                    <input id="photo" type="file" name="photo" accept="image/jpeg,image/png,image/webp" class="{{ $errors->has('photo') ? 'is-invalid' : '' }}">
                                    <div class="hint">JPG, PNG or WebP, up to 2 MB.</div>
                                    @error('photo')<div class="error">{{ $message }}</div>@enderror
                                    @if ($staff->exists && $staff->photo_path)
                                        <input type="hidden" name="remove_photo" value="0">
                                        <label class="check" style="margin-top:6px"><input type="checkbox" name="remove_photo" value="1"> Remove photo</label>
                                    @endif
                                </div>
                            </div>
                        </div>
                        <div class="field">
                            <label for="first_name">First name *</label>
                            <input id="first_name" type="text" name="first_name" value="{{ $v('first_name') }}" required>
                        </div>
                        <div class="field">
                            <label for="last_name">Last name</label>
                            <input id="last_name" type="text" name="last_name" value="{{ $v('last_name') }}">
                        </div>
                        <div class="field">
                            <label for="email">Work email *</label>
                            <input id="email" type="email" name="email" value="{{ $v('email') }}" required>
                            @if ($hasLogin)<div class="hint">Also their app login email.</div>@endif
                        </div>
                        <div class="field">
                            <label for="phone">Phone</label>
                            <input id="phone" type="text" name="phone" value="{{ $v('phone') }}">
                        </div>
                        <div class="field">
                            <label for="date_of_birth">Date of birth</label>
                            <input id="date_of_birth" type="date" name="date_of_birth" value="{{ $dateValue('date_of_birth') }}" max="{{ now()->subDay()->toDateString() }}">
                        </div>
                        <div class="field">
                            <label for="personal_email">Personal email</label>
                            <input id="personal_email" type="email" name="personal_email" value="{{ $v('personal_email') }}">
                        </div>
                        <div class="field wide">
                            <label for="present_address-editor">Present address</label>
                            <div class="address-editor" id="present_address-editor" data-input="present_address">{!! \App\Models\Staff::cleanAddressHtml($v('present_address')) !!}</div>
                            <input type="hidden" id="present_address" name="present_address" value="{{ $v('present_address') }}">
                            @error('present_address')<div class="error">{{ $message }}</div>@enderror
                        </div>
                        <div class="field wide">
                            <label for="permanent_address-editor">Permanent address</label>
                            <div class="address-editor" id="permanent_address-editor" data-input="permanent_address">{!! \App\Models\Staff::cleanAddressHtml($v('permanent_address')) !!}</div>
                            <input type="hidden" id="permanent_address" name="permanent_address" value="{{ $v('permanent_address') }}">
                            @error('permanent_address')<div class="error">{{ $message }}</div>@enderror
                            <label class="check" style="margin-top:6px"><input type="checkbox" id="same_address"> Same as present address</label>
                        </div>
                        <div class="field">
                            <label for="city">City</label>
                            <input id="city" type="text" name="city" maxlength="100" value="{{ $v('city') }}">
                        </div>
                        <div class="field">
                            <label for="zip_code">ZIP code</label>
                            <input id="zip_code" type="text" name="zip_code" maxlength="20" value="{{ $v('zip_code') }}">
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-head"><h2>App & web access</h2>
                        <span class="actions">
                            @if ($hasLogin)<span class="badge ok">Login active</span>@else<span class="badge">No login</span>@endif
                            @if ($staff->web_login_enabled)<span class="badge info">Web login on</span>@endif
                        </span>
                    </div>
                    <div class="card-body">
                        @if (! $hasLogin)
                            <div class="field">
                                <label class="check"><input type="checkbox" name="create_login" value="1" id="create_login" @checked(old('create_login', ! $staff->exists))> Create an app login for this employee</label>
                            </div>
                        @else
                            <dl class="kv" style="margin:0 0 14px">
                                <dt>Login email</dt><dd>{{ $staff->user->email }}</dd>
                                <dt>Roles</dt><dd>@foreach ($staff->user->roles as $r)<span class="badge brand">{{ $r->name }}</span> @endforeach</dd>
                            </dl>
                        @endif
                        <div class="field">
                            <label for="role">Role</label>
                            <select id="role" name="role" @disabled($hasLogin && $staff->user_id === auth()->id())>
                                @foreach ($roles as $r)<option value="{{ $r }}" @selected(old('role', $currentRole ?? 'Employee') === $r)>{{ $r }}</option>@endforeach
                            </select>
                            <div class="hint">Employee: own attendance & leave. Manager: also their team's approvals. HR Admin: everyone. Super Admin: everything incl. this console.</div>
                        </div>
                        <div class="field">
                            <label for="password">{{ $hasLogin ? 'Set a new password' : 'Password' }}</label>
                            <input id="password" type="text" name="password" autocomplete="new-password" minlength="8" placeholder="{{ $hasLogin ? 'Leave empty to keep the current one' : 'Leave empty to generate one' }}">
                            <div class="hint">At least 8 characters. Share it with the employee; they can sign in to the app right away.</div>
                        </div>
                        <div class="field">
                            <input type="hidden" name="web_login_enabled" value="0">
                            <label class="check"><input type="checkbox" name="web_login_enabled" value="1" @checked(old('web_login_enabled', $staff->web_login_enabled))> Allow web login (employee portal)</label>
                            <div class="hint">When on, the employee can also sign in at {{ route('login') }} with the same email and password to see their attendance, leave and payslips. When off, they get "You don't have web permission". The mobile app works either way.</div>
                        </div>
                        @if ($hasLogin && $staff->initial_password)
                            <details>
                                <summary class="small" style="color:var(--brand)">Show last password set by admin</summary>
                                <p class="mono" style="margin:6px 0 0">{{ $staff->initial_password }}</p>
                            </details>
                        @endif
                    </div>
                </div>
            </div>

            <div class="stack">
                <div class="card">
                    <div class="card-head"><h2>Employment</h2></div>
                    <div class="card-body form-grid">
                        <div class="field">
                            <label for="employee_code">Employee code</label>
                            <input id="employee_code" type="text" name="employee_code" value="{{ old('employee_code', $staff->employee_code ?? $nextCode) }}">
                            @if ($staff->exists && ! $staff->employee_code)<div class="hint">No code yet. Add it when the ID card is issued.</div>@endif
                        </div>
                        <div class="field">
                            <label for="attendance_code">Attendance ID</label>
                            <input id="attendance_code" type="text" name="attendance_code" maxlength="50" value="{{ $v('attendance_code') }}">
                            <div class="hint">The ID used on the attendance / biometric device.</div>
                        </div>
                        <div class="field">
                            <label for="joining_date">Joining date</label>
                            <input id="joining_date" type="date" name="joining_date" value="{{ $joining }}">
                        </div>
                        <div class="field">
                            <label for="department_id">Department</label>
                            <select id="department_id" name="department_id">
                                <option value="">—</option>
                                @foreach ($departments as $d)<option value="{{ $d->id }}" @selected($v('department_id') == $d->id)>{{ $d->name }}</option>@endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="designation_id">Designation</label>
                            <select id="designation_id" name="designation_id">
                                <option value="">—</option>
                                @foreach ($designations as $d)<option value="{{ $d->id }}" @selected($v('designation_id') == $d->id)>{{ $d->title }}</option>@endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="position">Job title</label>
                            <input id="position" type="text" name="position" value="{{ $v('position') }}" placeholder="e.g. Flutter Developer">
                        </div>
                        <div class="field">
                            <label for="employment_status">Status *</label>
                            <select id="employment_status" name="employment_status">
                                @foreach ($statuses as $st)<option value="{{ $st }}" @selected($v('employment_status', 'active') === $st)>{{ ucfirst($st) }}</option>@endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="branch_id">Branch</label>
                            <select id="branch_id" name="branch_id">
                                <option value="">—</option>
                                @foreach ($branches as $b)<option value="{{ $b->id }}" @selected($v('branch_id') == $b->id)>{{ $b->name }}</option>@endforeach
                            </select>
                            <div class="hint">Sets the office geofence used for check-in.</div>
                        </div>
                        <div class="field">
                            <label for="shift_id">Shift</label>
                            <select id="shift_id" name="shift_id">
                                <option value="">—</option>
                                @foreach ($shifts as $sh)<option value="{{ $sh->id }}" @selected(old('shift_id', $currentShift) == $sh->id)>{{ $sh->name }} ({{ substr($sh->start_time, 0, 5) }}–{{ substr($sh->end_time, 0, 5) }})</option>@endforeach
                            </select>
                            @if ($staff->exists)<div class="hint">Changing it starts the new shift from today.</div>@endif
                        </div>
                        <div class="field">
                            <label for="team_id">Team</label>
                            <select id="team_id" name="team_id">
                                <option value="">—</option>
                                @foreach ($teams as $t)<option value="{{ $t->id }}" @selected($v('team_id') == $t->id)>{{ $t->name }}</option>@endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="manager_id">Reports to</label>
                            <select id="manager_id" name="manager_id">
                                <option value="">—</option>
                                @foreach ($managers as $m)<option value="{{ $m->id }}" @selected($v('manager_id') == $m->id)>{{ $m->name_with_code }}</option>@endforeach
                            </select>
                            <div class="hint">The manager approves their leave and WFH in the app.</div>
                        </div>
                        <div class="field">
                            <label for="project_manager_id">Project manager</label>
                            <select id="project_manager_id" name="project_manager_id">
                                <option value="">—</option>
                                @foreach ($managers as $m)<option value="{{ $m->id }}" @selected($v('project_manager_id') == $m->id)>{{ $m->name_with_code }}</option>@endforeach
                            </select>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-head"><h2>Interview & payment</h2></div>
                    <div class="card-body form-grid">
                        <div class="field">
                            <label for="payment_mode">Payment mode</label>
                            <select id="payment_mode" name="payment_mode">
                                <option value="">—</option>
                                @foreach ($paymentModes as $value => $label)<option value="{{ $value }}" @selected($v('payment_mode') === $value)>{{ $label }}</option>@endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="interview_date">Interview date</label>
                            <input id="interview_date" type="date" name="interview_date" value="{{ $dateValue('interview_date') }}">
                        </div>
                        <div class="field">
                            <label for="interview_time">Interview time</label>
                            <input id="interview_time" type="time" name="interview_time" value="{{ $interviewTime }}">
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-head"><h2>Release</h2></div>
                    <div class="card-body form-grid">
                        <div class="field">
                            <label for="release_date">Release date</label>
                            <input id="release_date" type="date" name="release_date" value="{{ $dateValue('release_date') }}">
                        </div>
                        <div class="field">
                            <label for="release_type">Release type</label>
                            <select id="release_type" name="release_type">
                                <option value="">—</option>
                                @foreach ($releaseTypes as $value => $label)<option value="{{ $value }}" @selected($v('release_type') === $value)>{{ $label }}</option>@endforeach
                            </select>
                        </div>
                    </div>
                </div>

                @if ($staff->exists && $staff->shiftAssignments->isNotEmpty())
                    <div class="card">
                        <div class="card-head"><h2>Shift history</h2></div>
                        <ul class="list">
                            @foreach ($staff->shiftAssignments->sortByDesc('effective_from') as $a)
                                <li><span>{{ $a->shift?->name }}</span><span class="muted small">{{ \Illuminate\Support\Carbon::parse($a->effective_from)->format('d M Y') }} → {{ $a->effective_to ? \Illuminate\Support\Carbon::parse($a->effective_to)->format('d M Y') : 'now' }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="card card-body actions" style="justify-content:flex-end">
                    <a class="btn" href="{{ route('admin.staff.index') }}">Cancel</a>
                    <button class="btn primary" type="submit">{{ $staff->exists ? 'Save changes' : 'Add employee' }}</button>
                </div>
            </div>
        </div>
    </form>

    @if ($staff->exists)
        @php $fmtAllow = fn ($d) => rtrim(rtrim(number_format((float) $d, 1), '0'), '.'); @endphp
        <div class="card" id="allowances" style="margin-top:16px">
            <div class="card-head">
                <h2>Leave & WFH allowance {{ $today->year }}</h2>
                <span class="muted small">Days {{ $staff->first_name }} may take this year. With 0 left they can't apply. Unpaid leave has no limit.</span>
            </div>
            <form method="POST" action="{{ route('admin.staff.allowances.update', $staff) }}" class="card-body">
                @csrf
                @method('PUT')
                <input type="hidden" name="year" value="{{ $today->year }}">
                <div class="form-grid">
                    @foreach ($allowance['leave']->where('limited', true) as $row)
                        <div class="field">
                            <label for="allow_{{ $row['leave_type']['id'] }}">{{ $row['leave_type']['name'] }}</label>
                            <input id="allow_{{ $row['leave_type']['id'] }}" type="number" min="0" max="366" step="0.5"
                                   name="leave[{{ $row['leave_type']['id'] }}]" value="{{ old('leave.'.$row['leave_type']['id'], $fmtAllow($row['entitled'])) }}"
                                   class="{{ $errors->has('leave.'.$row['leave_type']['id']) ? 'is-invalid' : '' }}">
                            <div class="muted small">{{ $fmtAllow($row['available']) }} left · {{ $fmtAllow($row['used']) }} used{{ $row['pending'] > 0 ? ' · '.$fmtAllow($row['pending']).' pending' : '' }}</div>
                        </div>
                    @endforeach
                    <div class="field">
                        <label for="allow_wfh">Work from home</label>
                        <input id="allow_wfh" type="number" min="0" max="366" step="0.5" name="wfh_days"
                               value="{{ old('wfh_days', $fmtAllow($allowance['wfh']['allowed'])) }}" class="{{ $errors->has('wfh_days') ? 'is-invalid' : '' }}">
                        <div class="muted small">{{ $fmtAllow($allowance['wfh']['available']) }} left · {{ $fmtAllow($allowance['wfh']['used']) }} used{{ $allowance['wfh']['pending'] > 0 ? ' · '.$fmtAllow($allowance['wfh']['pending']).' pending' : '' }}</div>
                    </div>
                </div>
                <div class="actions" style="justify-content:flex-end">
                    <button type="submit" class="btn primary">Save allowance</button>
                </div>
            </form>
        </div>

        @php $wfhLabels =['approved' => ['Approved', 'ok'], 'pending' => ['Waiting for approval', 'warn'], 'rejected' => ['Rejected', 'bad'], 'cancelled' => ['Cancelled', '']]; @endphp
        <div class="card" id="wfh" style="margin-top:16px">
            <div class="card-head">
                <h2>Work from home</h2>
                <span class="muted small">Employees can also request it in the app; requests appear under <a href="{{ route('admin.approvals.index', ['kind' => 'wfh']) }}">Approvals</a>.</span>
            </div>
            @if ($wfhRequests->isEmpty())
                <div class="card-body"><p class="muted" style="margin:0">No work from home yet.</p></div>
            @else
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Dates</th><th>Reason</th><th>Status</th><th>Decided by</th><th class="right">Actions</th></tr></thead>
                        <tbody>
                        @foreach ($wfhRequests as $wfh)
                            @php
                                [$label, $badge] = $wfhLabels[$wfh->status] ?? [ucfirst($wfh->status), ''];
                                $canCancel = $wfh->status === 'approved' && $wfh->to_date->gte($today);
                                $started = $wfh->from_date->lt($today);
                            @endphp
                            <tr>
                                <td class="nowrap">
                                    {{ $wfh->from_date->format('D, d M Y') }}@if (! $wfh->from_date->isSameDay($wfh->to_date)) – {{ $wfh->to_date->format('D, d M Y') }}@endif
                                    @if ($canCancel && ! $started && ! $wfh->from_date->isSameDay($today))<span class="badge brand">Upcoming</span>@elseif ($canCancel)<span class="badge wfh">Now</span>@endif
                                </td>
                                <td>{{ $wfh->reason ?: '—' }}</td>
                                <td><span class="badge {{ $badge }}">{{ $label }}</span></td>
                                <td class="muted small">{{ $wfh->approver?->name ?? '—' }}{{ $wfh->approver_comment === 'Added by admin' ? ' (added by admin)' : '' }}</td>
                                <td class="right">
                                    @if ($canCancel)
                                        <form class="inline" method="POST" action="{{ route('admin.staff.wfh.cancel', [$staff, $wfh]) }}"
                                              data-confirm="{{ $started ? 'End this work from home today? '.$staff->full_name.' will need to check in from the office from today.' : 'Cancel this work from home?' }}">
                                            @csrf
                                            <button class="btn sm ghost" type="submit">{{ $started ? 'End now' : 'Cancel' }}</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @php
            $leaveLabels = ['approved' => ['Approved', 'ok'], 'pending' => ['Waiting for approval', 'warn'], 'rejected' => ['Rejected', 'bad'], 'cancelled' => ['Cancelled', ''], 'withdrawn' => ['Withdrawn', '']];
            $fmtDays = fn ($d) => rtrim(rtrim(number_format((float) $d, 1), '0'), '.');
        @endphp
        <div class="card" id="leave" style="margin-top:16px">
            <div class="card-head">
                <h2>Leave</h2>
                @if ($leaveBalances !== [])
                    <span class="muted small">
                        {{ $today->year }}:
                        @foreach ($leaveTypes->whereIn('id', array_keys($leaveBalances)) as $type){{ $loop->first ? '' : ' · ' }}{{ $type->name }} {{ $leaveBalances[$type->id] }}@endforeach
                    </span>
                @endif
            </div>
            @if ($leaveRequests->isEmpty())
                <div class="card-body"><p class="muted" style="margin:0">No leave yet.</p></div>
            @else
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Dates</th><th>Type</th><th class="right">Days</th><th>Reason</th><th>Status</th><th>Decided by</th><th class="right">Actions</th></tr></thead>
                        <tbody>
                        @foreach ($leaveRequests as $leave)
                            @php
                                [$label, $badge] = $leaveLabels[$leave->status] ?? [ucfirst($leave->status), ''];
                                $decision = $leave->approvals->whereNotNull('decision')->last();
                            @endphp
                            <tr>
                                <td class="nowrap">
                                    {{ $leave->from_date->format('D, d M Y') }}@if (! $leave->from_date->isSameDay($leave->to_date)) – {{ $leave->to_date->format('D, d M Y') }}@endif
                                    @if ($leave->partial_day)<span class="badge">Half day</span>@endif
                                </td>
                                <td>{{ $leave->leaveType?->name ?? '—' }}@if ($leave->leaveType && ! $leave->leaveType->paid) <span class="badge warn">Unpaid</span>@endif</td>
                                <td class="right">{{ $fmtDays($leave->total_days) }}</td>
                                <td>{{ $leave->reason ?: '—' }}</td>
                                <td><span class="badge {{ $badge }}">{{ $label }}</span></td>
                                <td class="muted small">{{ $decision?->approver?->name ?? '—' }}{{ $decision?->comments === 'Added by admin' ? ' (added by admin)' : '' }}</td>
                                <td class="right">
                                    @if ($leave->status === 'approved')
                                        <form class="inline" method="POST" action="{{ route('admin.staff.leave.cancel', [$staff, $leave]) }}"
                                              data-confirm="Cancel this {{ $leave->leaveType?->name ?? 'leave' }}? The {{ $fmtDays($leave->total_days) }} day(s) go back to the balance.">
                                            @csrf
                                            <button class="btn sm ghost" type="submit">Cancel</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @include('admin.staff._leave-dialog', ['leaveStaff' => $staff, 'leaveDate' => $today->toDateString(), 'leaveBalances' => $leaveBalances])

        <dialog id="wfh-dialog" aria-labelledby="wfh-title" @if ($errors->wfh->any()) data-open-on-load @endif>
            <form method="POST" action="{{ route('admin.staff.wfh.store', $staff) }}" class="card-body">
                @csrf
                <h2 id="wfh-title">Add work from home</h2>
                <p class="muted" style="margin:4px 0 14px">{{ $staff->full_name }} can check in from anywhere on these days. It's approved straight away.</p>
                <div class="form-grid">
                    <div class="field">
                        <label for="wfh_from">From *</label>
                        <input id="wfh_from" type="date" name="from_date" min="{{ $today->toDateString() }}" value="{{ $errors->wfh->any() ? old('from_date') : $today->toDateString() }}" required
                               class="{{ $errors->wfh->has('from_date') ? 'is-invalid' : '' }}">
                        @if ($errors->wfh->has('from_date'))<div class="error">{{ $errors->wfh->first('from_date') }}</div>@endif
                    </div>
                    <div class="field">
                        <label for="wfh_to">To *</label>
                        <input id="wfh_to" type="date" name="to_date" min="{{ $today->toDateString() }}" value="{{ $errors->wfh->any() ? old('to_date') : $today->toDateString() }}" required
                               class="{{ $errors->wfh->has('to_date') ? 'is-invalid' : '' }}">
                        @if ($errors->wfh->has('to_date'))<div class="error">{{ $errors->wfh->first('to_date') }}</div>@endif
                    </div>
                    <div class="field wide">
                        <label for="wfh_reason">Reason</label>
                        <input id="wfh_reason" type="text" name="reason" maxlength="2000" value="{{ $errors->wfh->any() ? old('reason') : '' }}" placeholder="e.g. Recovering from surgery, internet installation">
                    </div>
                </div>
                <div class="actions" style="justify-content:flex-end">
                    <button type="button" class="btn" data-close-dialog>Cancel</button>
                    <button type="submit" class="btn primary">Add work from home</button>
                </div>
            </form>
        </dialog>
    @endif

    @push('styles')
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.snow.css">
    <style>
        /* Quill sets .ql-container { height: 100% }, which in this grid stretches the editor over the fields below. */
        .ql-container.ql-snow.address-editor { height: auto; background: #fff; border-color: var(--border); border-radius: 0 0 8px 8px; font: inherit; }
        .address-editor .ql-editor { min-height: 80px; max-height: 220px; overflow-y: auto; }
        .ql-toolbar.ql-snow { border-color: var(--border); border-radius: 8px 8px 0 0; background: #fff; }
        .photo-field { display: flex; gap: 14px; align-items: center; }
        .photo-preview { width: 72px; height: 72px; border-radius: 50%; object-fit: cover; flex: none; border: 1px solid var(--border); }
        .photo-initials { display: grid; place-items: center; background: var(--brand-50); color: var(--brand); font-weight: 700; font-size: 22px; }
    </style>
    @endpush

    @push('scripts')
    <script src="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.js"></script>
    <script>
        (function () {
            if (!window.Quill) { return; }
            var editors = {};
            document.querySelectorAll('.address-editor').forEach(function (el) {
                var input = document.getElementById(el.dataset.input);
                var quill = new Quill(el, {
                    theme: 'snow',
                    placeholder: 'House / flat, street, area, landmark',
                    modules: { toolbar: [['bold', 'italic', 'underline'], ['clean']] },
                    formats: ['bold', 'italic', 'underline'],
                });
                var sync = function () { input.value = quill.getText().trim() === '' ? '' : quill.root.innerHTML; };
                quill.on('text-change', sync);
                editors[el.dataset.input] = quill;
            });

            var same = document.getElementById('same_address');
            var copy = function () {
                if (!same.checked || !editors.present_address || !editors.permanent_address) { return; }
                editors.permanent_address.setContents(editors.present_address.getContents());
            };
            same?.addEventListener('change', copy);
            editors.present_address?.on('text-change', copy);
        })();

        document.getElementById('photo')?.addEventListener('change', function () {
            var file = this.files && this.files[0];
            var preview = document.getElementById('photo-preview');
            if (!file || !preview) { return; }
            preview.src = URL.createObjectURL(file);
            preview.hidden = false;
            document.getElementById('photo-initials')?.remove();
        });
    </script>
    @endpush

    @if ($staff->exists && $staff->user_id !== auth()->id())
        @php $blockers = $staff->deletionBlockers(); @endphp
        <div class="card" id="delete" style="margin-top:16px;border-color:#f1c3bd">
            <div class="card-head"><h2>Delete employee</h2></div>
            <div class="card-body">
                @if ($blockers === [])
                    <p style="margin:0 0 12px">Permanently removes {{ $staff->full_name }}{{ $hasLogin ? ' and their app login' : '' }}. Use this for someone added by mistake. This can't be undone.</p>
                    <form method="POST" action="{{ route('admin.staff.destroy', $staff) }}" data-confirm="Permanently delete {{ $staff->full_name }}{{ $hasLogin ? ' and their app login' : '' }}? This can't be undone.">
                        @csrf @method('DELETE')
                        <button class="btn danger" type="submit">Delete employee</button>
                    </form>
                @else
                    <p style="margin:0 0 8px">
                        {{ $staff->full_name }} has <strong>{{ implode(', ', $blockers) }}</strong>.
                        Normally you should use <strong>Deactivate</strong> on the Employees list; it signs them out and keeps their records.
                    </p>
                    <p style="margin:0 0 12px">
                        To remove them anyway (for example a test account), force delete. This permanently erases {{ $staff->full_name }}{{ $hasLogin ? ', their app login' : '' }} and all of the history above. It can't be undone.
                    </p>
                    <form method="POST" action="{{ route('admin.staff.destroy', $staff) }}" data-confirm="Force delete {{ $staff->full_name }} and erase {{ implode(', ', $blockers) }}? This can't be undone.">
                        @csrf @method('DELETE')
                        <input type="hidden" name="force" value="1">
                        <div class="field" style="max-width:320px;margin-bottom:12px">
                            <label for="confirm_code">Type <strong>{{ $staff->deleteConfirmationValue() }}</strong> to confirm</label>
                            <input id="confirm_code" type="text" name="confirm_code" autocomplete="off" required>
                        </div>
                        <button class="btn danger" type="submit">Force delete employee</button>
                    </form>
                @endif
            </div>
        </div>
    @endif
@endsection
