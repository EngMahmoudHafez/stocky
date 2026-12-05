@extends('layouts.store')

@section('content')
@php
  $redirect = $redirect ?? request('redirect', route('checkout'));
  $registrationEnabled = $registrationEnabled ?? true;
  $requireInviteCode = $requireInviteCode ?? false;
@endphp

<section class="relative isolate py-10 sm:py-16">
  <div class="absolute inset-x-0 top-0 h-80 -z-10 pointer-events-none"
       style="background: radial-gradient(640px 300px at 50% 0%, rgb(var(--color-accent-500) / .10), transparent 70%);"></div>
<div class="container">
  <div class="max-w-lg mx-auto space-y-4">

    @if (! $registrationEnabled)
      <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-lg p-8 sm:p-10 text-center">
          <span class="inline-flex w-14 h-14 rounded-2xl items-center justify-center bg-warning/15 text-warning mb-4">
            <x-store.icon name="shield-check" class="w-7 h-7" />
          </span>
          <h1 class="text-2xl font-extrabold tracking-tight text-fg-primary m-0">{{ __('messages.RegistrationDisabled') }}</h1>
          <p class="text-fg-secondary mt-2 mb-6">{{ __('messages.RegistrationDisabledHelp') }}</p>
          <a class="btn btn-primary" href="{{ route('store.login.show', ['redirect' => $redirect]) }}">
            <x-store.icon name="log-in" class="w-4 h-4 rtl:rotate-180" />{{ __('messages.SignIn') }}
          </a>
      </div>

      <div class="text-center mt-3">
        <a class="btn btn-ghost" href="{{ route('store.shop') }}">
          <x-store.icon name="arrow-left" class="w-4 h-4 rtl:rotate-180" />{{ __('messages.BackToShop') }}
        </a>
      </div>
      @return
    @endif

    @if ($errors->any())
      <div class="alert alert-danger rounded-2xl">
        <ul class="m-0 list-disc ps-5">
          @foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach
        </ul>
      </div>
    @endif

    <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-lg p-6 sm:p-10">
        <div class="text-center mb-8">
          <span class="inline-flex w-14 h-14 rounded-2xl bg-accent-500 text-white items-center justify-center mb-4 shadow-md">
            <x-store.icon name="user-plus" class="w-7 h-7" />
          </span>
          <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-fg-primary m-0">{{ __('messages.CreateAccount') }}</h1>
          <p class="text-fg-secondary text-sm mt-2 m-0"><span class="font-semibold text-fg-primary">{{ __('messages.JoinUs') }}</span> · {{ __('messages.CreateStoreAccountFaster') }}</p>
        </div>

        <form method="POST" action="{{ route('store.register') }}" novalidate class="space-y-5">
          @csrf
          <input type="hidden" name="redirect" value="{{ $redirect }}"/>

          <div>
            <label class="form-label">{{ __('messages.FullName') }}</label>
            <input type="text" name="name" value="{{ old('name') }}"
                   class="input @error('name') is-invalid @enderror" autocomplete="name" required>
            @error('name') <div class="text-xs text-danger mt-1">{{ $message }}</div> @enderror
          </div>

          <div>
            <label class="form-label">{{ __('messages.Email') }}</label>
            <input type="email" name="email" value="{{ old('email') }}"
                   class="input @error('email') is-invalid @enderror" autocomplete="email" required>
            @error('email') <div class="text-xs text-danger mt-1">{{ $message }}</div> @enderror
          </div>

          <div class="grid md:grid-cols-2 gap-4">
            <div>
              <label class="form-label">{{ __('messages.Phone') }}</label>
              <input type="tel" name="phone" value="{{ old('phone') }}"
                     class="input @error('phone') is-invalid @enderror" autocomplete="tel" required>
              @error('phone') <div class="text-xs text-danger mt-1">{{ $message }}</div> @enderror
            </div>
            <div>
              <label class="form-label">{{ __('messages.Address') }}</label>
              <input type="text" name="address" value="{{ old('address') }}"
                     class="input @error('address') is-invalid @enderror" autocomplete="street-address" required>
              @error('address') <div class="text-xs text-danger mt-1">{{ $message }}</div> @enderror
            </div>
          </div>

          @if ($requireInviteCode)
          <div>
            <label class="form-label">{{ __('messages.InviteCode') }}</label>
            <div class="relative">
              <x-store.icon name="ticket" class="w-4 h-4 absolute start-3.5 top-1/2 -translate-y-1/2 text-fg-muted pointer-events-none" />
              <input type="text" name="invite_code" value="{{ old('invite_code') }}"
                     class="input ps-10 @error('invite_code') is-invalid @enderror"
                     placeholder="{{ __('messages.EnterInviteCode') }}" required>
            </div>
            @error('invite_code') <div class="text-xs text-danger mt-1">{{ $message }}</div> @enderror
            <small class="text-fg-muted text-xs mt-1 block">{{ __('messages.InviteCodeRequired') }}</small>
          </div>
          @endif

          <div>
            <label class="form-label">{{ __('messages.Password') }}</label>
            <div class="relative">
              <input type="password" name="password" id="regPass"
                     class="input pe-12 @error('password') is-invalid @enderror" autocomplete="new-password" required>
              <button class="absolute end-1.5 top-1/2 -translate-y-1/2 w-9 h-9 rounded-full inline-flex items-center justify-center text-fg-muted hover:text-fg-primary hover:bg-bg-muted transition-colors" type="button" onclick="togglePass('regPass', this)" aria-label="Show password">
                <span data-eye="show"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg></span>
              </button>
            </div>
            <small class="text-fg-muted text-xs mt-1 block">{{ __('messages.PasswordRequirementsHint') }}</small>
            @error('password') <div class="text-xs text-danger mt-1">{{ $message }}</div> @enderror
          </div>

          <div>
            <label class="form-label">{{ __('messages.ConfirmPassword') }}</label>
            <input type="password" name="password_confirmation" class="input" autocomplete="new-password" required>
          </div>

          <div>
            <label class="flex items-start gap-2.5 text-sm text-fg-secondary cursor-pointer select-none">
              <input type="checkbox" name="terms" value="1" class="checkbox mt-0.5 shrink-0 @error('terms') is-invalid @enderror"
                     {{ old('terms') ? 'checked' : '' }} required>
              <span>{{ __('messages.AgreeTermsAndConditions') }}</span>
            </label>
            @error('terms') <div class="text-xs text-danger mt-1">{{ $message }}</div> @enderror
          </div>

          <button type="submit" class="btn btn-primary btn-block btn-lg">
            <x-store.icon name="user-plus" class="w-5 h-5" />{{ __('messages.CreateAccount') }}
          </button>
        </form>

        <div class="mt-8 pt-6 border-t border-line-subtle text-center text-sm text-fg-muted">
          {{ __('messages.AlreadyHaveAccountQ') }}
          <a href="{{ route('store.login.show', ['redirect' => $redirect]) }}" class="text-accent-500 dark:text-accent-400 hover:underline font-semibold">{{ __('messages.SignIn') }}</a>
        </div>
    </div>

    <div class="text-center mt-3">
      <a class="btn btn-ghost" href="{{ route('store.shop') }}">
        <x-store.icon name="arrow-left" class="w-4 h-4 rtl:rotate-180" />{{ __('messages.BackToShop') }}
      </a>
    </div>
  </div>
</div>
</section>

<script>
  function togglePass(id, btn){
    const el = document.getElementById(id);
    if (!el) return;
    const isText = el.type === 'text';
    el.type = isText ? 'password' : 'text';
    btn.innerHTML = isText
      ? '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>'
      : '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/></svg>';
  }
</script>
@endsection
