@extends('admin.two-factor-layout')
@section('title', 'Enter your code')
@section('content')
    <h1 class="text-[22px] font-bold">Enter your code</h1>
    <p class="text-[14px] text-muted">Open your authenticator app and enter the 6-digit code for CarYard Admin, or one of your recovery codes.</p>
    <form method="POST" action="{{ route('admin.2fa.verify') }}" class="flex flex-col gap-2">
        @csrf
        <label class="field-label">Code
            <input name="code" autocomplete="one-time-code" maxlength="12" class="field" required autofocus>
        </label>
        @error('code')<p class="text-[13px] text-danger">{{ $message }}</p>@enderror
        <button class="btn btn-primary mt-1">Continue</button>
    </form>
    <details class="text-[13px] text-muted">
        <summary class="min-h-11 cursor-pointer py-3 font-semibold text-ink">Lost your phone or the app?</summary>
        <p>Use one of the recovery codes you saved when you set it up. If you have none, another owner can reset your two-step sign-in
            in Admin team. Or, in cPanel's File Manager, create a file named <code>reset-admin-2fa</code> in <code>storage/app</code>
            (put your admin email in it, or leave it empty for the main admin). Within a minute you can sign in with your password and
            set up the app again.</p>
    </details>
@endsection
