@extends('layouts.store')

@section('content')
<section class="relative isolate py-10 sm:py-16">
  <div class="absolute inset-x-0 top-0 h-80 -z-10 pointer-events-none"
       style="background: radial-gradient(640px 300px at 50% 0%, rgb(var(--color-accent-500) / .10), transparent 70%);"></div>
<div class="container">
  <div class="max-w-md mx-auto space-y-4">

    @if(session('reset_link_sent'))
      <div class="alert rounded-2xl alert-success flex items-start gap-2">
        <x-store.icon name="mail" class="w-5 h-5 shrink-0 mt-0.5" />
        <div>{{ __('messages.ResetLinkSent') }}</div>
      </div>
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
            <x-store.icon name="mail" class="w-7 h-7" />
          </span>
          <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-fg-primary m-0">{{ __('messages.ForgotPasswordTitle') }}</h1>
          <p class="text-fg-secondary text-sm mt-2 m-0">{{ __('messages.ForgotPasswordHelp') }}</p>
        </div>

        <form method="POST" action="{{ route('store.password.email') }}" novalidate class="space-y-5">
          @csrf
          <div>
            <label class="form-label">{{ __('messages.EmailAddress') }}</label>
            <input type="email" name="email" value="{{ old('email') }}"
                   class="input" required autocomplete="email" placeholder="{{ __('messages.EmailPlaceholder') }}">
          </div>
          <button class="btn btn-primary btn-block btn-lg" type="submit">
            <x-store.icon name="mail" class="w-5 h-5" />{{ __('messages.SendResetLink') }}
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
@endsection
