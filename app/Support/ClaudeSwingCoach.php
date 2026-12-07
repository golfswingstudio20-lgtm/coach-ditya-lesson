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

    /** @return array{ok: bool, text?: string, model?: string, message?: string} */
    private static function callClaude(array $images, string $prompt): array
    {
        $content = [];
        foreach ($images as $img) {
            $content[] = ['type' => 'text', 'text' => 'Tahapan: ' . $img['label']];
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
                    'max_tokens' => 1500,
                    'system' => self::system(),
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
    private static function callGemini(array $images, string $prompt): array
    {
        $model = (string) config('services.gemini.model', 'gemini-flash-latest');

        $parts = [];
        foreach ($images as $img) {
            $parts[] = ['text' => 'Tahapan: ' . $img['label']];
            $parts[] = ['inline_data' => ['mime_type' => $img['mime'], 'data' => $img['data']]];
        }
        $parts[] = ['text' => $prompt];

        try {
            $res = Http::withHeaders(['x-goog-api-key' => (string) config('services.gemini.key')])
                ->acceptJson()
                ->timeout(self::timeout())
                ->post(sprintf(self::GEMINI_URL, rawurlencode($model)), [
                    'system_instruction' => ['parts' => [['text' => self::system()]]],
                    'contents' => [['role' => 'user', 'parts' => $parts]],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'maxOutputTokens' => 4096,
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

        $str = fn ($v, $max) => mb_substr(trim((string) $v), 0, $max);

        return [
            'summary' => $str($data['summary'], 800),
            'strengths' => array_values(array_filter(array_map(fn ($s) => $str($s, 240), array_slice((array) ($data['strengths'] ?? []), 0, 5)))),
            'fixes' => array_values(array_filter(array_map(fn ($f) => is_array($f) && ! empty($f['issue']) ? [
                'issue' => $str($f['issue'], 160),
                'why' => $str($f['why'] ?? '', 400),
                'drill' => $str($f['drill'] ?? '', 400),
            ] : null, array_slice((array) ($data['fixes'] ?? []), 0, 4)))),
            'focus' => $str($data['focus'] ?? '', 300),
        ];
    }
}
