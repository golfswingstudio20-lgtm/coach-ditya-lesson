<?php

namespace App\Http\Controllers;

use App\Models\SwingAnalysis;
use App\Support\ClaudeSwingCoach;
use App\Support\SwingAnalysisStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Golf Analyzer (AI Swing Analysis).
 *
 * Analisis pose dijalankan di browser customer memakai MediaPipe Pose (public/js/swing-analyzer.js).
 * Server hanya menerima ringkasan hasil (skor, sudut, tahapan, saran) + gambar kecil tiap tahapan.
 * Video asli tidak pernah di-upload, sehingga hemat kuota dan menjaga privasi customer.
 */
class SwingAnalysisController extends Controller
{
    public function index(Request $request): View
    {
        $mine = SwingAnalysis::where('user_id', $request->user()->id);

        return view('swing.index', [
            'recent' => (clone $mine)->latest()->take(3)->get(),
            'total'  => (clone $mine)->count(),
            'best'   => (int) (clone $mine)->max('score'),
        ]);
    }

    public function create(): View
    {
        return view('swing.create', [
            'views' => SwingAnalysis::VIEWS,
            'hands' => SwingAnalysis::HANDS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data     = $request->validate(SwingAnalysisStore::rules());
        $analysis = SwingAnalysisStore::save($data, $request->user()->id);

        return response()->json([
            'ok'       => true,
            'id'       => $analysis->id,
            'redirect' => route('swing.show', $analysis),
            'capture_url' => route('swing.capture', $analysis),
            'ball_url' => ClaudeSwingCoach::enabled() ? route('swing.ball') : null,
        ]);
    }

    /** Simpan capture dari Studio Video milik customer sendiri. */
    public function capture(Request $request, SwingAnalysis $analysis): JsonResponse
    {
        abort_unless($request->user()->id === $analysis->user_id, 404);

        $request->validate(['image' => ['required', 'string', 'max:1000000']]);
        $saved = SwingAnalysisStore::addCapture($analysis, $request->input('image'));

        return $saved
            ? response()->json(['ok' => true] + $saved)
            : response()->json(['ok' => false, 'message' => 'Capture gagal disimpan (maksimal 12 gambar per analisis).'], 422);
    }

    /** AI Coach (Claude / Gemini): buat / ambil analisis AI untuk hasil swing milik customer sendiri. */
    public function aiCoach(Request $request, SwingAnalysis $analysis): JsonResponse
    {
        abort_unless($request->user()->id === $analysis->user_id, 404);

        $result = ClaudeSwingCoach::analyse($analysis);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    /** Penilaian swing oleh AI (Gemini/Claude) sebelum hasil disimpan. Gambar tidak disimpan di sini. */
    public function aiScore(Request $request): JsonResponse
    {
        $request->validate([
            'camera_view'    => ['required', 'string', 'max:20'],
            'handedness'     => ['required', 'string', 'max:10'],
            'metrics'        => ['nullable', 'array', 'max:12'],
            'phases'         => ['required', 'array', 'max:6'],
            'phases.*.key'   => ['required', 'string', 'max:20'],
            'phases.*.name'  => ['nullable', 'string', 'max:40'],
            'phases.*.image' => ['nullable', 'string', 'max:400000'],
        ]);
        $result = ClaudeSwingCoach::scoreSwing($request->only(['camera_view', 'handedness', 'metrics', 'phases']));

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    /** Studio Video: AI mencari posisi bola di frame setup (gambar dikirim dari browser, tidak disimpan). */
    public function locateBall(Request $request): JsonResponse
    {
        $request->validate(['image' => ['required', 'string', 'max:1500000']]);
        $result = ClaudeSwingCoach::locateBall($request->input('image'));

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    public function show(Request $request, SwingAnalysis $analysis): View
    {
        $this->authorizeView($request, $analysis);

        $previous = SwingAnalysis::where('user_id', $analysis->user_id)
            ->where('id', '<', $analysis->id)
            ->latest('id')
            ->first();

        return view('swing.show', compact('analysis', 'previous'));
    }

    public function history(Request $request): View
    {
        $items = SwingAnalysis::where('user_id', $request->user()->id)->latest()->paginate(12);

        $trend = SwingAnalysis::where('user_id', $request->user()->id)
            ->latest()->take(10)->get(['id', 'score', 'created_at'])->reverse()->values();

        return view('swing.history', compact('items', 'trend'));
    }

    private function authorizeView(Request $request, SwingAnalysis $analysis): void
    {
        $user = $request->user();

        abort_unless($user && ($user->id === $analysis->user_id || $user->role === 'admin'), 404);
    }
}
