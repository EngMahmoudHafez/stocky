@extends('layouts.store')

@section('content')
@php
  $title   = __('messages.ContactUs');
  $email   = $s->contact_email ?? '';
  $phone   = $s->contact_phone ?? '';
  $address = $s->contact_address ?? '';
  use App\Models\StoreSetting;
  $s = $s ?? StoreSetting::first();
@endphp

<section class="pt-8 lg:pt-12 pb-12 lg:pb-16">
  <div class="container">
    <div class="flex items-end justify-between flex-wrap gap-4 mb-8 lg:mb-10">
      <div>
        <span class="section-kicker">{{ __('messages.ContactUs') }}</span>
        <h1 class="section-title">{{ $title }}</h1>
        <p class="section-subtitle m-0">{{ __('messages.WeLoveToHearFromYou') }}</p>
      </div>
      <nav aria-label="breadcrumb">
        <ol class="crumbs m-0 p-0 list-none">
          <li><a href="{{ route('store.index') }}">{{ __('messages.Home') }}</a></li>
          <li class="sep" aria-hidden="true">/</li>
          <li class="text-fg-primary" aria-current="page">{{ $title }}</li>
        </ol>
      </nav>
    </div>

    <div class="grid lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)] gap-6 items-start">

      {{-- Contact info --}}
      <div class="space-y-3">
        <h2 class="text-lg font-extrabold text-fg-primary mb-1">{{ __('messages.ContactInformation') }}</h2>
          <div class="flex items-start gap-4 p-5 rounded-2xl bg-bg-surface border border-line-subtle">
            <span class="shrink-0 w-11 h-11 rounded-2xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center">
              <x-store.icon name="mail" class="w-5 h-5" />
            </span>
            <div class="min-w-0 pt-0.5">
              <div class="text-xs font-semibold text-fg-muted">{{ __('messages.Email') }}</div>
              @if($email)
                <a href="mailto:{{ $email }}" class="font-bold text-fg-primary hover:text-accent-500 dark:hover:text-accent-400 break-all">{{ $email }}</a>
              @else
                <span class="text-fg-muted">{{ __('messages.NotProvided') }}</span>
              @endif
            </div>
          </div>
          <div class="flex items-start gap-4 p-5 rounded-2xl bg-bg-surface border border-line-subtle">
            <span class="shrink-0 w-11 h-11 rounded-2xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center">
              <x-store.icon name="phone" class="w-5 h-5" />
            </span>
            <div class="min-w-0 pt-0.5">
              <div class="text-xs font-semibold text-fg-muted">{{ __('messages.Phone') }}</div>
              @if($phone)
                <a href="tel:{{ preg_replace('/\s+/', '', $phone) }}" class="font-bold text-fg-primary hover:text-accent-500 dark:hover:text-accent-400" dir="ltr">{{ $phone }}</a>
              @else
                <span class="text-fg-muted">{{ __('messages.NotProvided') }}</span>
              @endif
            </div>
          </div>
          <div class="flex items-start gap-4 p-5 rounded-2xl bg-bg-surface border border-line-subtle">
            <span class="shrink-0 w-11 h-11 rounded-2xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center">
              <x-store.icon name="map-pin" class="w-5 h-5" />
            </span>
            <div class="min-w-0 pt-0.5">
              <div class="text-xs font-semibold text-fg-muted">{{ __('messages.Address') }}</div>
              @if($address)
                <div class="font-bold text-fg-primary">{{ $address }}</div>
              @else
                <span class="text-fg-muted">{{ __('messages.NotProvided') }}</span>
              @endif
            </div>
          </div>
      </div>

      {{-- Form --}}
      <div class="space-y-6 min-w-0">
        <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-sm p-5 sm:p-8">
            <h2 class="text-lg font-extrabold text-fg-primary mb-5">{{ __('messages.SendUsAMessage') }}</h2>

            <form id="contactForm" method="POST" action="{{ route('store.contact.send') }}" class="relative grid md:grid-cols-2 gap-4" novalidate>
              @csrf

              <div>
                <label class="form-label">{{ __('messages.YourName') }} *</label>
                <input type="text" name="name" class="input" required>
              </div>

              <div>
                <label class="form-label">{{ __('messages.EmailAddress') }} *</label>
                <input type="email" name="email" class="input" required>
              </div>

              <div>
                <label class="form-label">{{ __('messages.PhoneOptional') }}</label>
                <input type="text" name="phone" class="input">
              </div>

              <div>
                <label class="form-label">{{ __('messages.Subject') }}</label>
                <input type="text" name="subject" class="input" placeholder="{{ __('messages.HowCanWeHelp') }}">
              </div>

              <div class="md:col-span-2">
                <label class="form-label">{{ __('messages.Message') }} *</label>
                <textarea name="message" rows="6" class="textarea" required></textarea>
              </div>

              <div class="absolute w-px h-px overflow-hidden opacity-0 pointer-events-none" style="clip-path: inset(50%);" aria-hidden="true">
                <input type="text" name="company" tabindex="-1" autocomplete="off">
              </div>

              <div class="md:col-span-2 flex items-center justify-between flex-wrap gap-3 pt-1">
                <small class="text-fg-muted text-xs">{{ __('messages.ReplyWithinOneBusinessDay') }}</small>
                <button id="contactSubmit" type="submit" class="btn btn-primary btn-lg w-full sm:w-auto">
                  <x-store.icon name="send" class="w-4 h-4 rtl:-scale-x-100" />{{ __('messages.SendMessage') }}
                </button>
              </div>

              <div class="md:col-span-2 hidden has-[#contactAlert:not(.hidden)]:block [&>.alert]:rounded-2xl">
                <div id="contactAlert" class="alert hidden" role="alert" aria-live="polite"></div>
              </div>
            </form>
        </div>

        @if($address)
          <div class="rounded-3xl overflow-hidden border border-line-subtle bg-bg-muted">
            <div class="aspect-video w-full">
              <iframe
                class="w-full h-full block border-0"
                src="https://www.google.com/maps?q={{ urlencode($address) }}&output=embed"
                loading="lazy"
                referrerpolicy="no-referrer-when-downgrade"
                allowfullscreen>
              </iframe>
            </div>
          </div>
        @endif
      </div>
    </div>
  </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var form = document.getElementById('contactForm');
  var btn  = document.getElementById('contactSubmit');
  var box  = document.getElementById('contactAlert');

  function clearValidation() {
    var invalids = form.querySelectorAll('.is-invalid');
    for (var i = 0; i < invalids.length; i++) {
      invalids[i].classList.remove('is-invalid');
      invalids[i].style.borderColor = '';
    }
    var dyn = form.querySelectorAll('.js-dyn-err');
    for (var j = 0; j < dyn.length; j++) dyn[j].parentNode.removeChild(dyn[j]);
  }

  function showAlert(type, html) {
    box.className = 'alert alert-' + type;
    box.innerHTML = html;
    box.classList.remove('hidden');
    box.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    clearValidation();
    box.classList.add('hidden');

    var originalBtnHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<svg class="animate-spin w-4 h-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path></svg>{{ __("messages.Sending") }}';

    var fd = new FormData(form);

    fetch(form.action, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value
      },
      body: fd
    })
    .then(function (resp) {
      var ct = (resp.headers.get('content-type') || '').toLowerCase();
      if (ct.indexOf('application/json') !== -1) {
        return resp.json().then(function (json) { return { ok: resp.ok, status: resp.status, data: json }; });
      }
      return resp.text().then(function (text) { return { ok: resp.ok, status: resp.status, data: { message: text } }; });
    })
    .then(function (res) {
      if (res.ok) {
        showAlert('success', (res.data && res.data.message) ? res.data.message : '{{ __("messages.ContactSuccess") }}');
        form.reset();
        return;
      }

      if (res.status === 422 && res.data && res.data.errors) {
        var errors = res.data.errors || {};
        var listHtml = '<strong>{{ __("messages.FixFollowingAndTryAgain") }}</strong><ul class="mb-0 list-disc ps-5 mt-1">';
        for (var field in errors) {
          if (!errors.hasOwnProperty(field)) continue;
          var msgs = errors[field];
          for (var k = 0; k < msgs.length; k++) listHtml += '<li>' + msgs[k] + '</li>';
          var input = form.querySelector('[name="' + field + '"]');
          if (input) {
            input.classList.add('is-invalid');
            input.style.borderColor = 'rgb(var(--color-danger))';
            var div = document.createElement('div');
            div.className = 'js-dyn-err text-xs text-danger mt-1';
            div.textContent = msgs[0];
            if (input.parentNode) input.parentNode.appendChild(div);
          }
        }
        listHtml += '</ul>';
        showAlert('danger', listHtml);
        return;
      }

      var msg = (res.data && (res.data.message || res.data.error)) || '{{ __("messages.SomethingWentWrong") }}';
      showAlert('danger', msg);
    })
    .catch(function () {
      showAlert('danger', '{{ __("messages.NetworkErrorTryAgain") }}');
    })
    .finally(function () {
      btn.disabled = false;
      btn.innerHTML = originalBtnHtml;
    });
  });
});
</script>
@endsection
