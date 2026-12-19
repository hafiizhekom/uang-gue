<?php

namespace App\Http\Controllers;

use App\Models\Income;
use App\Models\MasterIncomeType;
use App\Models\MasterOutcomeCategory;
use App\Models\MasterOutcomeDetailTag;
use App\Models\MasterOutcomeType;
use App\Models\MasterPayment;
use App\Models\MasterPeriod;
use App\Models\Outcome;
use App\Models\OutcomeDetail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class TelegramController extends Controller
{
    private function authorizeInternal(Request $request): void
    {
        $secret = $request->header('X-Internal-Secret');
        if (!$secret || $secret !== config('services.chatbot.secret')) {
            abort(403, 'Invalid internal secret.');
        }
    }

    public function status(Request $request)
    {
        $user = $request->user();
        $linked = !is_null($user->telegram_id);

        $activeProject = null;
        if ($linked && $user->telegram_active_project_id) {
            $project = $user->projects()
                ->where('projects.id', $user->telegram_active_project_id)
                ->first(['projects.id', 'projects.name']);

            if ($project) {
                $activeProject = [
                    'id' => $project->id,
                    'name' => $project->name,
                ];
            }
        }

        return response()->json([
            'linked' => $linked,
            'active_project' => $activeProject,
        ]);
    }

    public function unlink(Request $request)
    {
        $request->user()->forceFill([
            'telegram_id' => null,
            'telegram_active_project_id' => null,
        ])->save();

        return response()->json([
            'ok' => true,
            'linked' => false,
            'message' => 'Akun Telegram berhasil diputuskan.',
        ]);
    }

    public function linkToken(Request $request)
    {
        $user = $request->user();
        $token = Str::random(32);
        Cache::put("tg_link:{$token}", $user->id, 600);

        $botUsername = config('services.telegram.bot_username', env('TELEGRAM_BOT_USERNAME', 'uanggue_bot'));
        $url = "https://t.me/{$botUsername}?start={$token}";

        return response()->json([
            'url' => $url,
            'expires_in' => 600,
        ]);
    }

    public function verifyLink(Request $request)
    {
        $this->authorizeInternal($request);

        $validated = $request->validate([
            'token' => ['required', 'string'],
            'telegram_id' => ['required', 'integer'],
        ]);

        $userId = Cache::pull("tg_link:{$validated['token']}");
        if (!$userId) {
            return $this->error('Token tidak valid atau sudah kedaluwarsa.', 404);
        }

        $user = User::find($userId);
        if (!$user) {
            return $this->error('User tidak ditemukan.', 404);
        }

        $defaultProject = $user->projects()->first();
        $user->forceFill([
            'telegram_id' => $validated['telegram_id'],
            'telegram_active_project_id' => $user->telegram_active_project_id ?? $defaultProject?->id,
        ])->save();

        return response()->json([
            'ok' => true,
            'user_name' => $user->name,
            'project_id' => $user->telegram_active_project_id,
        ]);
    }

    public function extract(Request $request)
    {
        $this->authorizeInternal($request);

        $validated = $request->validate([
            'telegram_id' => ['required', 'integer'],
            'text' => ['required', 'string', 'max:1000'],
            'draft' => ['nullable', 'array'],
        ]);

        $user = User::where('telegram_id', $validated['telegram_id'])->first();
        if (!$user) {
            return $this->error('Akun Telegram belum terhubung.', 404);
        }

        $projectId = $user->telegram_active_project_id ?? $user->projects()->first()?->id;
        if (!$projectId) {
            return $this->error('User belum memiliki project aktif.', 400);
        }

        $draftDate = $validated['draft']['transaction_date'] ?? now()->toDateString();
        $initialPeriod = MasterPeriod::where('project_id', $projectId)
            ->whereDate('start_date', '<=', $draftDate)
            ->whereDate('end_date', '>=', $draftDate)
            ->first()
            ?? MasterPeriod::where('project_id', $projectId)->latest('end_date')->first();

        $payload = [
            'text' => $validated['text'],
            'user_id' => $user->id,
            'project_id' => $projectId,
            'draft' => $validated['draft'] ?? null,
            'outcome_categories' => MasterOutcomeCategory::where('project_id', $projectId)->get(['id', 'name'])->toArray(),
            'outcome_types' => MasterOutcomeType::where('project_id', $projectId)->get(['id', 'name'])->toArray(),
            'income_types' => MasterIncomeType::where('project_id', $projectId)->get(['id', 'name'])->toArray(),
            'payments' => MasterPayment::where('project_id', $projectId)->get(['id', 'name'])->toArray(),
            'detail_tags' => MasterOutcomeDetailTag::where('project_id', $projectId)->get(['id', 'name'])->toArray(),
            'parent_outcomes' => Outcome::where('project_id', $projectId)
                ->where('has_detail', true)
                ->when($initialPeriod, fn ($q) => $q->where('master_period_id', $initialPeriod->id))
                ->latest('date')
                ->limit(20)
                ->get(['id', 'title', 'date'])
                ->toArray(),
        ];

        $response = Http::timeout(15)
            ->withHeaders(['X-Internal-Secret' => config('services.chatbot.secret')])
            ->post(rtrim(config('services.chatbot.url'), '/') . '/api/chat/extract', $payload);

        if ($response->failed()) {
            return $this->error('Failed to extract transaction from chatbot service.', 502);
        }

        $result = $response->json();
        $missingFields = $result['missing_fields'] ?? [];
        $optionsMap = [
            'master_outcome_category_id' => $payload['outcome_categories'],
            'master_outcome_type_id' => $payload['outcome_types'],
            'master_income_type_id' => $payload['income_types'],
            'master_payment_id' => $payload['payments'],
            'outcome_id' => array_map(fn ($o) => ['id' => $o['id'], 'name' => $o['title']], $payload['parent_outcomes']),
        ];

        $missingOptions = [];
        foreach ($missingFields as $field) {
            if (isset($optionsMap[$field])) {
                $missingOptions[$field] = $optionsMap[$field];
            }
        }
        $result['missing_options'] = $missingOptions;

        $txDate = $result['transaction']['transaction_date'] ?? now()->toDateString();
        $period = MasterPeriod::where('project_id', $projectId)
            ->whereDate('start_date', '<=', $txDate)
            ->whereDate('end_date', '>=', $txDate)
            ->first()
            ?? MasterPeriod::where('project_id', $projectId)->latest('end_date')->first();

        $result['transaction']['master_period_id'] = $period?->id;

        return response()->json($result, 200);
    }

    public function storeTransaction(Request $request)
    {
        $this->authorizeInternal($request);

        $validated = $request->validate([
            'telegram_id' => ['required', 'integer'],
            'transaction' => ['required', 'array'],
        ]);

        $user = User::where('telegram_id', $validated['telegram_id'])->first();
        if (!$user) {
            return $this->error('Akun Telegram belum terhubung.', 404);
        }

        $projectId = $user->telegram_active_project_id ?? $user->projects()->first()?->id;
        $tx = $validated['transaction'];
        $kind = $tx['kind'] ?? 'outcome_flat';

        if ($kind === 'income') {
            $record = Income::create([
                'project_id' => $projectId,
                'user_id' => $user->id,
                'title' => $tx['title'],
                'amount' => $tx['amount'],
                'date' => $tx['transaction_date'],
                'master_period_id' => $tx['master_period_id'],
                'master_income_type_id' => $tx['master_income_type_id'],
                'master_payment_id' => $tx['master_payment_id'],
                'note' => $tx['note'] ?? null,
            ]);
            return response()->json(['ok' => true, 'id' => $record->id, 'kind' => $kind]);
        }

        if ($kind === 'outcome_detail') {
            $record = OutcomeDetail::create([
                'outcome_id' => $tx['outcome_id'],
                'user_id' => $user->id,
                'title' => $tx['title'],
                'amount' => $tx['amount'],
                'date' => $tx['transaction_date'],
                'master_payment_id' => $tx['master_payment_id'],
                'note' => $tx['note'] ?? null,
            ]);
            return response()->json(['ok' => true, 'id' => $record->id, 'kind' => $kind]);
        }

        $isParent = $kind === 'outcome_parent';
        $record = Outcome::create([
            'project_id' => $projectId,
            'user_id' => $user->id,
            'title' => $tx['title'],
            'amount' => $isParent ? 0 : ($tx['amount'] ?? 0),
            'date' => $tx['transaction_date'],
            'has_detail' => $isParent,
            'master_period_id' => $tx['master_period_id'],
            'master_outcome_category_id' => $tx['master_outcome_category_id'],
            'master_outcome_type_id' => $tx['master_outcome_type_id'] ?? null,
            'master_payment_id' => $isParent ? null : ($tx['master_payment_id'] ?? null),
            'note' => $tx['note'] ?? null,
        ]);

        return response()->json(['ok' => true, 'id' => $record->id, 'kind' => $kind]);
    }
}
