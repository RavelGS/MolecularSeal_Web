@extends('layouts.app')
@section('title', 'Pendamping Investigasi Nara')

@section('content')
<header class="page-title split">
    <div>
        <p class="eyebrow">Mode Web Tanpa AR · MS60 FK-R1</p>
        <h1>Pendamping Investigasi Nara</h1>
        <p>Catat pilihan pertama, percobaan kedua, lima bukti, kode akhir, dan catatan pribadi secara anti-bocoran.</p>
    </div>
    <div class="actions">
        <a class="button small" href="{{ route('book.index') }}">Buka E-book</a>
        <a class="button small ghost" href="{{ route('app.show') }}">Unduh App AR</a>
    </div>
</header>

@unless($isLoggedIn)
    <p class="notice">Mode tamu: progres tersimpan di browser ini. <a href="{{ route('login') }}">Masuk akun</a> agar catatan dan progres dapat dilanjutkan otomatis antara HP (Unity) dan Web.</p>
@endunless

<div class="companion-standalone-wrap">
    <div class="nara-shell"
         data-nara-companion
             data-profile="{{ auth()->id() ?? 'anon' }}"
         data-mode="standalone"
         data-logged-in="{{ $isLoggedIn ? '1' : '0' }}"
         data-sync-base="{{ $syncBaseUrl ?? '' }}"
         data-ebook-base="{{ $ebookBaseUrl }}"
         data-csrf="{{ csrf_token() }}"
         data-initial-run='@json($initialRun)'>
        <div class="nara-body" data-nara-body>
            <p class="muted">Memuat Meja Nara...</p>
        </div>
        <nav class="nara-nav" data-nara-nav aria-label="Tab pendamping investigasi" hidden></nav>
        <div class="nara-status-bar" data-nara-status></div>
    </div>
</div>

<dialog class="modal-dialog compact-modal" data-nara-reset-dialog>
    <div class="modal-head split">
        <div>
            <p class="eyebrow">Konfirmasi</p>
            <h2>Mulai dari awal?</h2>
        </div>
        <form method="dialog"><button class="button small">Tutup</button></form>
    </div>
    <p class="muted">Putaran baru akan membuat ID sesi baru. Jawaban, lima bukti, dan catatan putaran aktif akan direset ke awal.</p>
    <div class="actions" style="margin-top:14px">
        <form method="dialog"><button class="button">Batal</button></form>
        <button type="button" class="button primary" data-nara-confirm-reset>Mulai putaran baru</button>
    </div>
</dialog>

<script defer src="{{ asset('companion.js') }}?v={{ filemtime(public_path('companion.js')) }}"></script>
@endsection
