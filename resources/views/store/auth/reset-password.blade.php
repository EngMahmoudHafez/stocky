@extends('layouts.store')

@section('content')
<section class="relative isolate py-10 sm:py-16">
  <div class="absolute inset-x-0 top-0 h-80 -z-10 pointer-events-none"
       style="background: radial-gradient(640px 300px at 50% 0%, rgb(var(--color-accent-500) / .10), transparent 70%);"></div>
<div class="container">
  <div class="max-w-md mx-auto space-y-4">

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
            <x-store.icon name="shield-check" class="w-7 h-7" />
          </span>
          <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-fg-primary m-0">{{ __('messages.ResetPasswordTitle') }}</h1>
        </div>

        <form method="POST" action="{{ route('store.password.update') }}" novalidate class="space-y-5">
          @csrf
          <input type="hidden" name="token" value="{{ $token }}">

          <div>
            <label class="form-label">{{ __('messages.EmailAddress') }}</label>
            <input type="email" name="email" value="{{ $email ?? old('email') }}"
                   class="input bg-bg-muted text-fg-secondary" required autocomplete="email" readonly>
          </div>

          <div>
            <label class="form-label">{{ __('messages.NewPassword') }}</label>
            <div class="relative">
              <input type="password" name="password" id="rpPass"
                     class="input pe-12" autocomplete="new-password" required>
              <button class="absolute end-1.5 top-1/2 -translate-y-1/2 w-9 h-9 rounded-full inline-flex items-center justify-center text-fg-muted hover:text-fg-primary hover:bg-bg-muted transition-colors" type="button" onclick="rpToggle('rpPass', this)" aria-label="Show password">
                <span><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg></span>
              </button>
            </div>
            <small class="text-fg-muted text-xs mt-1 block">{{ __('messages.PasswordRequirementsHint') }}</small>
          </div>

          <div>
            <label class="form-label">{{ __('messages.ConfirmPassword') }}</label>
            <input type="password" name="password_confirmation" class="input" autocomplete="new-password" required>
          </div>

          <button class="btn btn-primary btn-block btn-lg" type="submit">
            <x-store.icon name="shield-check" class="w-5 h-5" />{{ __('messages.ResetPassword') }}
          </button>
        </form>

        <div class="mt-8 pt-6 border-t border-line-subtle text-center text-sm">
          <a href="{{ route('store.login.show') }}" class="inline-flex items-center gap-1.5 text-accent-500 dark:text-accent-400 hover:underline font-semibold">
            <x-store.icon name="arrow-left" class="w-4 h-4 rtl:rotate-180" />{{ __('messages.BackToSignIn') }}
          </a>
        </div>
    </div>
  </div>
</div>
</section>

<script>
  function rpToggle(id, btn){
    var el = document.getElementById(id);
    if (!el) return;
    el.type = el.type === 'password' ? 'text' : 'password';
  }
</script>
@endsection
