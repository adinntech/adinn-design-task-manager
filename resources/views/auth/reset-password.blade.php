@extends('layouts.guest')

@section('title', 'Reset password - Adinn Design Task Manager')

@section('content')
<x-auth-studio title="Reset password" :text="'Enter the 6-digit OTP we emailed you (valid for '.(int) config('password-reset.otp_ttl_minutes', 10).' minutes) and choose a new password.'">
    <form method="POST" action="{{ route('password.update') }}" x-data="{ busy: false }" @submit="busy = true" @pageshow.window="busy = false">
        @csrf
        <input type="hidden" name="login" value="{{ $login }}">
        <div class="au-group">
            <label for="otp">OTP</label>
            <div class="au-field is-otp"><input class="au-in" id="otp" name="otp" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus></div>
        </div>
        <div class="au-group" x-data="{ show: false }">
            <label for="new-password">New password (at least 8 characters)</label>
            <div class="au-field is-pass">
                <input class="au-in" id="new-password" name="password" type="password" :type="show ? 'text' : 'password'" autocomplete="new-password" required minlength="8">
                <button type="button" @click="show = !show" :aria-pressed="show.toString()" aria-label="Show new password" x-text="show ? 'Hide' : 'Show'">Show</button>
            </div>
        </div>
        <div class="au-group" x-data="{ show: false }">
            <label for="new-password-confirmation">Confirm new password</label>
            <div class="au-field is-pass">
                <input class="au-in" id="new-password-confirmation" name="password_confirmation" type="password" :type="show ? 'text' : 'password'" autocomplete="new-password" required minlength="8">
                <button type="button" @click="show = !show" :aria-pressed="show.toString()" aria-label="Show confirmed password" x-text="show ? 'Hide' : 'Show'">Show</button>
            </div>
        </div>
        <button class="au-go" type="submit" :disabled="busy" x-text="busy ? 'Resetting…' : 'Reset password'">Reset password</button>
    </form>
    <form method="POST" action="{{ route('password.email') }}" class="au-more">
        @csrf
        <input type="hidden" name="login" value="{{ $login }}">
        Did not get the mail? <button type="submit">Resend OTP</button>
    </form>
    <p class="au-more"><a href="{{ route('login') }}">Back to sign in</a></p>
</x-auth-studio>
@endsection
