@extends('layouts.store')

@section('content')
@php
  /** @var \App\Models\EcommerceClient|null $me */
  $me = Auth::guard('store')->user();
  $updateUrl = url('/online_store/account');
  $ordersUrl = url('/online_store/account/orders');
  $displayName = trim((string) (optional($client ?? null)->name ?: optional($me)->username));
  $initial = $displayName !== '' ? mb_strtoupper(mb_substr($displayName, 0, 1)) : '?';
  $walletOn = (bool) optional($s ?? null)->wallet_enabled;
  $quickLinks = array_values(array_filter([
    ['label' => __('messages.Orders'),     'icon' => 'package', 'url' => route('account.orders')],
    ['label' => __('messages.MyReturns'),  'icon' => 'refresh', 'url' => route('account.returns')],
    ['label' => __('messages.MyRewards'),  'icon' => 'gift',    'url' => route('account.rewards')],
    $walletOn ? ['label' => __('messages.MyWallet'), 'icon' => 'wallet', 'url' => route('account.wallet')] : null,
    ['label' => __('messages.MyWishlist'), 'icon' => 'heart',   'url' => route('store.wishlist')],
  ]));
@endphp

<div class="container py-6 lg:py-10">
  <div class="account-layout grid lg:grid-cols-[260px_minmax(0,1fr)] gap-6 lg:gap-8 items-start">
    @include('store.partials.account-nav')
    <div class="min-w-0 space-y-6">

    <header class="flex items-end justify-between flex-wrap gap-4">
      <div>
        <span class="section-kicker">{{ __('messages.Account') }}</span>
        <h1 class="section-title">{{ __('messages.MyAccount') }}</h1>
        <p class="text-fg-secondary text-sm mt-1.5 m-0">{{ __('messages.ManageProfileAndOrders') }}</p>
      </div>
      <a href="{{ $ordersUrl }}" class="btn btn-secondary">
        <x-store.icon name="receipt" class="w-4 h-4" />{{ __('messages.MyOrders') }}
      </a>
    </header>

    @if (session('status'))
      <div class="alert alert-success rounded-2xl flex items-start gap-2">
        <x-store.icon name="check-circle" class="w-5 h-5 mt-0.5 shrink-0" />
        <span>{{ session('status') }}</span>
      </div>
    @endif
    @if ($errors->any())
      <div class="alert alert-danger rounded-2xl">
        <ul class="m-0 ps-5 list-disc">
          @foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach
        </ul>
      </div>
    @endif

    {{-- Overview: who is signed in + account facts as soft stat cards --}}
    @if($me)
      <div class="relative overflow-hidden rounded-3xl border border-line-subtle p-5 sm:p-7"
           style="background:
             radial-gradient(520px 260px at 0% 0%, rgb(var(--color-accent-500) / .12) 0%, transparent 60%),
             rgb(var(--color-bg-surface));">
        <div class="flex items-center gap-4 min-w-0">
          <span class="shrink-0 w-14 h-14 sm:w-16 sm:h-16 rounded-2xl bg-accent-500 text-white inline-flex items-center justify-center text-2xl font-extrabold shadow-md">{{ $initial }}</span>
          <div class="min-w-0">
            <div class="text-lg sm:text-xl font-extrabold text-fg-primary truncate">{{ $displayName ?: '—' }}</div>
            <div class="text-sm text-fg-muted truncate" dir="ltr">{{ $me->email }}</div>
          </div>
        </div>

        <div class="mt-6 grid grid-cols-2 xl:grid-cols-4 gap-3">
          <div class="rounded-2xl bg-bg-base/70 border border-line-subtle px-4 py-3.5 min-w-0">
            <div class="text-fg-muted text-xs">{{ __('messages.ClientID') }}</div>
            <div class="font-bold text-fg-primary mt-1 truncate">{{ $me->client_id ?? '—' }}</div>
          </div>
          <div class="rounded-2xl bg-bg-base/70 border border-line-subtle px-4 py-3.5 min-w-0">
            <div class="text-fg-muted text-xs">{{ __('messages.Status') }}</div>
            <div class="mt-1">
              @if((int)$me->status === 1)
                <span class="chip chip-success">{{ __('messages.Active') }}</span>
              @else
                <span class="chip">{{ __('messages.Inactive') }}</span>
              @endif
            </div>
          </div>
          <div class="rounded-2xl bg-bg-base/70 border border-line-subtle px-4 py-3.5 min-w-0">
            <div class="text-fg-muted text-xs">{{ __('messages.CreatedAt') }}</div>
            <div class="font-bold text-fg-primary mt-1 text-sm truncate" dir="ltr" title="{{ optional($me->created_at)->toDateTimeString() }}">{{ optional($me->created_at)->toDateString() ?? '—' }}</div>
          </div>
          <div class="rounded-2xl bg-bg-base/70 border border-line-subtle px-4 py-3.5 min-w-0">
            <div class="text-fg-muted text-xs">{{ __('messages.UpdatedAt') }}</div>
            <div class="font-bold text-fg-primary mt-1 text-sm truncate" dir="ltr" title="{{ optional($me->updated_at)->toDateTimeString() }}">{{ optional($me->updated_at)->toDateString() ?? '—' }}</div>
          </div>
        </div>
      </div>

      {{-- Quick links --}}
      <div class="grid gap-3 {{ count($quickLinks) === 5 ? 'grid-cols-2 sm:grid-cols-3 xl:grid-cols-5' : 'grid-cols-2 md:grid-cols-4' }}">
        @foreach($quickLinks as $ql)
          <a href="{{ $ql['url'] }}"
             class="group flex flex-col gap-3 p-4 rounded-2xl bg-bg-surface border border-line-subtle hover:border-accent-500 hover:shadow-md transition-all no-underline">
            <span class="w-10 h-10 rounded-xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center group-hover:bg-accent-500 group-hover:text-white transition-colors">
              <x-store.icon :name="$ql['icon']" class="w-5 h-5" />
            </span>
            <span class="flex items-center justify-between gap-2 font-bold text-sm text-fg-primary">
              <span class="truncate">{{ $ql['label'] }}</span>
              <x-store.icon name="arrow-right" class="w-4 h-4 shrink-0 text-fg-muted rtl:rotate-180 group-hover:text-accent-500 dark:group-hover:text-fg-primary" />
            </span>
          </a>
        @endforeach
      </div>
    @endif

    {{-- Profile --}}
    <div class="card scroll-mt-28" id="account-details">
      <div class="p-5 sm:p-7">
        <h2 class="text-lg font-extrabold text-fg-primary mb-5 flex items-center gap-3">
          <span class="w-9 h-9 rounded-xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center"><x-store.icon name="user" class="w-5 h-5" /></span>
          {{ __('messages.Profile') }}
        </h2>

        @if(!$me)
          <div class="alert alert-warning m-0">
            {{ __('messages.MustBeSignedIn') }}
          </div>
        @else
          <form method="POST" action="{{ $updateUrl }}" class="space-y-5">
            @csrf
            @method('PUT')

            <div class="grid md:grid-cols-2 gap-4">
              <div>
                <label class="form-label">{{ __('messages.Username') }}</label>
                <input name="username" type="text" class="input" value="{{ old('username', $me->username) }}">
              </div>
              <div>
                <label class="form-label">{{ __('messages.Email') }}</label>
                <input name="email" type="email" class="input" dir="ltr" value="{{ old('email', $me->email) }}">
              </div>
              <div>
                <label class="form-label">{{ __('messages.NewPassword') }}</label>
                <input name="password" type="password" class="input" autocomplete="new-password" placeholder="••••••••">
              </div>
              <div>
                <label class="form-label">{{ __('messages.ConfirmPassword') }}</label>
                <input name="password_confirmation" type="password" class="input" autocomplete="new-password" placeholder="••••••••">
              </div>
            </div>

            <div class="flex gap-2 flex-wrap pt-1">
              <button class="btn btn-primary" type="submit">
                <x-store.icon name="check" class="w-4 h-4" />{{ __('messages.SaveChanges') }}
              </button>
              <a href="{{ $ordersUrl }}" class="btn btn-secondary">
                <x-store.icon name="receipt" class="w-4 h-4" />{{ __('messages.ViewOrders') }}
              </a>
            </div>
          </form>
        @endif
      </div>
    </div>

    {{-- Address --}}
    @if($me)
      <div class="card scroll-mt-28" id="address">
        <div class="p-5 sm:p-7">
          <h2 class="text-lg font-extrabold text-fg-primary mb-5 flex items-center gap-3">
            <span class="w-9 h-9 rounded-xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center"><x-store.icon name="map-pin" class="w-5 h-5" /></span>
            {{ __('messages.Address') }}
          </h2>
          <form method="POST" action="{{ route('account.address.update') }}" class="space-y-5">
            @csrf
            @method('PUT')

            <div class="grid md:grid-cols-2 gap-4">
              <div>
                <label class="form-label">{{ __('messages.FullName') }}</label>
                <input name="name" type="text" class="input" value="{{ old('name', optional($client)->name) }}">
              </div>
              <div>
                <label class="form-label">{{ __('messages.Phone') }}</label>
                <input name="phone" type="text" class="input" value="{{ old('phone', optional($client)->phone) }}">
              </div>
              <div class="md:col-span-2">
                <label class="form-label">{{ __('messages.Address') }}</label>
                <input name="adresse" type="text" class="input" value="{{ old('adresse', optional($client)->adresse) }}">
              </div>
              <div>
                <label class="form-label">{{ __('messages.City') }}</label>
                <input name="city" type="text" class="input" value="{{ old('city', optional($client)->city) }}">
              </div>
              <div>
                <label class="form-label">{{ __('messages.StateProvince') }}</label>
                <input name="state" type="text" class="input" value="{{ old('state', optional($client)->state) }}">
              </div>
              <div>
                <label class="form-label">{{ __('messages.ZipPostal') }}</label>
                <input name="zip" type="text" class="input" value="{{ old('zip', optional($client)->zip) }}">
              </div>
              <div>
                <label class="form-label">{{ __('messages.Country') }}</label>
                <input name="country" type="text" class="input" value="{{ old('country', optional($client)->country) }}">
              </div>
            </div>

            <div class="pt-1">
              <button class="btn btn-primary" type="submit">
                <x-store.icon name="check" class="w-4 h-4" />{{ __('messages.SaveAddress') }}
              </button>
            </div>
          </form>
        </div>
      </div>
    @endif

    </div>
  </div>
</div>
@endsection
