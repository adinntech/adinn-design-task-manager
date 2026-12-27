@extends('layouts.guest')

@section('title', 'Forgot password - Adinn Design Task Manager')

@section('content')
<x-auth-studio title="Forgot password?" text="Enter your username, email or employee code. If it matches your account, we will email you a 6-digit OTP to reset your password.">
    <form method="POST" action="{{ route('password.email') }}" x-data="{ busy: false }" @submit="busy = true" @pageshow.window="busy = false">
        @csrf
        <div class="au-group">
            <label for="login">Username, email or employee code</label>
            <div class="au-field"><input class="au-in" id="login" name="login" type="text" value="{{ old('login') }}" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus @error('login') aria-invalid="true" @enderror></div>
        </div>
        <button class="au-go" type="submit" :disabled="busy" x-text="busy ? 'Sending OTP…' : 'Send OTP'">Send OTP</button>
    </form>
    <p class="au-more"><a href="{{ route('login') }}">Back to sign in</a></p>
</x-auth-studio>
@endsection
