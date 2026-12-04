@php
  // Expected vars: $q, $cat, $collection, $min, $max, $sort, $categories, $collections
  $isDrawer = $isDrawer ?? $isOffcanvas ?? false;
  $fcCurrency = $s->currency_code ?? '';
@endphp

<form method="get" action="{{ route('store.shop') }}" class="space-y-4">
  @foreach(request()->except(['page']) as $k => $v)
    @if(!in_array($k, ['q','category','collection','min','max','sort', ...array_keys($catalogOptions)]))
      @if(is_array($v))
        @foreach($v as $vv)<input type="hidden" name="{{ $k }}[]" value="{{ $vv }}">@endforeach
      @else
        <input type="hidden" name="{{ $k }}" value="{{ $v }}">
      @endif
    @endif
  @endforeach

  <div class="{{ $isDrawer ? '' : 'rounded-2xl border border-line-subtle bg-bg-surface shadow-sm' }}">
    <div class="{{ $isDrawer ? 'space-y-5' : 'p-5 space-y-5' }}">
      @unless($isDrawer)
        <div class="flex items-center justify-between">
          <h6 class="m-0 inline-flex items-center gap-2 text-base font-extrabold text-fg-primary">
            <x-store.icon name="sliders" class="w-4 h-4 text-accent-500 dark:text-fg-secondary" />{{ __('messages.Filters') }}
          </h6>
          <a href="{{ route('store.shop') }}" class="text-xs font-semibold text-fg-muted hover:text-accent-500 transition-colors">{{ __('messages.Reset') }}</a>
        </div>
      @endunless

      <div>
        <label class="form-label text-xs font-semibold uppercase tracking-wider text-fg-muted">{{ __('messages.Search') }}</label>
        <div class="relative">
          <x-store.icon name="search" class="absolute start-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-fg-muted pointer-events-none" />
          <input type="text" name="q" value="{{ $q }}" class="input ps-10"
                 placeholder="{{ __('messages.SearchProducts') }}">
        </div>
      </div>

      <div class="h-px bg-line-subtle"></div>

      <div class="space-y-4">
        <div>
          <label class="form-label text-xs font-semibold uppercase tracking-wider text-fg-muted">{{ __('messages.Category') }}</label>
          <select name="category" class="select">
            <option value="">{{ __('messages.AllCategories') }}</option>
            @foreach($categories as $c)
              <option value="{{ $c->id }}" @selected((string)$cat === (string)$c->id)>{{ $c->name }}</option>
            @endforeach
          </select>
        </div>

        <div>
          <label class="form-label text-xs font-semibold uppercase tracking-wider text-fg-muted">{{ __('messages.Collection') }}</label>
          <select name="collection" class="select">
            <option value="">{{ __('messages.AllCollections') }}</option>
            @foreach($collections as $co)
              @php $isSelected = (string)$collection === (string)$co->slug || (string)$collection === (string)$co->id; @endphp
              <option value="{{ $co->slug }}" @selected($isSelected)>{{ $co->title ?: $co->slug }}</option>
            @endforeach
          </select>
        </div>

        @if(collect($catalogOptions)->filter()->isNotEmpty())
        <div class="grid grid-cols-2 gap-3">
          @foreach($catalogOptions as $attribute => $values)
            @if($values)
              <label class="block min-w-0">
                <span class="form-label text-xs font-semibold uppercase tracking-wider text-fg-muted">{{ __('catalog.'.$attribute) }}</span>
                <select name="{{ $attribute }}" class="select">
                  <option value="">{{ __('catalog.all') }}</option>
                  @foreach($values as $value)
                    <option value="{{ $value }}" @selected(($catalogFilters[$attribute] ?? '') === $value)>{{ $value }}</option>
                  @endforeach
                </select>
              </label>
            @endif
          @endforeach
        </div>
        @endif
      </div>

      <div class="h-px bg-line-subtle"></div>

      <div>
        <div class="form-label text-xs font-semibold uppercase tracking-wider text-fg-muted">
          {{ __('messages.Price') }}
          @if($fcCurrency)<span class="normal-case tracking-normal font-medium">({{ $fcCurrency }})</span>@endif
        </div>
        <div class="grid grid-cols-[1fr_auto_1fr] items-end gap-2">
          <div>
            <label class="block text-[11px] text-fg-muted mb-1">{{ __('messages.MinPrice') }}</label>
            <input type="number" step="0.01" min="0" name="min" value="{{ $min }}" class="input tabular-nums" placeholder="0">
          </div>
          <span class="h-11 inline-flex items-center text-fg-muted">–</span>
          <div>
            <label class="block text-[11px] text-fg-muted mb-1">{{ __('messages.MaxPrice') }}</label>
            <input type="number" step="0.01" min="0" name="max" value="{{ $max }}" class="input tabular-nums" placeholder="9999">
          </div>
        </div>
      </div>

      <div class="h-px bg-line-subtle"></div>

      <div>
        <label class="form-label text-xs font-semibold uppercase tracking-wider text-fg-muted">{{ __('messages.Sort') }}</label>
        <select name="sort" class="select">
          <option value="latest" @selected(($sort ?? 'latest') === 'latest')>{{ __('messages.Latest') }}</option>
          <option value="price_asc" @selected($sort === 'price_asc')>{{ __('messages.PriceUp') }}</option>
          <option value="price_desc" @selected($sort === 'price_desc')>{{ __('messages.PriceDown') }}</option>
        </select>
      </div>

      <div class="{{ $isDrawer ? 'sticky bottom-0 -mx-5 -mb-5 px-5 py-4 bg-bg-base border-t border-line-subtle flex gap-2' : 'pt-1' }}">
        <button class="btn btn-primary {{ $isDrawer ? 'flex-1' : 'btn-block' }}">
          <x-store.icon name="filter" class="w-4 h-4" />
          {{ $isDrawer ? __('messages.ApplyAndClose') : __('messages.ApplyFilters') }}
        </button>
        @if($isDrawer)
          <a href="{{ route('store.shop') }}" class="btn btn-secondary">{{ __('messages.Reset') }}</a>
        @endif
      </div>
    </div>
  </div>
</form>
