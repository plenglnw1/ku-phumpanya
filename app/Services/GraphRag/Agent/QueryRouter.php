<?php

declare(strict_types=1);

namespace App\Services\GraphRag\Agent;

use Illuminate\Support\Str;

/**
 * Phase II — Route query to Basic / Intermediate / Advanced tier.
 */
final class QueryRouter
{
    /**
     * Relations counted when routing. Retrieval fetches more for the graph; counting
     * them all would send nearly every query to the advanced tier.
     */
    private const ROUTING_RELATIONS = 10;

    public function __construct(
        private readonly GeminiClient $gemini,
    ) {}

    /**
     * Thai phrases indicating a question, comparison, causal analysis, or multi-step request
     * that needs LLM synthesis rather than direct retrieval.
     */
    private const COMPLEX_THAI_CUES = [
        'เปรียบเทียบ', 'ต่างกัน', 'แตกต่าง', 'ความสัมพันธ์', 'เชื่อมโยง',
        'อย่างไร', 'ยังไง', 'ทำไม', 'เพราะอะไร', 'ส่งผล', 'ผลกระทบ',
        'ประยุกต์', 'วิเคราะห์', 'วางแผน', 'เส้นทาง', 'แนะนำ', 'สรุป',
        'อธิบาย', 'ข้อดี', 'ข้อเสีย', 'แนวทาง', 'คืออะไร', 'อะไร',
        'เท่าไร', 'ที่ไหน', 'ควร',
    ];

    /**
     * Simple single-concept or keyword lookups (e.g. a topic name, Word Cloud click,
     * or Knowledge Graph node) can be answered directly from retrieval without spending
     * a Gemini call. Complex questions, comparisons, or long queries use the AI pipeline.
     */
    public static function isSimpleQuery(string $query): bool
    {
        $trimmed = trim((string) preg_replace('/\s+/u', ' ', $query));
        if ($trimmed === '') {
            return true;
        }

        if (str_contains($trimmed, '?') || str_contains($trimmed, '？')) {
            return false;
        }

        if (mb_strlen($trimmed) >= 45) {
            return false;
        }

        // Thai yes/no question suffixes (anchored so silk nouns like "ผ้าไหม"/"หนอนไหม" stay simple).
        if (preg_match('/(ได้ไหม|ดีไหม|ใช่ไหม|จริงไหม|หรือเปล่า|หรือไม่)\s*$/u', $trimmed) === 1) {
            return false;
        }

        if (preg_match('/\b(compare|comparison|versus|vs|difference|relationship|connect|how|why|what|does|do|is|are|can|should|which|when|where|who|explain|analyze|analyse|impact|effect|affect|plan|roadmap|learning\s+path|recommend|summarize|summary|between|across)\b/i', $trimmed) === 1) {
            return false;
        }

        foreach (self::COMPLEX_THAI_CUES as $cue) {
            if (Str::contains($trimmed, $cue)) {
                return false;
            }
        }

        $latinWords = preg_match_all('/[A-Za-z0-9]+/', $trimmed);
        if ($latinWords !== false && $latinWords >= 6) {
            return false;
        }

        return true;
    }

    /**
     * Single source of truth for whether a query takes the fast no-AI path.
     */
    public static function decidesFast(string $query, string $mode = 'auto'): bool
    {
        $forced = (string) config('gemini.force_tier', '');
        if (in_array($forced, ['basic', 'intermediate', 'advanced'], true)) {
            return false;
        }
        if ($forced === 'fast' || $mode === 'fast') {
            return true;
        }

        return $mode === 'auto' && self::isSimpleQuery($query);
    }

    /**
     * @param  array{query: string, docs: list<array>, relations: list<array>, topics: list<string>, entities: list<string>}  $context
     * @return array{tier: string, reason: string}
     */
    public function route(array $context, string $mode = 'auto'): array
    {
        $forced = (string) config('gemini.force_tier', '');
        if (in_array($forced, ['fast', 'basic', 'intermediate', 'advanced'], true)) {
            return ['tier' => $forced, 'reason' => 'forced via GEMINI_FORCE_TIER'];
        }

        if (self::decidesFast($context['query'], $mode)) {
            return [
                'tier' => 'fast',
                'reason' => $mode === 'fast' ? 'requested fast mode' : 'simple lookup (no AI)',
            ];
        }

        if (config('gemini.enabled') && config('gemini.api_key') !== '') {
            $ai = $this->routeWithGemini($context);
            if ($ai !== null) {
                return $ai;
            }
        }

        return $this->heuristicRoute($context);
    }

    /**
     * @param  array{query: string, docs: list<array>, relations: list<array>, topics: list<string>}  $context
     * @return array{tier: string, reason: string}|null
     */
    private function routeWithGemini(array $context): ?array
    {
        $prompt = sprintf(
            "Classify this KU BCG research query complexity.\n\nQuery: %s\nDocs retrieved: %d\nRelations: %d\nTopics: %d\n\nReturn JSON with tier (basic|intermediate|advanced) and reason.\n- basic: simple lookup, single concept\n- intermediate: multi-source synthesis, 2 topics\n- advanced: comparison, cross-faculty chains, learning path design",
            $context['query'],
            count($context['docs']),
            min(count($context['relations']), self::ROUTING_RELATIONS),
            count($context['topics']),
        );

        $schema = [
            'type' => 'object',
            'properties' => [
                'tier' => ['type' => 'string', 'enum' => ['basic', 'intermediate', 'advanced']],
                'reason' => ['type' => 'string'],
            ],
            'required' => ['tier', 'reason'],
        ];

        $result = $this->gemini->generateJson(
            (string) config('gemini.models.router'),
            $prompt,
            $schema,
        );

        if ($result === null || ! in_array($result['tier'] ?? '', ['basic', 'intermediate', 'advanced'], true)) {
            return null;
        }

        return [
            'tier' => (string) $result['tier'],
            'reason' => (string) ($result['reason'] ?? 'gemini router'),
        ];
    }

    /**
     * @param  array{query: string, docs: list<array>, relations: list<array>, topics: list<string>}  $context
     * @return array{tier: string, reason: string}
     */
    private function heuristicRoute(array $context): array
    {
        $query = Str::lower($context['query']);
        $wordCount = str_word_count($query);
        $topicCount = count($context['topics']);
        $relationCount = min(count($context['relations']), self::ROUTING_RELATIONS);

        $advancedKeywords = ['compare', 'relationship', 'path', 'learning', 'cross', 'เปรียบเทียบ', 'เชื่อมโยง', 'เส้นทาง'];
        $intermediateKeywords = ['how', 'why', 'impact', 'effect', 'อย่างไร', 'ส่งผล', 'มีผล'];

        foreach ($advancedKeywords as $kw) {
            if (Str::contains($query, $kw)) {
                return ['tier' => 'advanced', 'reason' => "keyword: {$kw}"];
            }
        }

        if ($topicCount >= 3 || $relationCount >= 5 || $wordCount >= 12) {
            return ['tier' => 'advanced', 'reason' => 'multi-topic or long query'];
        }

        foreach ($intermediateKeywords as $kw) {
            if (Str::contains($query, $kw)) {
                return ['tier' => 'intermediate', 'reason' => "keyword: {$kw}"];
            }
        }

        if ($topicCount >= 2 || $relationCount >= 2) {
            return ['tier' => 'intermediate', 'reason' => 'multiple topics/relations'];
        }

        return ['tier' => 'basic', 'reason' => 'simple lookup'];
    }
}
