<?php

namespace App\Http\Controllers;

use App\Models\SwingAnalysis;
use App\Models\User;
use App\Support\ClaudeSwingCoach;
use App\Support\SwingAnalysisStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Golf Analyzer di panel admin: coach melihat semua hasil AI Swing Analysis customer
 * dan menambahkan "Catatan Coach" yang tampil di halaman hasil milik customer.
 */
class AdminSwingAnalysisController extends Controller
{
    public function index(Request $request): View
    {
        $q     = trim((string) $request->query('q', ''));
        $grade = (string) $request->query('nilai', '');
        $note  = (string) $request->query('catatan', '');

        $query = SwingAnalysis::with('user:id,name,email')->latest();

        if ($q !== '') {
            $like = '%' . mb_strtolower($q) . '%';
            $query->whereHas('user', fn ($u) => $u->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like]));
        }

        if ($grade === 'baik') {
            $query->where('score', '>=', 80);
        } elseif ($grade === 'cukup') {
            $query->whereBetween('score', [65, 79]);
        } elseif ($grade === 'evaluasi') {
            $query->where('score', '<', 65);
        }

        if ($note === 'belum') {
            $query->where(fn ($w) => $w->whereNull('coach_note')->orWhere('coach_note', ''));
        } elseif ($note === 'sudah') {
            $query->whereNotNull('coach_note')->where('coach_note', '!=', '');
        }

        $all = SwingAnalysis::query();

        return view('admin.swing.index', [
            'items'  => $query->paginate(15)->withQueryString(),
            'q'      => $q,
            'grade'  => $grade,
            'note'   => $note,
            'stats'  => [
                'total'    => (clone $all)->count(),
                'avg'      => (int) round((float) (clone $all)->avg('score')),
                'players'  => (clone $all)->distinct()->count('user_id'),
                'no_note'  => (clone $all)->where(fn ($w) => $w->whereNull('coach_note')->orWhere('coach_note', ''))->count(),
            ],
        ]);
    }

    /** Coach membuat analisis swing baru (untuk customer tertentu atau untuk dirinya sendiri). */
    public function create(Request $request): View
    {
        return view('admin.swing.create', [
            'customers' => User::where('role', 'customer')->orderBy('name')->get(['id', 'name', 'email']),
            'selected'  => (int) $request->query('user', 0),
            'views'     => SwingAnalysis::VIEWS,
            'hands'     => SwingAnalysis::HANDS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', 'customer')],
        ]);

        $data     = $request->validate(SwingAnalysisStore::rules());
        $userId   = (int) ($request->input('user_id') ?: $request->user()->id);
        $analysis = SwingAnalysisStore::save($data, $userId);

        return response()->json([
            'ok'       => true,
            'id'       => $analysis->id,
            'redirect' => route('admin.swing.show', $analysis),
            'capture_url' => route('admin.swing.capture', $analysis),
            'ball_url' => ClaudeSwingCoach::enabled() ? route('admin.swing.ball') : null,
        ]);
    }

    /** Simpan capture dari Studio Video (frame + garis/sudut) ke hasil analisis. */
    public function capture(Request $request, SwingAnalysis $analysis): JsonResponse
    {
        $request->validate(['image' => ['required', 'string', 'max:1000000']]);
        $saved = SwingAnalysisStore::addCapture($analysis, $request->input('image'));

        return $saved
            ? response()->json(['ok' => true] + $saved)
            : response()->json(['ok' => false, 'message' => 'Capture gagal disimpan (maksimal 12 gambar per analisis).'], 422);
    }

    /** AI Coach (Claude / Gemini). Coach boleh membuat ulang analisis dengan refresh=1. */
    public function aiCoach(Request $request, SwingAnalysis $analysis): JsonResponse
    {
        $result = ClaudeSwingCoach::analyse($analysis, $request->boolean('refresh'));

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

    public function show(SwingAnalysis $analysis): View
    {
        $analysis->load('user:id,name,email');

        $history = SwingAnalysis::where('user_id', $analysis->user_id)
            ->latest()->take(8)->get(['id', 'score', 'created_at']);

        return view('admin.swing.show', compact('analysis', 'history'));
    }

    public function updateNote(Request $request, SwingAnalysis $analysis): RedirectResponse
    {
        $data = $request->validate([
            'coach_note' => ['nullable', 'string', 'max:1500'],
        ]);

        $analysis->update(['coach_note' => trim((string) ($data['coach_note'] ?? '')) ?: null]);

        return back()->with('success', 'Catatan coach disimpan. Customer bisa melihatnya di halaman hasil analisis.');
    }
}
