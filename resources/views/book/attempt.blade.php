@extends('layouts.app')
@section('title', 'Pengerjaan tugas')

@section('content')
@php
    $arPageNums = [5, 7, 9, 11, 19, 21, 25, 36, 37, 39, 61];
    $isArPage = in_array($number, $arPageNums, true);
    $seriesLabel = $assignment->case_id === 'K2' ? 'Seri B · Ekstrinsik' : 'Seri A · Intrinsik';
@endphp
<header class="page-title split">
    <div>
        <p class="eyebrow">{{ $seriesLabel }} · Percobaan {{ $attempt->ordinal }}</p>
        <h1>{{ $assignment->name }}</h1>
        <p data-attempt-page-label>Halaman {{ $number }} · {{ $version->title }}</p>
    </div>
    <div class="actions">
        <button type="button" class="button small mobile-companion-trigger" data-mobile-companion-open>Panel Nara</button>
        <a class="button small" href="{{ $attempt->submitted_at ? route('attempt.result', $attempt) : route('portal') }}">&larr; Kembali</a>
    </div>
</header>

<div class="attempt-workspace">
    <div class="attempt-book-col stack" data-async-attempt-book>
        @unless($attempt->submitted_at)
            <section class="panel stack compact">
                <div class="split">
                    <div>
                        <strong>{{ $progress }} dari {{ $required->count() }} soal wajib</strong>
                        <p class="muted">Pilihan pertama tiap soal otomatis terkunci dan disinkronkan antara HP &amp; Web.</p>
                    </div>
                    <div class="actions">
                        <a class="button small" href="{{ route('attempt.read', [$attempt, 32]) }}" data-async-attempt-link>Jejak buku</a>
                        <a class="button primary small" href="{{ route('attempt.read', [$attempt, $nextRequired]) }}" data-async-attempt-link>{{ $nextRequired === 40 ? 'Ke gerbang hasil' : 'Soal wajib berikutnya' }}</a>
                    </div>
                </div>
                <div class="attempt-progress" role="progressbar" aria-label="Soal wajib selesai" aria-valuemin="0" aria-valuemax="{{ $required->count() }}" aria-valuenow="{{ $progress }}">
                    <div class="progress-segments">
                        @for($seg = 1; $seg <= max(1, $required->count()); $seg++)
                            <span class="progress-seg @if($seg <= $progress) is-filled @endif"></span>
                        @endfor
                    </div>
                </div>
                @if($quiz && $answers->has($quiz['quiz_id']))
                    <p class="muted">Pilihan pertama <code>{{ $quiz['quiz_id'] }}</code>: <strong>{{ $answers[$quiz['quiz_id']] }}</strong></p>
                @endif
            </section>
        @endunless

        @if($isArPage)
            <p class="notice ar-web-note">
                <strong>Mode Web (Tanpa AR):</strong> Halaman {{ $number }} mendukung model 3D AR di Aplikasi Android Molecular Seal. Di Web, kamu tetap dapat menyelesaikan seluruh soal, bukti, dan cerita secara penuh.
            </p>
        @endif

        @if($showSubmit)
            <form class="panel stack compact" method="post" action="{{ route('attempt.submit', $attempt) }}">
                @csrf
                <div class="split">
                    <div>
                        <h2>Kirim hasil ke guru</h2>
                        @if($progress < $required->count())
                            <p class="muted">Masih ada {{ $required->count() - $progress }} soal wajib yang belum dijawab.</p>
                        @else
                            <p class="muted">Seluruh soal wajib sudah lengkap. Kirim untuk melihat nilai resmi.</p>
                        @endif
                    </div>
                    @if($progress === $required->count())
                        <button class="button primary" type="submit">Kirim hasil</button>
                    @endif
                </div>
            </form>
        @endif

        @include('book.sheet', ['hotspots' => $links])

        @if(!$attempt->submitted_at && $number !== 40 && $links === [])
            <div class="actions"><a class="button" href="{{ route('attempt.read', [$attempt, $nextRequired]) }}">Lanjutkan dari jejak &rarr;</a></div>
        @endif
    </div>

    <aside class="attempt-companion-col" data-companion-drawer aria-label="Panel Pendamping Investigasi Nara">
        <div class="companion-drawer-head">
            <strong>Pendamping Investigasi Nara</strong>
            <button type="button" class="button small" data-mobile-companion-close>Tutup</button>
        </div>
        <div class="nara-shell is-embedded"
             data-nara-companion
             data-profile="{{ auth()->id() ?? 'anon' }}"
             data-mode="assignment"
             data-logged-in="1"
             data-locked-series="{{ $assignment->case_id === 'K2' ? 'B' : 'A' }}"
             data-assignment-id="{{ $assignment->id }}"
             data-attempt-id="{{ $attempt->id }}"
             data-attempt-submitted="{{ $attempt->submitted_at ? '1' : '0' }}"
             data-current-book-page="{{ $number }}"
             data-attempt-page-template="{{ url('/sesi/'.$attempt->id.'/halaman/__PAGE__') }}"
             data-sync-base="{{ url('/pendamping/runs') }}"
             data-csrf="{{ csrf_token() }}"
             data-initial-run='@json($companionRun)'>
            <div class="nara-body" data-nara-body>
                <p class="muted">Memuat panel pendamping...</p>
            </div>
            <nav class="nara-nav" data-nara-nav aria-label="Tab pendamping tugas"></nav>
            <div class="nara-status-bar" data-nara-status></div>
        </div>
    </aside>
</div>

<div class="mobile-companion-dock" data-mobile-companion-dock>
    <button type="button" data-dock-tab="play">Kartu</button>
    <button type="button" data-dock-tab="trail">Jejak</button>
    <button type="button" data-dock-tab="proof">Bukti</button>
    <button type="button" data-dock-tab="notes">Catatan</button>
</div>

<script defer src="{{ asset('companion.js') }}?v={{ filemtime(public_path('companion.js')) }}"></script>
@endsection
