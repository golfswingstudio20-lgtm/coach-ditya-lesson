{{--
    AI Coach (Claude / Gemini) di halaman hasil analisis swing.
    Param: $analysis, $url (endpoint POST), $admin (bool) - admin boleh "Buat ulang" & melihat info setup.
    Kalau analisis Claude belum ada, bagian ini memintanya otomatis lewat fetch (halaman tidak menunggu).
--}}
@php
    $admin   = $admin ?? false;
    $coach   = $analysis->ai_coach;
    $enabled = \App\Support\ClaudeSwingCoach::enabled();
    $label   = \App\Support\ClaudeSwingCoach::providerLabel($coach['provider'] ?? ($coach ? 'claude' : null));
@endphp

@if ($coach || $enabled || $admin)
<section class="aic {{ $admin ? 'section-card' : 'sw-card cdl-ink-card' }}" data-aic data-url="{{ $url }}" data-csrf="{{ csrf_token() }}" data-auto="{{ ! $coach && $enabled ? '1' : '0' }}">
    <div class="aic-head">
        <h2>🤖 Analisis AI Coach <small>({{ $label }})</small></h2>
        @if ($admin && $enabled)
            <button type="button" class="aic-refresh" data-aic-refresh>{{ $coach ? 'Buat ulang' : 'Buat analisis' }}</button>
        @endif
    </div>

    <div data-aic-body>
        @if ($coach)
            <p class="aic-summary">{{ $coach['summary'] ?? '' }}</p>

            @if (! empty($coach['strengths']))
                <h3>Yang sudah bagus</h3>
                <ul class="aic-good">
                    @foreach ($coach['strengths'] as $s)<li>{{ $s }}</li>@endforeach
                </ul>
            @endif

            @if (! empty($coach['fixes']))
                <h3>Yang perlu diperbaiki</h3>
                @foreach ($coach['fixes'] as $i => $f)
                    <div class="aic-fix">
                        <strong>{{ $i + 1 }}. {{ $f['issue'] }}</strong>
                        @if (! empty($f['why']))<p>{{ $f['why'] }}</p>@endif
                        @if (! empty($f['drill']))<p class="aic-drill"><b>Latihan:</b> {{ $f['drill'] }}</p>@endif
                    </div>
                @endforeach
            @endif

            @if (! empty($coach['focus']))
                <p class="aic-focus"><b>Fokus minggu ini:</b> {{ $coach['focus'] }}</p>
            @endif
        @elseif ($enabled)
            <p class="aic-wait">AI Coach sedang melihat gambar swing kamu… (sekitar 10–20 detik)</p>
        @else
            <p class="aic-wait">AI Coach belum aktif. Isi <code>GEMINI_API_KEY</code> (gratis, dari Google AI Studio) atau <code>ANTHROPIC_API_KEY</code> di Environment Variables Vercel, lalu redeploy.</p>
        @endif
    </div>

    @if (! empty($coach['scored']))
        <p class="aic-note"><b>Skor & penilaian di halaman ini dinilai oleh AI {{ $label }}</b> dari gambar tiap tahapan swing.</p>
    @endif
    <p class="aic-note">Analisis AI dari gambar 2D, bisa keliru. Tetap konsultasikan dengan Coach Ditya.</p>
</section>

<style>
    .aic { display: grid; gap: 8px; }
    .aic-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; }
    .aic-head h2 small { font-size: 12px; font-weight: 500; }
    .aic h3 { font-size: 14px; margin: 6px 0 2px; }
    .aic-summary { font-size: 14px; line-height: 1.5; }
    .aic-good { margin: 0; padding-left: 18px; font-size: 13.5px; line-height: 1.5; }
    .aic-fix { padding: 10px 12px; border: 2px solid rgba(20, 20, 26, .2); border-radius: 14px; background: #EAF8EF; font-size: 13.5px; line-height: 1.45; }
    .aic-fix p { margin: 4px 0 0; }
    .aic-drill { background: #fff; border-radius: 10px; padding: 6px 8px; }
    .aic-focus { padding: 10px 12px; border: 2px solid #14141A; border-radius: 14px; background: #FFE9B8; font-size: 13.5px; }
    .aic-wait { font-size: 13.5px; }
    .aic-note { font-size: 11.5px; opacity: .75; }
    .aic-refresh { border: 2px solid #14141A; border-radius: 99px; background: #fff; padding: 5px 12px; font-weight: 600; cursor: pointer; }
    .aic-refresh[disabled] { opacity: .5; cursor: wait; }
</style>

<script>
(() => {
    const box = document.querySelector('[data-aic]');
    if (!box) return;
    const body = box.querySelector('[data-aic-body]');
    const btn = box.querySelector('[data-aic-refresh]');
    const csrf = box.dataset.csrf || document.querySelector('meta[name="csrf-token"]')?.content || '';

    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };

    function render(c) {
        body.replaceChildren();
        body.append(el('p', 'aic-summary', c.summary || ''));
        if (c.strengths && c.strengths.length) {
            body.append(el('h3', null, 'Yang sudah bagus'));
            const ul = el('ul', 'aic-good');
            c.strengths.forEach((s) => ul.append(el('li', null, s)));
            body.append(ul);
        }
        if (c.fixes && c.fixes.length) {
            body.append(el('h3', null, 'Yang perlu diperbaiki'));
            c.fixes.forEach((f, i) => {
                const d = el('div', 'aic-fix');
                d.append(el('strong', null, (i + 1) + '. ' + f.issue));
                if (f.why) d.append(el('p', null, f.why));
                if (f.drill) { const p = el('p', 'aic-drill'); p.append(el('b', null, 'Latihan: '), document.createTextNode(f.drill)); d.append(p); }
                body.append(d);
            });
        }
        if (c.focus) { const p = el('p', 'aic-focus'); p.append(el('b', null, 'Fokus minggu ini: '), document.createTextNode(c.focus)); body.append(p); }
    }

    async function run(refresh) {
        body.replaceChildren(el('p', 'aic-wait', 'AI Coach sedang melihat gambar swing kamu… (sekitar 10–20 detik)'));
        if (btn) btn.disabled = true;
        try {
            const res = await fetch(box.dataset.url + (refresh ? '?refresh=1' : ''), {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                credentials: 'same-origin',
            });
            const json = await res.json().catch(() => ({}));
            if (json.ok && json.coach) render(json.coach);
            else body.replaceChildren(el('p', 'aic-wait', json.message || 'AI Coach gagal membuat analisis. Muat ulang halaman untuk mencoba lagi.'));
        } catch (e) {
            body.replaceChildren(el('p', 'aic-wait', 'Koneksi terputus. Muat ulang halaman untuk mencoba lagi.'));
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = 'Buat ulang'; }
        }
    }

    if (btn) btn.addEventListener('click', () => run(true));
    if (box.dataset.auto === '1') run(false);
})();
</script>
@endif
