@extends('layouts.store')

@section('content')
<div class="container pt-8 lg:pt-12 pb-16 lg:pb-24">
  <article class="max-w-3xl mx-auto">
    <nav class="crumbs mb-6 flex-wrap" aria-label="breadcrumb">
      <a href="{{ route('store.index') }}">{{ __('messages.Home') }}</a>
      <x-store.icon name="chevron-right" class="w-4 h-4 sep rtl:rotate-180" />
      <span class="text-fg-secondary truncate">{{ $page->title }}</span>
    </nav>

    <h1 class="text-3xl sm:text-4xl lg:text-5xl font-extrabold tracking-tight leading-[1.2] text-fg-primary mb-8 lg:mb-10">{{ $page->title }}</h1>
    <div class="cms-content text-fg-secondary text-base sm:text-[1.0625rem] leading-8">
      {!! $page->content ? \App\Support\SafeHtml::clean($page->content) : '<p class="text-fg-muted">'.e(__('messages.NoContent')).'</p>' !!}
    </div>
  </article>
</div>

<style>
  .cms-content > :first-child { margin-top: 0; }
  .cms-content h1, .cms-content h2, .cms-content h3, .cms-content h4 { color: rgb(var(--color-fg-primary)); font-weight: 800; letter-spacing: -0.01em; line-height: 1.35; margin: 2em 0 .6em; }
  .cms-content h1 { font-size: 1.75rem; } .cms-content h2 { font-size: 1.45rem; } .cms-content h3 { font-size: 1.2rem; } .cms-content h4 { font-size: 1.05rem; }
  .cms-content p { margin: 0 0 1.25em; }
  .cms-content strong, .cms-content b { color: rgb(var(--color-fg-primary)); font-weight: 700; }
  .cms-content ul, .cms-content ol { margin: 0 0 1.25em; padding-inline-start: 1.5em; }
  .cms-content li { margin: .35em 0; }
  .cms-content ul { list-style: disc; } .cms-content ol { list-style: decimal; }
  .cms-content li::marker { color: rgb(var(--color-fg-muted)); }
  .cms-content a { color: rgb(var(--color-accent-500)); text-decoration: underline; text-underline-offset: 3px; }
  .dark .cms-content a { color: rgb(var(--color-accent-400)); }
  .cms-content img { max-width: 100%; height: auto; border-radius: 1.25rem; margin: 1.75em 0; }
  .cms-content blockquote { border-inline-start: 3px solid rgb(var(--color-accent-500)); padding: .25em 0; padding-inline-start: 1.25rem; color: rgb(var(--color-fg-primary)); font-size: 1.1em; margin: 1.75em 0; }
  .cms-content hr { border: 0; height: 1px; background: rgb(var(--color-border-subtle)); margin: 2.5em 0; }
  .cms-content table { width: 100%; border-collapse: collapse; margin: 0 0 1.25em; font-size: .95em; display: block; overflow-x: auto; }
  .cms-content th, .cms-content td { border-bottom: 1px solid rgb(var(--color-border-subtle)); padding: .6em .75em; text-align: start; }
  .cms-content th { color: rgb(var(--color-fg-primary)); font-weight: 700; }
  .cms-content code { background: rgb(var(--color-bg-muted)); border-radius: .375rem; padding: .1em .35em; font-size: .9em; }
</style>
@endsection
