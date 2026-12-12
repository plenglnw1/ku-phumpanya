<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\Search\CreateSearchHistory;
use App\Actions\Search\ResolveSearchResult;
use App\Http\Controllers\Controller;
use App\Http\Resources\SearchHistoryRecentResource;
use App\Http\Resources\SearchHistoryResource;
use App\Http\Resources\SearchHistoryShowResource;
use App\Models\SearchHistory;
use App\Services\GraphRag\GraphRagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class SearchController extends Controller
{
    public function __construct(
        private readonly GraphRagService $graphRag,
        private readonly CreateSearchHistory $createSearchHistory,
        private readonly ResolveSearchResult $resolveSearchResult,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'query' => ['required', 'string', 'max:500'],
            'mode' => ['nullable', 'string', 'in:auto,fast,ai'],
        ]);

        $history = $this->createSearchHistory->execute(
            $request->user(),
            $validated['query'],
            (string) ($validated['mode'] ?? 'auto'),
        );

        return SearchHistoryResource::make($history)
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, SearchHistory $searchHistory): SearchHistoryShowResource
    {
        abort_unless($searchHistory->user_id === $request->user()->id, 403);

        $tab = $request->query('tab', 'overview');
        if (! in_array($tab, ['overview', 'graph', 'learning'], true)) {
            $tab = 'overview';
        }

        $result = $this->resolveSearchResult->execute($searchHistory);

        return SearchHistoryShowResource::make([
            'id' => $searchHistory->id,
            'query' => $searchHistory->query,
            'tab' => $tab,
            'result' => $result,
            'created_at' => $searchHistory->created_at,
        ]);
    }

    public function recent(Request $request): AnonymousResourceCollection
    {
        // Failed searches stay in the table for the admin search log but are not
        // something the user can reopen.
        $histories = SearchHistory::query()
            ->where('user_id', $request->user()->id)
            ->where('status', '!=', 'error')
            ->latest()
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        return SearchHistoryRecentResource::collection($histories);
    }

    /**
     * Clears the signed-in user's whole search history.
     *
     * Scoped to `user_id`, so one account can never reach another's rows. The
     * delete cascades to `learning_progress`, which is keyed on the history row —
     * clearing the history therefore also clears the completion ticks recorded
     * against those roadmaps, and empties the behavioural signal Smart Picks
     * reads. That is what "clear my history" should mean, but it cannot be
     * undone, so the sidebar confirms before calling this.
     */
    public function clear(Request $request): JsonResponse
    {
        $deleted = SearchHistory::query()
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['deleted' => $deleted]);
    }

    /**
     * Deletes one search of the signed-in user. Its learning progress goes with it
     * through the `learning_progress` cascade. Answers like `clear`, so the frontend
     * reads both the same way.
     */
    public function destroy(Request $request, SearchHistory $searchHistory): JsonResponse
    {
        abort_unless($searchHistory->user_id === $request->user()->id, 403);

        $searchHistory->delete();

        return response()->json(['deleted' => 1]);
    }

    public function suggestions(): JsonResponse
    {
        return response()->json([
            'suggestions' => $this->graphRag->suggestions(),
        ]);
    }
}
