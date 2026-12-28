/* Molecular Seal MS60 FK-R1 · Web Companion Engine (1:1 parity with Unity Companion R1 & index.html, without AR) */
(() => {
    const root = document.querySelector('[data-nara-companion]');
    if (!root) return;

    const bodyEl = root.querySelector('[data-nara-body]');
    const navEl = root.querySelector('[data-nara-nav]');
    const statusEl = root.querySelector('[data-nara-status]');
    const drawer = document.querySelector('[data-companion-drawer]');
    const resetDialog = document.querySelector('[data-nara-reset-dialog]');

    const mode = root.dataset.mode || 'standalone';
    const isLoggedIn = root.dataset.loggedIn === '1';
    const lockedSeries = root.dataset.lockedSeries || '';
    const assignmentId = root.dataset.assignmentId ? Number(root.dataset.assignmentId) : null;
    const attemptId = root.dataset.attemptId || null;
    const attemptSubmitted = root.dataset.attemptSubmitted === '1';
    const currentBookPage = root.dataset.currentBookPage ? Number(root.dataset.currentBookPage) : null;
    const attemptPageTpl = root.dataset.attemptPageTemplate || '';
    const ebookBase = root.dataset.ebookBase || '';
    const syncBase = root.dataset.syncBase || '';
    const csrfToken = root.dataset.csrf || '';

    const profile = root.dataset.profile || 'anon';
    const STORAGE_KEY = `ms60.nara.r1.${profile}.${attemptId || 'standalone'}`;
    const phaseOrder = ['read', 'again', 'route', 'series', 'gate', 'verify', 'decision', 'end', 'done'];
    const progress = run => [
        run.phase === 'done' ? 1 : 0, run.step, Object.keys(run.answers).length, run.decisions.length,
        Object.values(run.answers).filter(a => a.second).length, phaseOrder.indexOf(run.phase),
    ].reduce((score, n) => score * 32 + n, 0);

    const EVIDENCE_NAMES = ['Luka', 'Trombosit', 'Jalur pilihan', 'Serat awal', 'Rekaman'];
    const EVIDENCE_SLOTS = [0, 2, 4, 8, 9];
    const AR_PAGES = [5, 7, 9, 11, 19, 21, 25, 36, 37, 39, 61];
    const LETTERS = 'ABCD';

    // Exact MS60 FK-R1 rule bank (matches 03_Rute.csv & index.html)
    // [startPage, retryPage, correctKey, destA, destB, destC]
    const BANK = {
        Q01: [4, 5, 'B', 4, 11, 34],
        Q16: [11, 11, 'B', 10, 12, 35],
        Q03: [12, 13, 'A', 32, 12, 34],
        Q10: [6, 7, 'A', 16, 36, 10],
        Q12: [8, 9, 'C', 37, 8, 14],
        Q11: [16, 17, 'A', 18, 16, 36],
        Q13: [14, 15, 'B', 14, 18, 36],
        Q07: [18, 19, 'B', 18, 20, 36],
        Q09: [20, 21, 'C', 20, 37, 22],
        Q17: [22, 23, 'B', 22, 24, 20],
        Q08: [24, 25, 'A', 32, 24, 30],
        Q04: [26, 27, 'B', 36, 40, 39],
        Q14: [28, 29, 'C', 36, 28, 40],
    };

    const END_MAP = {
        49: [52, 44, 52, 43],
        50: [52, 43, 45, 52],
        44: [43, 52, 43, 41],
        45: [42, 43, 52, 43],
    };

    const uuid = () => {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
            const r = (Math.random() * 16) | 0;
            return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
        });
    };

    const esc = (v) => String(v ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;');

    const freshRun = () => ({
        run_uuid: attemptId || uuid(),
        version: null,
        series: lockedSeries || '',
        step: 0,
        phase: attemptSubmitted ? 'done' : 'read',
        dest: 0,
        answers: {},
        codes: ['', '', '', '', ''],
        findings: ['', '', '', '', ''],
        memo: {},
        decisions: [],
        optional_done: [],
        story_ending_page: null,
    });

    const hydrateFromServer = (dto) => {
        if (!dto || !dto.run_uuid) return null;
        const st = dto.state || {};
        const memoNorm = {};
        if (st.memo && typeof st.memo === 'object') {
            for (const [k, v] of Object.entries(st.memo)) {
                memoNorm[k] = typeof v === 'string'
                    ? { text: v, updated_at: dto.updated_at || new Date().toISOString() }
                    : { text: String(v?.text ?? ''), updated_at: v?.updated_at || new Date().toISOString() };
            }
        }
        return {
            run_uuid: dto.run_uuid,
            version: Number(dto.version) || 1,
            series: lockedSeries || dto.series || '',
            step: Math.max(0, Math.min(10, Number(dto.current_step) || 0)),
            phase: dto.phase || (attemptSubmitted ? 'done' : 'read'),
            dest: Number(st.dest) || 0,
            answers: (st.answers && typeof st.answers === 'object' && !Array.isArray(st.answers)) ? { ...st.answers } : {},
            codes: Array.from({ length: 5 }, (_, i) => String(st.codes?.[i] ?? '').replace(/[^0-9]/g, '').slice(0, 1)),
            findings: Array.from({ length: 5 }, (_, i) => String(st.findings?.[i] ?? '').slice(0, 140)),
            memo: memoNorm,
            decisions: Array.isArray(st.decisions) ? st.decisions : [],
            optional_done: Array.isArray(st.optional_done) ? st.optional_done : [],
            story_ending_page: st.story_ending_page ? Number(st.story_ending_page) : null,
        };
    };

    const loadInitialState = () => {
        let serverState = null;
        try {
            const raw = root.dataset.initialRun;
            if (raw && raw !== 'null') serverState = hydrateFromServer(JSON.parse(raw));
        } catch { /* ignore */ }

        if (attemptSubmitted && serverState) return serverState;

        try {
            const localRaw = localStorage.getItem(STORAGE_KEY);
            if (localRaw) {
                const parsed = JSON.parse(localRaw);
                if (parsed?.run_uuid && (!attemptId || parsed.run_uuid === attemptId)
                    && (!serverState || parsed.pending)) {
                    return { ...freshRun(), ...parsed, series: lockedSeries || parsed.series || '' };
                }
            }
        } catch { /* ignore */ }

        return serverState || freshRun();
    };

    let state = loadInitialState();
    let view = mode === 'assignment' ? 'play' : 'home';
    let pick = '';
    let notePage = currentBookPage || 4;
    let practiceDest = 0;
    let feedbackMsg = '';
    let syncStateText = isLoggedIn && syncBase
        ? (state.version ? `Tersinkron ke akun · v${state.version}` : 'Siap sinkron ke akun')
        : 'Tersimpan lokal di browser';
    let saveTimer = null;
    let syncInFlight = false;
    let syncQueued = false;
    let conflicts = 0;

    const getPath = () => [
        'Q01', 'Q16', 'Q03',
        state.series === 'B' ? 'Q12' : 'Q10',
        state.series === 'B' ? 'Q13' : 'Q11',
        'Q07', 'Q09', 'Q17', 'Q08',
        state.series === 'B' ? 'Q14' : 'Q04',
    ];

    const answeredCount = () => getPath().filter((q) => Boolean(state.answers[q]?.first)).length;

    const activeBookPage = () => {
        const q = getPath()[state.step];
        const map = {
            series: 32,
            gate: 40,
            verify: 51,
            done: 60,
            route: state.dest,
            end: state.dest,
            decision: state.dest,
            again: BANK[q]?.[1],
        };
        return map[state.phase] || BANK[q]?.[0] || 32;
    };

    const pageHref = (pNum) => {
        if (!pNum || pNum < 1 || pNum > 63) return '';
        if (mode === 'assignment' && attemptPageTpl) {
            if (!attemptSubmitted && [41, 42, 43, 46, 47, 48, 52].includes(pNum)) return '';
            return attemptPageTpl.replace('__PAGE__', String(pNum));
        }
        if (ebookBase && pNum <= 63) return `${ebookBase}/${pNum}`;
        return '';
    };

    const persistLocal = () => {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
        } catch {
            syncStateText = 'Penyimpanan lokal penuh. Salin catatanmu.';
            renderStatus();
        }
    };

    const mergeWithServer = (serverDto) => {
        const srv = hydrateFromServer(serverDto);
        if (!srv || srv.run_uuid !== state.run_uuid) return;
        if (state.series && srv.series && state.series !== srv.series) {
            // Keep independent investigations separate when two devices picked different series.
            state.run_uuid = uuid();
            state.version = null;
            return;
        }
        if (progress(srv) > progress(state)) {
            for (const field of ['series', 'phase', 'step', 'dest', 'decisions', 'story_ending_page']) {
                state[field] = srv[field];
            }
            pick = '';
        }
        state.optional_done = [...new Set([...state.optional_done, ...srv.optional_done])];
        const mergedAnswers = { ...srv.answers };
        for (const [qid, loc] of Object.entries(state.answers)) {
            const prev = mergedAnswers[qid] || {};
            mergedAnswers[qid] = {
                first: prev.first || loc.first || null,
                first_at: prev.first ? prev.first_at : (loc.first_at || null),
                second: prev.second || loc.second || null,
                second_at: prev.second ? prev.second_at : (loc.second_at || null),
                retry_pending: (prev.second || loc.second) ? false : Boolean(loc.retry_pending ?? prev.retry_pending),
            };
        }
        const mergedMemo = { ...srv.memo };
        for (const [pg, locEntry] of Object.entries(state.memo)) {
            const srvEntry = mergedMemo[pg];
            if (!srvEntry || Date.parse(locEntry.updated_at) >= Date.parse(srvEntry.updated_at)) {
                mergedMemo[pg] = locEntry;
            }
        }
        state.version = srv.version;
        state.answers = mergedAnswers;
        state.memo = mergedMemo;
        state.codes = state.codes.map((c, i) => c || srv.codes[i] || '');
        state.findings = state.findings.map((f, i) => f || srv.findings[i] || '');
    };

    const syncToServer = async () => {
        if (!isLoggedIn || !syncBase) return;
        if (syncInFlight) {
            syncQueued = true;
            return;
        }
        syncInFlight = true;
        const sentUuid = state.run_uuid;
        const sentRevision = state.editRevision;
        syncStateText = 'Menyinkronkan ke akun...';
        renderStatus();

        const payload = {
            edition: 'ms60-fk-r1',
            series: state.series || null,
            assignment_id: assignmentId,
            attempt_id: attemptId,
            current_step: state.step,
            current_page: activeBookPage(),
            phase: state.phase,
            base_version: state.version,
            state: {
                dest: state.dest,
                answers: state.answers,
                codes: state.codes,
                findings: state.findings,
                memo: state.memo,
                decisions: state.decisions,
                optional_done: state.optional_done,
                story_ending_page: state.story_ending_page,
            },
        };

        try {
            const res = await fetch(`${syncBase}/${encodeURIComponent(state.run_uuid)}`, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(payload),
            });

            if (sentUuid !== state.run_uuid) return;
            if (res.status === 409) {
                const body = await res.json();
                if (sentUuid === state.run_uuid && body?.data?.run_uuid === sentUuid) {
                    mergeWithServer(body.data);
                    persistLocal();
                    render(false);
                    syncQueued = ++conflicts <= 2;
                    if (!syncQueued) syncStateText = 'Konflik berulang. Periksa progres sebelum melanjutkan.';
                    return;
                }
            }

            if (res.ok) {
                const body = await res.json();
                if (sentUuid !== state.run_uuid) return;
                if (body?.data?.run_uuid !== sentUuid || !body.data.version) throw new Error('Respons sesi tidak cocok');
                conflicts = 0;
                state.version = Number(body.data.version);
                state.pending = sentRevision !== state.editRevision;
                persistLocal();
                syncStateText = `Tersinkron ke akun · v${state.version || 1}`;
            } else {
                syncStateText = 'Tersimpan lokal (menunggu koneksi)';
            }
        } catch {
            syncStateText = 'Offline · tersimpan lokal';
        } finally {
            syncInFlight = false;
            renderStatus();
            if (syncQueued) {
                syncQueued = false;
                syncToServer();
            }
        }
    };

    const save = (immediate = false) => {
        state.editRevision = (state.editRevision || 0) + 1;
        state.pending = Boolean(isLoggedIn && syncBase);
        persistLocal();
        if (!isLoggedIn || !syncBase) {
            syncStateText = 'Tersimpan lokal di browser';
            renderStatus();
            return;
        }
        window.clearTimeout(saveTimer);
        if (immediate) {
            syncToServer();
        } else {
            syncStateText = 'Menyimpan...';
            renderStatus();
            saveTimer = window.setTimeout(() => syncToServer(), 450);
        }
    };

    const renderStatus = () => {
        if (!statusEl) return;
        statusEl.innerHTML = `<span>${esc(syncStateText)}</span><span>MS60 FK-R1 · Tanpa AR</span>`;
    };

    const heroArt = `<svg class="nara-hero-art" viewBox="0 0 120 135" fill="none" aria-hidden="true"><circle cx="60" cy="64" r="55" stroke="#99c8b3" stroke-dasharray="2 5"/><g transform="rotate(12 60 65)"><rect x="26" y="20" width="72" height="94" rx="6" fill="#e3ac70"/></g><g transform="rotate(-9 60 65)"><rect x="17" y="18" width="74" height="95" rx="6" fill="#fff7df"/><path d="M29 37h48M29 48h32M29 59h41M29 70h28M29 81h44" stroke="#659e8e" stroke-width="3"/></g><circle cx="84" cy="87" r="21" fill="#b74936" stroke="#ffdaa3" stroke-width="3"/><path d="M84 73q-19 25 0 25q19 0 0-25" fill="#ffdfad"/></svg>`;

    const progressStrip = () => {
        const label = state.series ? `Seri ${state.series}` : 'Awal bersama';
        const segs = Array.from({ length: 10 }, (_, idx) => {
            const cls = idx < state.step ? 'is-filled' : (idx === state.step ? 'is-focus' : '');
            return `<i class="${cls}"></i>`;
        }).join('');
        return `<p class="nara-eyebrow">${esc(label)} · ${Math.min(state.step + 1, 10)} / 10</p><div class="nara-progress">${segs}</div>`;
    };

    const renderHome = () => {
        const count = answeredCount();
        const title = state.phase === 'done' ? 'Hasil akhir' : (count > 0 ? 'Lanjutkan' : 'Investigasi');
        const sub = count > 0 ? `Hlm. ${activeBookPage()} · ${count}/10 terisi` : 'Mulai dari hlm. 4 bersama Nara.';
        const cta = state.phase === 'done' ? 'Lihat hasil' : (count > 0 ? 'Buka catatan kasus &rarr;' : 'Mulai investigasi &rarr;');
        return `
            <p class="nara-eyebrow">Buku interaktif · MS60 FK-R1</p>
            <h2 class="nara-h1">Meja Nara</h2>
            <p class="nara-muted">Siapkan buku cetak atau e-book, lalu catat pilihanmu di sini. Progres yang tersinkron di akun dapat dilanjutkan di Aplikasi HP.</p>
            <div class="nara-hero">
                ${heroArt}
                <p class="nara-eyebrow">Mode kasus</p>
                <h3>${title}</h3>
                <p>${sub}</p>
                <button type="button" class="nara-btn nara-btn-light" data-action="view" data-val="play">${cta}</button>
            </div>
            <div class="nara-card">
                <p class="nara-eyebrow">Mode Web Tanpa Kamera AR</p>
                <h3>Model 3D AR tersedia di Aplikasi Android</h3>
                <p class="nara-muted">Di browser Web, seluruh investigasi, kartu navigasi, lima bukti, dan cerita tetap dapat diselesaikan 100% penuh tanpa kamera AR.</p>
                <div class="nara-row">
                    ${ebookBase ? `<a class="nara-btn" href="${esc(ebookBase)}/4">Buka E-book hlm. 4</a>` : ''}
                    <a class="nara-btn nara-btn-ghost" href="/app">Unduh App AR</a>
                </div>
            </div>
            <button type="button" class="nara-link" data-action="view" data-val="trail">Lihat daftar jejak &rarr;</button>
        `;
    };

    const renderChoices = (four) => {
        const list = [...LETTERS.slice(0, four ? 4 : 3)];
        const btns = list.map((ch) => `<button type="button" class="nara-opt ${pick === ch ? 'is-on' : ''}" data-action="pick" data-val="${ch}">${ch}</button>`).join('');
        return `<div class="nara-opts">${btns}</div><button type="button" class="nara-btn nara-btn-primary" data-action="lock" ${pick ? '' : 'disabled'}>Catat pilihan &amp; balik kartu</button>`;
    };

    const openPageButton = (pNum, label) => {
        const href = pageHref(pNum);
        if (!href) return '';
        const asyncAttr = mode === 'assignment' ? ' data-async-attempt-link' : '';
        return `<a class="nara-btn nara-btn-ghost" href="${esc(href)}"${asyncAttr}>${esc(label || `Buka hlm. ${pNum} di buku`)} &rarr;</a>`;
    };

    const renderPlay = () => {
        const path = getPath();
        const q = path[state.step];
        const k = BANK[q];
        const a = q ? state.answers[q] : null;
        const evIdx = EVIDENCE_SLOTS.indexOf(state.step);
        const curPage = activeBookPage();
        const d = state.dest;
        let html = progressStrip();

        if (state.phase === 'series') {
            if (lockedSeries) {
                html += `<h2 class="nara-h1">Seri ${lockedSeries} terkunci</h2>
                    <p class="nara-muted">Tugas kelas ini memakai <strong>Seri ${lockedSeries} · ${lockedSeries === 'A' ? 'Intrinsik' : 'Ekstrinsik'}</strong>. Tiga jawaban awalmu tetap tersimpan.</p>
                    <button type="button" class="nara-btn nara-btn-primary" data-action="series" data-val="${lockedSeries}">Lanjut ke Langkah 4 (${lockedSeries === 'A' ? 'Hlm. 6' : 'Hlm. 8'})</button>`;
                return html;
            }
            html += `<h2 class="nara-h1">Buka hlm. 32</h2>
                <p class="nara-muted">Pilih satu map untuk langkah 4, 5, dan 10. Tiga jawaban awal ikut tersimpan.</p>
                <button type="button" class="nara-btn" data-action="series" data-val="A"><strong>Seri A · Intrinsik</strong><small>Jalur kontak permukaan (Langkah 4A mulai hlm. 6)</small></button>
                <button type="button" class="nara-btn" data-action="series" data-val="B"><strong>Seri B · Ekstrinsik</strong><small>Jalur faktor jaringan (Langkah 4B mulai hlm. 8)</small></button>`;
            return html;
        }

        if (state.phase === 'gate') {
            html += `<h2 class="nara-h1">Buka hlm. 40</h2>
                <p class="nara-muted">10 jawaban wajib tersimpan tanpa tanda tanya tersisa.</p>
                ${openPageButton(40, 'Buka hlm. 40 di buku')}
                <button type="button" class="nara-btn" data-action="view" data-val="proof">Periksa lima bukti</button>
                <button type="button" class="nara-btn nara-btn-primary" data-action="phase" data-val="verify">Ke gerbang kode hlm. 51</button>`;
            return html;
        }

        if (state.phase === 'verify') {
            const codeDisplay = state.codes.map((c) => c || '–').join('');
            html += `<h2 class="nara-h1">Buka hlm. 51</h2>
                <p class="nara-muted">Cocokkan kode di kolom Seri ${esc(state.series || 'A')} pada buku.</p>
                <div class="nara-card">
                    <p class="nara-eyebrow">Kode dari catatanmu</p>
                    <div class="nara-big">${esc(codeDisplay)}</div>
                    <button type="button" class="nara-link" data-action="view" data-val="proof">Periksa atau ubah bukti</button>
                </div>
                ${openPageButton(51, 'Lihat tabel kode hlm. 51')}
                <label class="nara-label" for="nara-found-page">Halaman tujuan yang tercetak di buku</label>
                <div class="nara-row">
                    <input type="number" id="nara-found-page" min="1" max="63" placeholder="Nomor halaman">
                    <button type="button" class="nara-btn nara-btn-primary" data-action="verify-code">Buka tujuan</button>
                </div>
                ${feedbackMsg ? `<p class="nara-tag">${esc(feedbackMsg)}</p>` : ''}
                <small class="nara-muted">Jika kode tidak cocok, cek sumber bukti sesuai seri. Pilihan eksplisit 43 atau 52 juga diperbolehkan sesuai buku.</small>`;
            return html;
        }

        if (state.phase === 'decision') {
            html += `<h2 class="nara-h1">Buka hlm. ${d}</h2>
                <p class="nara-muted">Baca keputusan cerita di buku, lalu catat satu huruf di sini. Keputusan ini terpisah dari skor.</p>
                ${openPageButton(d, `Buka hlm. ${d} di buku`)}
                <div class="nara-card">${renderChoices(true)}</div>`;
            return html;
        }

        if (state.phase === 'end') {
            html += `<h2 class="nara-h1">Buka hlm. ${d}</h2>
                <p class="nara-muted">Baca akhir ceritamu di buku (atau kirim hasil tugas ke guru terlebih dahulu di hlm. 40), lalu buka halaman 60.</p>
                <button type="button" class="nara-btn nara-btn-primary" data-action="phase" data-val="done">Sudah membaca hlm. 60</button>`;
            return html;
        }

        if (state.phase === 'done') {
            const localScore = path.filter((qid) => state.answers[qid]?.first === BANK[qid][2]).length;
            const endingText = state.story_ending_page || d || '-';
            html = `<p class="nara-eyebrow">Seri ${esc(state.series || 'A')} · Hlm. 60</p>
                <h2 class="nara-h1">Hasil investigasi</h2>
                ${mode === 'assignment' && !attemptSubmitted ? `<p class="nara-muted">Nilai resmi tersedia setelah tugas dikirim.</p><a class="nara-btn nara-btn-primary" href="${esc(pageHref(40))}">Buka hlm. 40 untuk mengirim tugas</a>` : ''}
                <div class="nara-hero">
                    <small>Skor jawaban pertama</small>
                    <div class="nara-big">${localScore}/10</div>
                    <small>Akhir cerita · hlm. ${esc(endingText)}</small>
                </div>
                <p class="nara-muted">Skor mengukur pemahaman dan tidak menentukan akhir cerita. Cocokkan jawaban di hlm. 46-48, arsip serimu di hlm. ${state.series === 'B' ? 59 : 58}, latihan tambahan di hlm. 61-62.</p>
                <button type="button" class="nara-btn" data-action="view" data-val="trail">Periksa daftar jejak</button>
                ${mode === 'standalone' ? '<button type="button" class="nara-btn nara-btn-ghost" data-action="ask-reset">Putaran baru</button>' : ''}`;
            return html;
        }

        if (state.phase === 'route' && q && k && a) {
            const latest = a.second || a.first;
            const wrong = latest !== k[2];
            const retry = wrong && !a.second;
            html += `<p class="nara-eyebrow">Kartu Nara · Sisi tujuan</p>
                <h2 class="nara-h1">Buka hlm. ${d}</h2>
                <div class="nara-card">
                    <small class="nara-muted">${q} · Jawaban pertama</small>
                    <h3>${esc(a.first)}${retry ? ' <span class="nara-tag">?</span>' : ''}</h3>
                    ${a.second ? `<p class="nara-muted">Pilihan kedua · <strong>${esc(a.second)}</strong></p>` : ''}
                    <p class="nara-muted">Ikuti petunjuk pada halaman tujuan di buku.</p>
                </div>
                ${openPageButton(d, `Buka hlm. ${d} di buku`)}
                ${retry
                    ? `<div class="nara-hint">Tandai <strong>?</strong> dan ulangi satu kali. Jawaban pertama tetap tersimpan untuk skor.</div>
                       <button type="button" class="nara-btn nara-btn-primary" data-action="phase" data-val="again">Ulangi di hlm. ${k[1]}</button>`
                    : `<button type="button" class="nara-btn nara-btn-primary" data-action="next">${wrong ? 'Lewat hlm. 32 · lanjut' : (d === 32 ? 'Cek jejak & lanjut' : 'Lanjut langkah berikutnya')}</button>`
                }`;
            return html;
        }

        // Default: read / again (Card Front)
        const isRetry = Boolean(a?.first && !a?.second && a.first !== k[2]);
        html += `<h2 class="nara-h1">${isRetry ? `Ulangi ${q}` : `Buka hlm. ${curPage}`}</h2>
            <p class="nara-muted">${isRetry
                ? `Soal di hlm. ${k[1]}. Jawaban pertama (${a.first}) tetap terkunci untuk skor.`
                : `Baca buku hingga soal <strong>${q}</strong> di hlm. ${k[1]}.`}</p>
            ${openPageButton(isRetry ? k[1] : curPage, `Buka hlm. ${isRetry ? k[1] : curPage} di buku`)}
            ${evIdx >= 0 && !isRetry
                ? `<button type="button" class="nara-btn nara-evidence-shortcut" data-action="view" data-val="proof"><span>Bukti ${evIdx + 1} · ${EVIDENCE_NAMES[evIdx]}</span><code>${esc(state.codes[evIdx] || '+')}</code></button>`
                : ''}
            <div class="nara-card">
                <p class="nara-eyebrow">Kartu Nara · ${q}</p>
                <h3>${isRetry ? 'Pilihan kedua' : 'Pilihan pertama'}</h3>
                ${renderChoices(false)}
                <small class="nara-muted">Tujuan hanya terbuka setelah pilihan dicatat.</small>
            </div>
            ${AR_PAGES.includes(k[1]) ? `<p class="nara-ar-mini">Hlm. ${k[1]} memiliki animasi 3D AR di Aplikasi Android (opsional di Web).</p>` : ''}
            ${state.step === 9 ? '<button type="button" class="nara-link" data-action="view" data-val="practice">Latihan opsional · hlm. 30 (tanpa skor) &rarr;</button>' : ''}`;
        return html;
    };

    const renderProof = () => {
        const path = getPath();
        const digits = state.codes.map((c) => c || '–').join('');
        const rows = EVIDENCE_NAMES.map((name, i) => {
            const unlocked = state.step >= EVIDENCE_SLOTS[i] && (![2, 4].includes(i) || Boolean(state.series));
            const srcPage = BANK[path[EVIDENCE_SLOTS[i]]]?.[0] || '';
            return `<div class="nara-list">
                <div class="nara-row"><strong>${i + 1} · ${name}</strong><small class="nara-muted">${unlocked ? `Hlm. ${srcPage}` : `Langkah ${EVIDENCE_SLOTS[i] + 1}`}</small></div>
                ${unlocked ? `<div class="nara-row" style="margin-top:8px">
                    <input class="nara-digit" type="text" inputmode="numeric" maxlength="1" aria-label="Kode bukti ${i + 1}" value="${esc(state.codes[i])}" data-evidence-code="${i}">
                    <input type="text" maxlength="140" placeholder="Temuan singkat (opsional)" value="${esc(state.findings[i])}" data-evidence-finding="${i}">
                </div>` : ''}
            </div>`;
        }).join('');
        return `
            <p class="nara-eyebrow">Catatan investigasi</p>
            <h2 class="nara-h1">Lima bukti</h2>
            <p class="nara-muted">Salin satu angka kode bukti dan temuan singkatmu dari buku.</p>
            <div class="nara-hero">
                <small>Urutan bukti 1-5</small>
                <div class="nara-big" data-nara-digits>${esc(digits)}</div>
            </div>
            ${rows}
            <button type="button" class="nara-btn nara-btn-primary" data-action="view" data-val="play">Kembali ke kartu</button>
        `;
    };

    const renderTrail = () => {
        const path = getPath();
        const rows = path.map((qid, idx) => {
            const a = state.answers[qid];
            const pending = Boolean(a?.first && !a?.second && a.first !== BANK[qid][2]);
            const hiddenSeries = !state.series && [3, 4, 9].includes(idx);
            const sub = a?.second
                ? `Ulang ${a.second}`
                : (pending ? `Ulang hlm. ${BANK[qid][1]}` : (idx === state.step ? 'Langkah aktif' : ''));
            return `<div class="nara-row nara-list">
                <div><strong>${idx + 1}. ${hiddenSeries ? 'Sesuai seri' : qid}</strong>${sub ? ` <small class="nara-muted">· ${esc(sub)}</small>` : ''}</div>
                <strong class="nara-tag">${a?.first ? esc(a.first) + (pending ? ' ?' : '') : '-'}</strong>
            </div>`;
        }).join('');
        return `
            <p class="nara-eyebrow">Hlm. 32</p>
            <h2 class="nara-h1">Daftar jejak</h2>
            <p class="nara-muted">Huruf pertama untuk skor. Tanda <strong>?</strong> berarti perlu satu percobaan ulang.</p>
            ${rows}
            <button type="button" class="nara-btn nara-btn-primary" data-action="view" data-val="play">Lanjutkan dari hlm. ${activeBookPage()}</button>
        `;
    };

    const renderNotes = () => {
        const curText = state.memo[String(notePage)]?.text || '';
        const savedPages = Object.entries(state.memo)
            .filter(([, v]) => String(v?.text || '').trim().length > 0)
            .sort((a, b) => Number(a[0]) - Number(b[0]));
        const savedList = savedPages.length
            ? savedPages.map(([pg, v]) => `<button type="button" class="nara-btn" data-action="note-page" data-val="${pg}">Hlm. ${pg} · ${esc(String(v.text).slice(0, 34))}</button>`).join('')
            : '<p class="nara-muted">Belum ada catatan tersimpan.</p>';
        return `
            <p class="nara-eyebrow">Catatan pribadi · tidak dikirim ke guru</p>
            <h2 class="nara-h1">Catatan saya</h2>
            <label class="nara-label" for="nara-note-page">Halaman buku (1-63)</label>
            <input type="number" id="nara-note-page" min="1" max="63" value="${notePage}" data-note-page-input>
            <label class="nara-label" for="nara-note-text">Catatan hlm. ${notePage}</label>
            <textarea id="nara-note-text" rows="4" maxlength="1500" placeholder="Tulis temuan atau pengingatmu di halaman ini..." data-note-textarea>${esc(curText)}</textarea>
            <button type="button" class="nara-btn nara-btn-primary" data-action="view" data-val="play">Kembali ke kartu aktif</button>
            <p class="nara-eyebrow" style="margin-top:16px">Halaman dengan catatan</p>
            ${savedList}
        `;
    };

    const renderPractice = () => {
        const items = [
            { q: 'Q18', page: 31, targets: [33, 38, 30] },
            { q: 'Q15', page: 33, targets: [40, 38, 37] },
        ];
        const cards = items.map((it) => `
            <div class="nara-card">
                <strong>${it.q}* · Hlm. ${it.page}</strong>
                <div class="nara-opts" style="margin-top:8px">
                    ${['A', 'B', 'C'].map((l, idx) => `<button type="button" class="nara-opt" data-action="practice-pick" data-quiz="${it.q}" data-val="${it.targets[idx]}">${l}</button>`).join('')}
                </div>
            </div>
        `).join('');
        return `
            <p class="nara-eyebrow">Latihan opsional · Tanpa skor · Hlm. 30</p>
            <h2 class="nara-h1">Latihan tambahan</h2>
            <p class="nara-muted">Tidak dicatat pada jawaban wajib, tanpa tanda ? dan tanpa skor.</p>
            ${cards}
            ${practiceDest ? `<div class="nara-hint">Buka <strong>hlm. ${practiceDest}</strong>. Setelah selesai, lanjutkan lewat hlm. 32.</div>` : ''}
            <button type="button" class="nara-btn nara-btn-primary" data-action="view" data-val="play">Kembali ke langkah 10</button>
        `;
    };

    let lastScreenKey = '';

    const render = (animate = true) => {
        const views = {
            home: renderHome,
            play: renderPlay,
            proof: renderProof,
            trail: renderTrail,
            notes: renderNotes,
            practice: renderPractice,
        };
        const screenKey = `${view}:${state.phase}:${state.step}:${state.dest}:${view === 'notes' ? notePage : ''}`;
        const screenChanged = screenKey !== lastScreenKey;
        const shouldAnimate = animate && screenChanged;
        lastScreenKey = screenKey;

        bodyEl.innerHTML = `<div class="nara-view${shouldAnimate ? ' is-entering' : ''}">${(views[view] || renderPlay)()}</div>`;
        if (screenChanged) {
            bodyEl.scrollTop = 0;
        }

        const showNav = view !== 'home';
        navEl.hidden = !showNav;
        if (showNav) {
            const tabs = [
                ['play', 'Kartu'],
                ['trail', 'Jejak'],
                ['proof', 'Bukti'],
                ['notes', 'Catatan'],
            ];
            navEl.innerHTML = tabs.map(([id, label]) =>
                `<button type="button" class="${view === id ? 'is-active' : ''}" data-action="view" data-val="${id}">${label}</button>`
            ).join('');
        }

        // Sync mobile bottom dock highlight on assignment page
        document.querySelectorAll('[data-dock-tab]').forEach((btn) => {
            btn.classList.toggle('is-active', btn.dataset.dockTab === view);
        });
        renderStatus();
    };

    const lockChoice = () => {
        if (!pick) return;
        const idx = LETTERS.indexOf(pick);
        if (state.phase === 'decision') {
            state.decisions.push([state.dest, pick]);
            const nextPage = END_MAP[state.dest]?.[idx] || 43;
            state.dest = nextPage;
            if (END_MAP[nextPage]) {
                state.phase = 'decision';
            } else {
                state.story_ending_page = nextPage;
                state.phase = 'end';
            }
            pick = '';
            save(true);
            render();
            return;
        }

        const q = getPath()[state.step];
        const k = BANK[q];
        if (!q || !k) return;
        const nowIso = new Date().toISOString();
        const existing = state.answers[q];
        if (existing?.first) {
            if (!existing.second) {
                existing.second = pick;
                existing.second_at = nowIso;
                existing.retry_pending = false;
            }
        } else {
            state.answers[q] = {
                first: pick,
                first_at: nowIso,
                second: null,
                second_at: null,
                retry_pending: pick !== k[2],
            };
        }
        state.dest = k[idx + 3];
        state.phase = 'route';
        pick = '';
        save(true);
        render();
    };

    const advanceStep = () => {
        state.step = Math.min(10, state.step + 1);
        if (state.step === 3 && !state.series) {
            state.phase = 'series';
        } else if (state.step === 3 && lockedSeries) {
            state.phase = 'series';
        } else if (state.step >= 10) {
            state.phase = 'gate';
        } else {
            state.phase = 'read';
        }
        pick = '';
        save(true);
        render();
    };

    root.addEventListener('click', (event) => {
        const btn = event.target.closest('[data-action]');
        if (!btn) return;
        const action = btn.dataset.action;
        const val = btn.dataset.val || '';

        if (action === 'view') {
            view = val;
            pick = '';
            feedbackMsg = '';
            if (val === 'notes') notePage = currentBookPage || activeBookPage();
            render();
        } else if (action === 'pick') {
            pick = val;
            // In-place highlight update (no full view re-render or jump)
            root.querySelectorAll('.nara-opt[data-action="pick"]').forEach((el) => {
                el.classList.toggle('is-on', el.dataset.val === pick);
            });
            const lockBtn = root.querySelector('[data-action="lock"]');
            if (lockBtn) lockBtn.disabled = !pick;
        } else if (action === 'lock') {
            lockChoice();
        } else if (action === 'phase') {
            state.phase = val;
            pick = '';
            feedbackMsg = '';
            save(true);
            render();
        } else if (action === 'next') {
            advanceStep();
        } else if (action === 'series') {
            state.series = lockedSeries || val;
            state.phase = 'read';
            save(true);
            render();
        } else if (action === 'verify-code') {
            const input = root.querySelector('#nara-found-page');
            const v = Number(input?.value || 0);
            const expectedDest = state.series === 'B' ? 50 : 49;
            const expectedCode = expectedDest === 49 ? '72863' : '72469';
            const entered = state.codes.join('');
            if ([43, 52].includes(v)) {
                state.dest = v;
                state.story_ending_page = v;
                state.phase = 'end';
                feedbackMsg = '';
                save(true);
            } else if (v === expectedDest && entered === expectedCode) {
                state.dest = expectedDest;
                state.phase = 'decision';
                feedbackMsg = '';
                save(true);
            } else {
                feedbackMsg = 'Periksa lagi lima bukti dan kolom seri di hlm. 51.'
                    + (state.series === 'A' && entered === '72869' ? ' Tinjau hlm. 26.' : '')
                    + (state.series === 'B' && entered === '72463' ? ' Tinjau hlm. 28.' : '');
            }
            render();
        } else if (action === 'note-page') {
            notePage = Math.max(1, Math.min(63, Number(val) || 1));
            render();
        } else if (action === 'practice-pick') {
            practiceDest = Number(val) || 0;
            const qid = btn.dataset.quiz;
            if (qid && !state.optional_done.includes(qid)) {
                state.optional_done.push(qid);
                save(false);
            }
            render();
        } else if (action === 'ask-reset') {
            resetDialog?.showModal?.();
        }
    });

    root.addEventListener('input', (event) => {
        const codeInput = event.target.closest('[data-evidence-code]');
        if (codeInput) {
            const idx = Number(codeInput.dataset.evidenceCode);
            const clean = codeInput.value.replace(/[^0-9]/g, '').slice(0, 1);
            codeInput.value = clean;
            state.codes[idx] = clean;
            const digitsEl = root.querySelector('[data-nara-digits]');
            if (digitsEl) digitsEl.textContent = state.codes.map((c) => c || '–').join('');
            save(false);
            return;
        }
        const findInput = event.target.closest('[data-evidence-finding]');
        if (findInput) {
            const idx = Number(findInput.dataset.evidenceFinding);
            state.findings[idx] = findInput.value.slice(0, 140);
            save(false);
            return;
        }
        const noteArea = event.target.closest('[data-note-textarea]');
        if (noteArea) {
            state.memo[String(notePage)] = {
                text: noteArea.value.slice(0, 1500),
                updated_at: new Date().toISOString(),
            };
            save(false);
        }
    });

    root.addEventListener('change', (event) => {
        const pgInput = event.target.closest('[data-note-page-input]');
        if (pgInput) {
            notePage = Math.max(1, Math.min(63, Math.trunc(Number(pgInput.value) || 1)));
            render();
        }
    });

    resetDialog?.querySelector('[data-nara-confirm-reset]')?.addEventListener('click', () => {
        state = freshRun();
        view = 'play';
        pick = '';
        practiceDest = 0;
        feedbackMsg = '';
        resetDialog.close();
        save(true);
        render();
    });

    // Mobile drawer controls for assignment split workspace
    const setDrawer = (open) => {
        if (!drawer) return;
        drawer.classList.toggle('is-open', open);
        document.body.classList.toggle('has-companion-drawer', open);
    };
    document.querySelector('[data-mobile-companion-open]')?.addEventListener('click', () => setDrawer(true));
    document.querySelector('[data-mobile-companion-close]')?.addEventListener('click', () => setDrawer(false));
    document.querySelectorAll('[data-dock-tab]').forEach((btn) => {
        btn.addEventListener('click', () => {
            view = btn.dataset.dockTab;
            if (view === 'notes') notePage = currentBookPage || activeBookPage();
            render();
            setDrawer(true);
        });
    });

    // Async in-place book page switcher on assignment workspace (no full page refresh, companion stays untouched!)
    const bookCol = document.querySelector('[data-async-attempt-book]');
    if (bookCol && mode === 'assignment') {
        let bookCtrl = null;
        const loadAttemptBookPage = async (url, pushHistory = true) => {
            if (bookCtrl) bookCtrl.abort();
            bookCtrl = new AbortController();
            bookCol.classList.add('is-loading');
            try {
                const res = await fetch(url, {
                    signal: bookCtrl.signal,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const html = await res.text();
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const nextCol = doc.querySelector('[data-async-attempt-book]');
                if (!nextCol) {
                    window.location.assign(url);
                    return;
                }
                bookCol.innerHTML = nextCol.innerHTML;
                const nextSubtitle = doc.querySelector('[data-attempt-page-label]');
                const curSubtitle = document.querySelector('[data-attempt-page-label]');
                if (nextSubtitle && curSubtitle) curSubtitle.textContent = nextSubtitle.textContent;
                if (pushHistory && res.url) {
                    window.history.pushState({ asyncAttemptBook: true }, '', res.url);
                }
                // Close mobile drawer smoothly so student immediately sees the opened page
                setDrawer(false);
            } catch (err) {
                if (err?.name === 'AbortError') return;
                window.location.assign(url);
            } finally {
                bookCol.classList.remove('is-loading');
            }
        };

        document.addEventListener('click', (event) => {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            const link = event.target.closest('[data-async-attempt-link], [data-async-attempt-book] a.book-spot');
            if (!link || !link.href) return;
            const target = new URL(link.href, window.location.href);
            if (target.origin !== window.location.origin) return;
            event.preventDefault();
            loadAttemptBookPage(target.href, true);
        });

        window.addEventListener('popstate', () => {
            if (document.querySelector('[data-async-attempt-book]')) {
                loadAttemptBookPage(window.location.href, false);
            }
        });
    }

    const retryPending = () => {
        if (state.pending && !syncInFlight) syncToServer();
    };
    window.addEventListener('online', retryPending);
    window.addEventListener('focus', retryPending);
    render(false);
    retryPending();
})();
