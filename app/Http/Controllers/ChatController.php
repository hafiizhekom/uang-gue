<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureProjectAccess;
use App\Models\MasterIncomeType;
use App\Models\MasterOutcomeCategory;
use App\Models\MasterOutcomeDetailTag;
use App\Models\MasterOutcomeType;
use App\Models\MasterPayment;
use App\Models\MasterPeriod;
use App\Models\Outcome;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ChatController extends Controller
{
    public function extract(Request $request)
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:1000'],
            'draft' => ['nullable', 'array'],
        ]);

        $project = EnsureProjectAccess::current();
        if (!$project) {
            return $this->error('No active project found.', 400);
        }

        if (($project->pivot->role ?? null) === 'viewer') {
            return $this->error('Viewers cannot record transactions via chat.', 403);
        }

        $projectId = $project->id;
        $draftDate = $validated["draft"]["transaction_date"] ?? now()->toDateString();
        $initialPeriod = MasterPeriod::where("project_id", $projectId)
            ->whereDate("start_date", "<=", $draftDate)
            ->whereDate("end_date", ">=", $draftDate)
            ->first()
            ?? MasterPeriod::where("project_id", $projectId)
                ->latest("end_date")
                ->first();

        $payload = [
            'text' => $validated['text'],
            'user_id' => $request->user()->id,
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
            ->withHeaders([
                'X-Internal-Secret' => config('services.chatbot.secret'),
            ])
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
            ?? MasterPeriod::where('project_id', $projectId)
                ->latest('end_date')
                ->first();

        $result['transaction']['master_period_id'] = $period?->id;

        return response()->json($result, 200);
    }
}
