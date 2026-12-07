<?php

namespace App\Support;

use App\Models\SwingAnalysis;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * AI Coach: AI vision membaca gambar tiap tahapan swing + angka dari MediaPipe,
 * lalu menulis analisis seperti coach golf (bahasa Indonesia).
 *
 * Penyedia AI (otomatis dari API key yang diisi, atau paksa dengan AI_COACH_PROVIDER=claude|gemini):
 * - Claude (Anthropic API): ANTHROPIC_API_KEY, berbayar per pemakaian.
 * - Google Gemini: GEMINI_API_KEY dari Google AI Studio, ada free tier.
 *
 * - Tanpa kunci apa pun, enabled() = false dan halaman hasil tetap normal.
 * - Hasil disimpan di kolom ai_coach, jadi Claude hanya dipanggil sekali per analisis.
 * - Gagal memanggil Claude tidak merusak hasil analisis yang sudah ada.
 */
class ClaudeSwingCoach
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';

    private const API_VERSION = '2023-06-01';

    private const GEMINI_URL = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    public static function enabled(): bool
    {
        return self::provider() !== null;
    }

    /** 'claude', 'gemini', atau null kalau belum ada API key. */
    public static function provider(): ?string
    {
        $claude = trim((string) config('services.anthropic.key')) !== '';
        $gemini = trim((string) config('services.gemini.key')) !== '';
        $forced = strtolower(trim((string) config('services.ai_coach.provider')));

        if ($forced === 'gemini' && $gemini) {
            return 'gemini';
        }
        if ($forced === 'claude' && $claude) {
            return 'claude';
        }

        return $claude ? 'claude' : ($gemini ? 'gemini' : null);
    }

    /** Nama yang tampil di halaman hasil. */
    public static function providerLabel(?string $provider = null): string
    {
        return match ($provider ?? self::provider()) {
            'gemini' => 'Gemini',
            'claude' => 'Claude',
            default => 'AI',
        };
    }

    /**
     * Ambil analisis Claude untuk satu hasil swing. Kalau sudah pernah dibuat, pakai yang tersimpan.
     *
     * @return array{ok: bool, coach?: array, message?: string}
     */
    public static function analyse(SwingAnalysis $analysis, bool $refresh = false): array
    {
        if (! $refresh && ! empty($analysis->ai_coach)) {
            return ['ok' => true, 'coach' => $analysis->ai_coach];
        }

        $provider = self::provider();

        if (! $provider) {
            return ['ok' => false, 'message' => 'AI Coach belum aktif (API key AI belum diisi).'];
        }

        $images = self::images($analysis);
        $prompt = self::prompt($analysis, count($images));

        $result = $provider === 'gemini'
            ? self::callGemini($images, $prompt)
            : self::callClaude($images, $prompt);

        if (! $result['ok']) {
            return $result;
        }

        $coach = self::parse($result['text']);

        if (! $coach) {
            Log::warning('AI Coach: jawaban ' . $provider . ' tidak bisa dibaca: ' . mb_substr($result['text'], 0, 500));

            return ['ok' => false, 'message' => 'Jawaban AI Coach tidak terbaca. Coba lagi.'];
        }

        $coach['provider'] = $provider;
        $coach['model'] = $result['model'];
        $analysis->forceFill(['ai_coach' => $coach, 'ai_coach_at' => now()])->save();

        return ['ok' => true, 'coach' => $coach];
    }

    /**
     * Cari posisi bola golf (atau kepala stick yang menutupi bola) pada gambar posisi setup.
     * Dipakai Studio Video supaya garis plane & alignment berangkat dari bola yang benar.
     *
     * @return array{ok: bool, x?: float, y?: float, what?: string, message?: string}  x,y = 0..1 dari kiri-atas
     */
    public static function locateBall(string $dataUrl): array
    {
        $provider = self::provider();

        if (! $provider) {
            return ['ok' => false, 'message' => 'AI belum aktif.'];
        }

        if (! preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
            return ['ok' => false, 'message' => 'Gambar tidak valid.'];
        }

        $image = ['label' => '', 'mime' => 'image/' . $m[1], 'data' => $m[2]];
        $system = <<<'TXT'
Kamu mendeteksi objek pada foto golf. Cari BOLA GOLF yang siap dipukul (di tanah atau di atas tee)
pada posisi address/setup. Kalau bola tertutup kepala stick, pakai titik tengah bawah kepala stick
(tempat bola berada). Jangan memilih sepatu, sarung tangan, tee marker, atau benda putih lain.
Balas HANYA JSON: {"found": true|false, "what": "ball"|"clubhead", "box_2d": [ymin, xmin, ymax, xmax]}
dengan koordinat dinormalisasi 0-1000 terhadap ukuran gambar.
TXT;
        $prompt = 'Di mana bola golf yang akan dipukul pada gambar ini? Beri box_2d bola (atau kepala stick yang menutupinya).';

        $result = $provider === 'gemini'
            ? self::callGemini([$image], $prompt, $system, 1024)
            : self::callClaude([$image], $prompt, $system, 300);

        if (! $result['ok']) {
            return $result;
        }

        $start = strpos($result['text'], '{');
        $end = strrpos($result['text'], '}');
        $data = $start !== false && $end > $start ? json_decode(substr($result['text'], $start, $end - $start + 1), true) : null;
        $box = is_array($data) ? ($data['box_2d'] ?? null) : null;

        if (! is_array($data) || empty($data['found']) || ! is_array($box) || count($box) !== 4) {
            return ['ok' => false, 'message' => 'AI tidak menemukan bola di gambar.'];
        }

        [$y1, $x1, $y2, $x2] = array_map('floatval', array_values($box));
        $x = max(0, min(1, (($x1 + $x2) / 2) / 1000));
        $y = max(0, min(1, (($y1 + $y2) / 2) / 1000));

        return ['ok' => true, 'x' => round($x, 4), 'y' => round($y, 4), 'what' => (string) ($data['what'] ?? 'ball')];
    }

    /** @return array{ok: bool, text?: string, model?: string, message?: string} */
    private static function callClaude(array $images, string $prompt, ?string $system = null, int $maxTokens = 1500): array
    {
        $content = [];
        foreach ($images as $img) {
            if ($img['label'] !== '') {
                $content[] = ['type' => 'text', 'text' => 'Tahapan: ' . $img['label']];
            }
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $img['mime'], 'data' => $img['data']]];
        }
        $content[] = ['type' => 'text', 'text' => $prompt];

        try {
            $res = Http::withHeaders([
                'x-api-key' => (string) config('services.anthropic.key'),
                'anthropic-version' => self::API_VERSION,
            ])
                ->acceptJson()
                ->timeout(self::timeout())
                ->post(self::API_URL, [
                    'model' => (string) config('services.anthropic.model'),
                    'max_tokens' => $maxTokens,
                    'system' => $system ?? self::system(),
                    'messages' => [['role' => 'user', 'content' => $content]],
                ]);
        } catch (Throwable $e) {
            Log::warning('AI Coach: gagal menghubungi Claude: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'AI Coach sedang tidak bisa dihubungi. Coba lagi sebentar lagi.'];
        }

        if (! $res->successful()) {
            Log::warning('AI Coach: Claude membalas ' . $res->status() . ': ' . mb_substr($res->body(), 0, 500));

            return ['ok' => false, 'message' => match (true) {
                $res->status() === 401 => 'API key Claude tidak valid. Periksa ANTHROPIC_API_KEY di Vercel.',
                $res->status() === 429 => 'AI Coach sedang sibuk (batas pemakaian). Coba lagi sebentar lagi.',
                str_contains($res->body(), 'credit') => 'Saldo API Claude habis. Isi ulang di console.anthropic.com.',
                default => 'AI Coach gagal membuat analisis (kode ' . $res->status() . ').',
            }];
        }

        return [
            'ok' => true,
            'text' => collect($res->json('content', []))->where('type', 'text')->pluck('text')->implode("\n"),
            'model' => (string) ($res->json('model') ?: config('services.anthropic.model')),
        ];
    }

    /** @return array{ok: bool, text?: string, model?: string, message?: string} */
    private static function callGemini(array $images, string $prompt, ?string $system = null, int $maxTokens = 4096): array
    {
        $model = (string) config('services.gemini.model', 'gemini-flash-latest');

        $parts = [];
        foreach ($images as $img) {
            if ($img['label'] !== '') {
                $parts[] = ['text' => 'Tahapan: ' . $img['label']];
            }
            $parts[] = ['inline_data' => ['mime_type' => $img['mime'], 'data' => $img['data']]];
        }
        $parts[] = ['text' => $prompt];

        try {
            $res = Http::withHeaders(['x-goog-api-key' => (string) config('services.gemini.key')])
                ->acceptJson()
                ->timeout(self::timeout())
                ->post(sprintf(self::GEMINI_URL, rawurlencode($model)), [
                    'system_instruction' => ['parts' => [['text' => $system ?? self::system()]]],
                    'contents' => [['role' => 'user', 'parts' => $parts]],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'maxOutputTokens' => $maxTokens,
                        'temperature' => 0.4,
                    ],
                ]);
        } catch (Throwable $e) {
            Log::warning('AI Coach: gagal menghubungi Gemini: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'AI Coach sedang tidak bisa dihubungi. Coba lagi sebentar lagi.'];
        }

        if (! $res->successful()) {
            Log::warning('AI Coach: Gemini membalas ' . $res->status() . ': ' . mb_substr($res->body(), 0, 500));
            $body = $res->body();

            return ['ok' => false, 'message' => match (true) {
                str_contains($body, 'API_KEY_INVALID') || in_array($res->status(), [401, 403], true) => 'API key Gemini tidak valid. Periksa GEMINI_API_KEY di Vercel.',
                $res->status() === 429 => 'Kuota gratis Gemini sedang habis. Coba lagi beberapa menit lagi atau besok.',
                $res->status() === 404 => 'Model Gemini "' . $model . '" tidak ditemukan. Periksa GEMINI_MODEL di Vercel.',
                default => 'AI Coach gagal membuat analisis (kode ' . $res->status() . ').',
            }];
        }

        $text = collect($res->json('candidates.0.content.parts', []))
            ->reject(fn ($p) => ! empty($p['thought']))
            ->pluck('text')->filter()->implode("\n");

        if ($text === '') {
            Log::warning('AI Coach: Gemini tidak mengirim teks: ' . mb_substr($res->body(), 0, 500));

            return ['ok' => false, 'message' => 'AI Coach tidak memberi jawaban (mungkin diblokir filter keamanan). Coba lagi.'];
        }

        return ['ok' => true, 'text' => $text, 'model' => (string) ($res->json('modelVersion') ?: $model)];
    }

    private static function timeout(): int
    {
        return max(5, (int) config('services.ai_coach.timeout', 25));
    }

    private static function system(): string
    {
        return <<<'TXT'
Kamu adalah coach golf profesional yang menganalisis swing murid dari beberapa gambar tahapan swing
(diambil dari video 2D) dan data sudut hasil deteksi pose otomatis.

Aturan:
- Tulis dalam bahasa Indonesia yang santai tapi jelas, seperti coach berbicara ke murid.
- Nilai hanya yang benar-benar terlihat di gambar atau didukung data. Kalau gambar kurang jelas
  atau sudut kamera membatasi penilaian, katakan terus terang, jangan mengarang.
- Data sudut dari deteksi pose bisa meleset; gunakan sebagai petunjuk, bukan kebenaran mutlak.
- Fokus pada 2-3 perbaikan paling berdampak, masing-masing dengan drill latihan yang konkret.
- Jangan memberi saran medis. Kalau ada tanda posisi berisiko cedera, sarankan konsultasi langsung dengan coach.

Balas HANYA dengan JSON valid (tanpa teks lain, tanpa ```), dengan bentuk:
{
  "summary": "2-3 kalimat ringkasan kualitas swing",
  "strengths": ["hal yang sudah bagus", "..."],
  "fixes": [
    {"issue": "masalah utama", "why": "kenapa ini berpengaruh ke pukulan", "drill": "latihan konkret"}
  ],
  "focus": "satu hal yang paling penting dilatih minggu ini"
}
TXT;
    }

    private static function prompt(SwingAnalysis $analysis, int $imageCount): string
    {
        $phases = collect($analysis->phases ?? [])->map(fn ($p) => '- ' . ($p['name'] ?? '') . ': skor ' . (int) $p['score'] . (! empty($p['note']) ? ' (' . $p['note'] . ')' : ''))->implode("\n");
        $metrics = collect($analysis->metrics ?? [])->map(function ($m) {
            $value = isset($m['value']) && $m['value'] !== null ? ' = ' . $m['value'] . ($m['unit'] ?? '') : '';

            return '- ' . $m['label'] . $value . ', skor ' . (int) $m['score'] . (! empty($m['note']) ? ' (' . $m['note'] . ')' : '');
        })->implode("\n");

        return implode("\n", array_filter([
            'Analisis swing golf murid ini.',
            'Sudut kamera: ' . $analysis->view_label . '.',
            'Tangan: ' . (SwingAnalysis::HANDS[$analysis->handedness] ?? $analysis->handedness) . '.',
            'Skor keseluruhan dari deteksi pose: ' . (int) $analysis->score . '/100.',
            $imageCount > 0
                ? 'Gambar di atas berurutan sesuai tahapan swing (judul tiap gambar disebut sebelum gambarnya).'
                : 'Tidak ada gambar tahapan yang tersedia, nilai hanya dari data angka dan sebutkan keterbatasannya.',
            $phases ? "Tahapan swing:\n" . $phases : null,
            $metrics ? "Data penilaian otomatis:\n" . $metrics : null,
            $analysis->insight ? 'Insight otomatis: ' . $analysis->insight : null,
        ]));
    }

    /** Gambar tiap tahapan: [{label, mime, data(base64)}]. */
    private static function images(SwingAnalysis $analysis): array
    {
        $images = [];

        foreach ($analysis->phases ?? [] as $phase) {
            $path = $phase['image'] ?? null;
            $bytes = $path ? self::read($path) : null;

            if (! $bytes) {
                continue;
            }

            $info = @getimagesizefromstring($bytes);
            $mime = $info['mime'] ?? null;

            if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                continue;
            }

            $images[] = ['label' => (string) ($phase['name'] ?? $phase['key'] ?? ''), 'mime' => $mime, 'data' => base64_encode($bytes)];
        }

        return $images;
    }

    private static function read(string $path): ?string
    {
        try {
            $bytes = Storage::disk('public')->get($path);
            if (is_string($bytes) && $bytes !== '') {
                return $bytes;
            }
        } catch (Throwable $e) {
            // lanjut coba lewat URL publik
        }

        $url = SwingAnalysis::imageUrl($path);
        if (! $url) {
            return null;
        }

        try {
            $res = Http::timeout(8)->get($url);

            return $res->successful() ? $res->body() : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Ambil JSON dari jawaban Claude dan rapikan isinya. */
    public static function parse(string $text): ?array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $data = json_decode(substr($text, $start, $end - $start + 1), true);

        if (! is_array($data) || empty($data['summary'])) {
            return null;
        }

        return self::sanitizeCoach($data);
    }

    /** Rapikan isi analisis coach (summary, strengths, fixes, focus) dari AI. */
    public static function sanitizeCoach(array $data): ?array
    {
        if (empty($data['summary'])) {
            return null;
        }

        $str = fn ($v, $max) => mb_substr(trim((string) $v), 0, $max);

        return [
            'summary' => $str($data['summary'], 800),
            'strengths' => array_values(array_filter(array_map(fn ($s) => is_scalar($s) ? $str($s, 240) : '', array_slice((array) ($data['strengths'] ?? []), 0, 5)))),
            'fixes' => array_values(array_filter(array_map(fn ($f) => is_array($f) && ! empty($f['issue']) ? [
                'issue' => $str($f['issue'], 160),
                'why' => $str($f['why'] ?? '', 400),
                'drill' => $str($f['drill'] ?? '', 400),
            ] : null, array_slice((array) ($data['fixes'] ?? []), 0, 4)))),
            'focus' => $str($data['focus'] ?? '', 300),
            'provider' => in_array($data['provider'] ?? null, ['gemini', 'claude'], true) ? $data['provider'] : null,
            'model' => isset($data['model']) ? $str($data['model'], 80) : null,
            'scored' => ! empty($data['scored']),
        ];
    }

    /**
     * Penilaian swing LENGKAP oleh AI (dipanggil browser sebelum hasil disimpan):
     * skor, nilai tiap aspek, catatan tiap tahapan, insight, saran latihan, dan analisis coach.
     * Angka sudut dari MediaPipe ikut dikirim sebagai data pendukung.
     *
     * @param  array  $input  {camera_view, handedness, score, metrics[], phases[{key,name,image}]}
     * @return array{ok: bool, result?: array, message?: string}
     */
    public static function scoreSwing(array $input): array
    {
        $provider = self::provider();

        if (! $provider) {
            return ['ok' => false, 'message' => 'AI belum aktif.'];
        }

        $images = [];
        foreach ($input['phases'] ?? [] as $ph) {
            if (! empty($ph['image']) && preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $ph['image'], $m)) {
                $images[] = ['label' => (string) ($ph['name'] ?? $ph['key']), 'mime' => 'image/' . $m[1], 'data' => $m[2]];
            }
        }

        $metricKeys = ['posture', 'rotation', 'arm', 'head', 'tempo', 'balance'];
        $phaseKeys = SwingAnalysisStore::PHASE_KEYS;

        $metricLines = collect($input['metrics'] ?? [])->map(function ($m) {
            $value = isset($m['value']) && $m['value'] !== null ? ' = ' . $m['value'] . ($m['unit'] ?? '') : '';

            return '- ' . ($m['key'] ?? '') . ' (' . ($m['label'] ?? '') . ')' . $value;
        })->implode("\n");

        $system = self::system() . <<<'TXT'


TUGAS TAMBAHAN: kamu juga yang MEMBERI NILAI swing ini (bukan sekadar mengomentari).
Nilai 0-100 untuk tiap aspek, berdasarkan gambar tahapan; angka sudut hanya data pendukung (bisa meleset).
Skala: 85-100 sangat baik, 70-84 baik, 55-69 cukup, di bawah 55 perlu banyak perbaikan.
Kalau sebuah aspek tidak bisa dinilai dari sudut kamera ini, beri nilai wajar (sekitar 70) dan sebutkan di catatannya.

Balas HANYA JSON valid dengan bentuk:
{
  "score": 0-100,
  "metrics": [{"key": "posture|rotation|arm|head|tempo|balance", "score": 0-100, "note": "maks 1 kalimat"}],
  "phases": [{"key": "setup|backswing|top|impact|finish", "score": 0-100, "note": "maks 1 kalimat"}],
  "insight": "1-2 kalimat: hal terpenting yang perlu diperbaiki",
  "tips": [{"title": "nama latihan singkat", "text": "cara latihan, maks 2 kalimat"}],
  "coach": {"summary": "...", "strengths": ["..."], "fixes": [{"issue": "...", "why": "...", "drill": "..."}], "focus": "..."}
}
TXT;

        $prompt = implode("\n", array_filter([
            'Nilai swing golf ini.',
            'Sudut kamera: ' . (SwingAnalysis::VIEWS[$input['camera_view'] ?? ''] ?? ($input['camera_view'] ?? '-')) . '.',
            'Tangan: ' . (SwingAnalysis::HANDS[$input['handedness'] ?? ''] ?? ($input['handedness'] ?? '-')) . '.',
            count($images) ? 'Gambar di atas berurutan sesuai tahapan swing.' : 'Tidak ada gambar; nilai dari data saja dan sebutkan keterbatasannya.',
            $metricLines ? "Data sudut dari deteksi pose (pendukung):\n" . $metricLines : null,
            'Isi metrics untuk keenam key: ' . implode(', ', $metricKeys) . '. Isi phases untuk kelima key: ' . implode(', ', $phaseKeys) . '.',
        ]));

        $result = $provider === 'gemini'
            ? self::callGemini($images, $prompt, $system, 6000)
            : self::callClaude($images, $prompt, $system, 2500);

        if (! $result['ok']) {
            return $result;
        }

        $start = strpos($result['text'], '{');
        $end = strrpos($result['text'], '}');
        $data = $start !== false && $end > $start ? json_decode(substr($result['text'], $start, $end - $start + 1), true) : null;

        if (! is_array($data) || ! isset($data['score'])) {
            Log::warning('AI Coach: penilaian tidak terbaca: ' . mb_substr($result['text'], 0, 500));

            return ['ok' => false, 'message' => 'Penilaian AI tidak terbaca.'];
        }

        $str = fn ($v, $max) => mb_substr(trim((string) $v), 0, $max);
        $num = fn ($v) => (int) max(0, min(100, round((float) $v)));
        $byKey = function ($list, array $keys) use ($str, $num) {
            $out = [];
            foreach ((array) $list as $row) {
                if (is_array($row) && in_array($row['key'] ?? null, $keys, true) && isset($row['score'])) {
                    $out[$row['key']] = ['score' => $num($row['score']), 'note' => $str($row['note'] ?? '', 200)];
                }
            }

            return $out;
        };

        $coach = is_array($data['coach'] ?? null)
            ? self::sanitizeCoach($data['coach'] + ['provider' => $provider, 'model' => $result['model'], 'scored' => true])
            : null;

        return ['ok' => true, 'result' => [
            'provider' => $provider,
            'score' => $num($data['score']),
            'metrics' => $byKey($data['metrics'] ?? [], $metricKeys),
            'phases' => $byKey($data['phases'] ?? [], $phaseKeys),
            'insight' => $str($data['insight'] ?? '', 590),
            'tips' => array_values(array_filter(array_map(fn ($t) => is_array($t) && ! empty($t['title']) && ! empty($t['text'])
                ? ['title' => $str($t['title'], 60), 'text' => $str($t['text'], 220)] : null, array_slice((array) ($data['tips'] ?? []), 0, 4)))),
            'coach' => $coach,
        ]];
    }
}
