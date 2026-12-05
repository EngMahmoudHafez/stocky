{{-- Product size guide modal. Opened by #pdpSizeGuideBtn on the product page. --}}
@if($sizeGuide)
@php
  $sg = $sizeGuide;
  $sgColumns = is_array($sg->columns) ? $sg->columns : [];
  $sgRows = is_array($sg->rows) ? $sg->rows : [];
@endphp

<div id="size-guide-modal" class="sg-root hidden" role="dialog" aria-modal="true" aria-label="{{ __('messages.SizeGuide') }}">
  <div class="sg-overlay" data-sg-close></div>
  <div class="sg-card">
    <div class="sg-head">
      @if($sg->image)
        <img class="sg-thumb" src="{{ url('/images/size_guides/'.$sg->image) }}" alt="{{ $sg->name }}">
      @else
        <span class="sg-icon" aria-hidden="true"><x-store.icon name="ruler" class="w-5 h-5" /></span>
      @endif
      <div class="min-w-0">
        <div class="text-xs font-semibold text-fg-muted">{{ __('messages.SizeGuide') }}</div>
        <h3 class="sg-title">{{ $sg->name }}</h3>
      </div>
      <button type="button" class="sg-close" data-sg-close aria-label="{{ __('messages.Close') }}"><x-store.icon name="x" class="w-5 h-5" /></button>
    </div>
    <div class="sg-body">
      @if(count($sgColumns) && count($sgRows))
        <div class="sg-table-wrap">
          <table class="sg-table">
            <thead>
              <tr>
                @foreach($sgColumns as $col)
                  <th>{{ $col }}</th>
                @endforeach
              </tr>
            </thead>
            <tbody>
              @foreach($sgRows as $row)
                <tr>
                  @foreach($sgColumns as $ci => $col)
                    <td>{{ $row[$ci] ?? '' }}</td>
                  @endforeach
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @else
        <p class="text-fg-muted text-sm">{{ __('messages.NoSizeGuideData') }}</p>
      @endif
    </div>
  </div>
</div>

<style>
  .sg-root { position: fixed; inset: 0; z-index: 1000; display: flex; align-items: center; justify-content: center; padding: 1rem; }
  .sg-root.hidden { display: none; }
  .sg-overlay { position: absolute; inset: 0; background: rgb(0 0 0 / .55); backdrop-filter: blur(4px); }
  .sg-card { position: relative; z-index: 1; width: min(680px, 100%); max-height: 88vh; overflow: auto;
             background: rgb(var(--color-bg-elevated)); color: rgb(var(--color-fg-primary));
             border: 1px solid rgb(var(--color-border-subtle)); border-radius: 28px; box-shadow: var(--shadow-lg);
             animation: sg-pop .2s cubic-bezier(.2,.8,.2,1); }
  @keyframes sg-pop { from { transform: translateY(8px) scale(.97); opacity: 0; } to { transform: none; opacity: 1; } }
  .sg-head { display: flex; align-items: center; gap: 14px; padding: 20px 24px; border-bottom: 1px solid rgb(var(--color-border-subtle)); }
  .sg-thumb { width: 52px; height: 52px; flex-shrink: 0; object-fit: contain; border-radius: 16px; background: rgb(var(--color-bg-muted)); }
  .sg-icon { width: 44px; height: 44px; flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 9999px;
             background: rgb(var(--color-accent-500) / .1); color: rgb(var(--color-accent-fg)); }
  .sg-title { font-size: 1.15rem; font-weight: 800; letter-spacing: -.01em; margin: 2px 0 0; }
  .sg-close { margin-inline-start: auto; flex-shrink: 0; width: 40px; height: 40px; display: inline-flex; align-items: center; justify-content: center;
              border-radius: 9999px; border: 1px solid rgb(var(--color-border-subtle)); background: rgb(var(--color-bg-surface));
              color: rgb(var(--color-fg-secondary)); cursor: pointer; transition: background-color .15s, color .15s; }
  .sg-close:hover { background: rgb(var(--color-bg-muted)); color: rgb(var(--color-fg-primary)); }
  .sg-body { padding: 20px 24px 24px; }
  .sg-table-wrap { overflow-x: auto; border: 1px solid rgb(var(--color-border-subtle)); border-radius: 16px; }
  .sg-table { width: 100%; border-collapse: collapse; font-size: .875rem; font-variant-numeric: tabular-nums; }
  .sg-table th, .sg-table td { padding: 11px 14px; text-align: center; white-space: nowrap; }
  .sg-table thead th { background: rgb(var(--color-bg-muted)); color: rgb(var(--color-fg-primary)); font-weight: 700; }
  .sg-table tbody td { color: rgb(var(--color-fg-secondary)); border-top: 1px solid rgb(var(--color-border-subtle)); }
  .sg-table tbody td:first-child { color: rgb(var(--color-fg-primary)); font-weight: 700; }
  .sg-table tbody tr:hover td { background: rgb(var(--color-bg-muted) / .5); }
</style>

<script>
(function(){
  const modal = document.getElementById('size-guide-modal');
  const openBtn = document.getElementById('pdpSizeGuideBtn');
  if (!modal || !openBtn) return;

  function open(){ modal.classList.remove('hidden'); document.body.style.overflow = 'hidden'; }
  function close(){ modal.classList.add('hidden'); document.body.style.overflow = ''; }

  openBtn.addEventListener('click', open);
  modal.querySelectorAll('[data-sg-close]').forEach(el => el.addEventListener('click', close));
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && !modal.classList.contains('hidden')) close(); });
})();
</script>
@endif
