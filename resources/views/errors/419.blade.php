@extends('layouts.app')

@section('title', 'Session expired')

@section('content')
    <main class="mx-auto max-w-xl px-5 py-16">
        <div role="alert" class="rounded-xl border border-amber-200 bg-amber-50 p-6">
            <h1 class="text-xl font-semibold text-amber-950">Your session expired</h1>
            <p class="mt-2 text-sm text-amber-900">{{ $message ?? 'Please refresh the page and try again.' }}</p>
            <a href="javascript:location.reload()" class="mt-5 inline-flex min-h-11 items-center rounded-lg bg-[var(--rr-primary)] px-4 text-sm font-semibold text-white">Refresh and retry</a>
        </div>
    </main>
@endsection
