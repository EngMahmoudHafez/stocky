@extends('layouts.store')

@section('content')
@php
  $redirect = $redirect ?? route('checkout');
@endphp

<section class="relative isolate py-10 sm:py-16">
  <div class="absolute inset-x-0 top-0 h-80 -z-10 pointer-events-none"
       style="background: radial-gradient(640px 300px at 50% 0%, rgb(var(--color-accent-500) / .10), transparent 70%);"></div>
<div class="container">
  <div class="max-w-md mx-auto space-y-4">

    @if(Auth::guard('store')->check())
      <div class="alert rounded-2xl alert-success flex items-start gap-2">
        <x-store.icon name="check-circle" class="w-5 h-5 shrink-0 mt-0.5" />
        <div>{{ __('messages.AlreadySignedIn') }}</div>
      </div>
    @endif

    @if(session('email_verified'))
      <div class="alert rounded-2xl alert-success flex items-start gap-2">
        <x-store.icon name="check-circle" class="w-5 h-5 shrink-0 mt-0.5" />
        <div>{{ __('messages.EmailVerifiedSuccess') }}</div>
      </div>
    @endif

    @if(session('password_reset_done'))
      <div class="alert rounded-2xl alert-success flex items-start gap-2">
        <x-store.icon name="check-circle" class="w-5 h-5 shrink-0 mt-0.5" />
        <div>{{ __('messages.PasswordResetDone') }}</div>
      </div>
    @endif

    @if(session('verify_email_sent'))
      <div class="alert rounded-2xl alert-success flex items-start gap-2">
        <x-store.icon name="mail" class="w-5 h-5 shrink-0 mt-0.5" />
        <div>
          <strong>{{ __('messages.VerifyEmailSentTitle') }}</strong>
          <div class="text-xs mt-1 opacity-90">{{ __('messages.VerifyEmailSent') }}</div>
        </div>
      </div>
    @endif

    @if(session('pending_approval'))
      <div class="alert rounded-2xl alert-warning flex items-start gap-2">
        <x-store.icon name="clock" class="w-5 h-5 shrink-0 mt-0.5" />
        <div>
          <strong>{{ __('messages.AccountPendingApproval') }}</strong>
          <div class="text-xs mt-1 opacity-90">{{ __('messages.AccountPendingApprovalHelp') }}</div>
        </div>
      </div>
    @endif

    @if ($errors->any())
      <div class="alert rounded-2xl alert-danger">
        <ul class="m-0 list-disc ps-5">
          @foreach ($errors->all() as $err)<li>{{ $err }}</li>@endforeach
        </ul>
      </div>
    @endif

    @if(session('unverified_email'))
      <form method="POST" action="{{ route('store.verification.resend') }}" class="alert rounded-2xl alert-warning flex items-center justify-between gap-2 flex-wrap">
        @csrf
        <input type="hidden" name="email" value="{{ session('unverified_email') }}">
        <div class="text-sm">{{ __('messages.VerifyEmailSentTitle') }}</div>
        <button type="submit" class="btn btn-outline btn-sm">
          <x-store.icon name="mail" class="w-4 h-4" />{{ __('messages.ResendVerificationEmail') }}
        </button>
      </form>
    @endif

    <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-lg p-6 sm:p-10">
        <div class="text-center mb-8">
          <span class="inline-flex w-14 h-14 rounded-2xl bg-accent-500 text-white items-center justify-center mb-4 shadow-md">
            <x-store.icon name="bag" class="w-7 h-7" />
          </span>
          <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-fg-primary m-0">{{ __('messages.WelcomeBack') }}</h1>
          <p class="text-fg-secondary text-sm mt-2 m-0">{{ __('messages.SignInContinueCheckout') }}</p>
        </div>

        <form method="POST" action="{{ route('store.login') }}" novalidate class="space-y-5">
          @csrf
          <input type="hidden" name="redirect" value="{{ $redirect }}">

          <div>
            <label class="form-label" for="login-email">{{ __('messages.EmailAddress') }}</label>
            <div class="relative">
              <x-store.icon name="mail" class="absolute start-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-fg-muted pointer-events-none" />
              <input type="email" name="email" id="login-email" class="input ps-10"
                     value="{{ old('email') }}" required autocomplete="email"
                     placeholder="{{ __('messages.EmailPlaceholder') }}">
            </div>
          </div>

          <div>
            <div class="flex items-center justify-between gap-2 mb-1.5">
              <label class="form-label mb-0" for="login-password">{{ __('messages.Password') }}</label>
              <a href="{{ route('store.password.request') }}" class="text-xs font-semibold text-accent-500 dark:text-accent-400 hover:underline">{{ __('messages.ForgotPassword') }}</a>
            </div>
            <div class="relative">
              <x-store.icon name="shield-check" class="absolute start-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-fg-muted pointer-events-none" />
              <input type="password" name="password" id="login-password" class="input ps-10"
                     required autocomplete="current-password" placeholder="••••••••">
            </div>
          </div>

          <label class="flex items-center gap-2 text-sm text-fg-secondary cursor-pointer select-none">
            <input type="checkbox" name="remember" id="remember_me" value="1" class="checkbox">
            <span>{{ __('messages.RememberMe') }}</span>
          </label>

          <button class="btn btn-primary btn-block btn-lg" type="submit">
            <x-store.icon name="log-in" class="w-5 h-5 rtl:rotate-180" />{{ __('messages.SignIn') }}
          </button>
        </form>

        <div class="mt-8 pt-6 border-t border-line-subtle text-center text-sm text-fg-muted">
          {{ __('messages.DontHaveAccountQ') }}
          <a href="{{ route('store.register.show', ['redirect' => $redirect]) }}" class="text-accent-500 dark:text-accent-400 hover:underline font-semibold">{{ __('messages.CreateOne') }}</a>
        </div>
    </div>

  </div>
</div>
</section>
@endsection
