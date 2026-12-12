<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\GraphRag\Agent\AgentPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AgentPipelineTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function fakeGeminiResponse(array $payload): array
    {
        return [
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => json_encode($payload, JSON_UNESCAPED_UNICODE)],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function test_basic_tier_returns_unified_shape(): void
    {
        config()->set('gemini.enabled', true);
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.force_tier', 'basic');
        config()->set('qdrant.enabled', false);
        config()->set('elasticsearch.enabled', false);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiResponse([
                'title' => 'Biomass Research',
                'overview' => [
                    'intro' => 'Biomass intro',
                    'analogy' => 'Like recycling',
                    'research_basis' => 'KU papers',
                    'expert' => 'KU expert',
                ],
                'learning_path' => [
                    'estimated_hours' => '90',
                    'subtitle' => 'Test path',
                    'phases' => [],
                ],
            ])),
        ]);

        $result = app(AgentPipeline::class)->run('biomass energy');

        $this->assertSame('basic', $result['tier']);
        $this->assertArrayHasKey('overview', $result);
        $this->assertArrayHasKey('knowledge_graph', $result);
        $this->assertArrayHasKey('learning_path', $result);
        $this->assertArrayHasKey('evidence', $result);
        $this->assertArrayHasKey('_meta', $result);
    }

    public function test_synthesizer_prompt_asks_for_thai_output(): void
    {
        config()->set('gemini.enabled', true);
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.force_tier', 'basic');
        config()->set('qdrant.enabled', false);
        config()->set('elasticsearch.enabled', false);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiResponse([
                'title' => 'ชีวมวล',
                'overview' => ['intro' => 'ก', 'analogy' => 'ข', 'research_basis' => 'ค', 'expert' => 'ง'],
                'learning_path' => ['estimated_hours' => '90', 'subtitle' => 'จ', 'phases' => []],
            ])),
        ]);

        app(AgentPipeline::class)->run('ชีวมวลและพลังงานทดแทน');

        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'Synthesize KU BCG answer')
            && str_contains($request->body(), 'in Thai'));
    }

    public function test_intermediate_tier_forced_via_config(): void
    {
        config()->set('gemini.enabled', true);
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.force_tier', 'intermediate');
        config()->set('qdrant.enabled', false);
        config()->set('elasticsearch.enabled', false);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiResponse([
                'title' => 'Biomass Path',
                'overview' => [
                    'intro' => 'Biomass intro',
                    'analogy' => 'Like recycling',
                    'research_basis' => 'KU papers',
                    'expert' => 'KU expert',
                ],
                'learning_path' => [
                    'estimated_hours' => '90',
                    'subtitle' => 'Test path',
                    'phases' => [],
                ],
                'key_points' => ['point a'],
                'entities' => ['Biomass'],
                'courses' => [],
            ])),
        ]);

        $result = app(AgentPipeline::class)->run('how does biomass affect carbon');

        $this->assertSame('intermediate', $result['tier']);
        $this->assertNotEmpty($result['title']);
    }

    public function test_advanced_tier_heuristic_without_gemini_router(): void
    {
        config()->set('gemini.enabled', false);
        config()->set('gemini.force_tier', 'advanced');
        config()->set('qdrant.enabled', false);
        config()->set('elasticsearch.enabled', false);

        $result = app(AgentPipeline::class)->run('compare carbon footprint across faculties');

        $this->assertSame('advanced', $result['tier']);
        $this->assertArrayHasKey('knowledge_graph', $result);
    }

    public function test_graph_rag_service_uses_agent_when_gemini_enabled(): void
    {
        config()->set('gemini.enabled', true);
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.force_tier', 'basic');
        config()->set('qdrant.enabled', false);
        config()->set('elasticsearch.enabled', false);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiResponse([
                'title' => 'Test',
                'overview' => [
                    'intro' => 'i', 'analogy' => 'a', 'research_basis' => 'r', 'expert' => 'e',
                ],
                'learning_path' => ['phases' => []],
            ])),
        ]);

        $service = app(\App\Services\GraphRag\GraphRagService::class);
        $result = $service->search('microplastics');

        $this->assertSame('basic', $result['tier']);
    }

    public function test_simple_query_uses_fast_pipeline_without_calling_gemini(): void
    {
        config()->set('gemini.enabled', true);
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.force_tier', '');
        config()->set('qdrant.enabled', false);
        config()->set('elasticsearch.enabled', false);

        Http::fake();

        $result = app(AgentPipeline::class)->run('ไคโตซาน');

        $this->assertSame('fast', $result['tier']);
        $this->assertSame('ready', $result['status']);
        $this->assertSame(0, $result['_meta']['calls']);
        $this->assertSame('fast', $result['_meta']['mode']);
        Http::assertNothingSent();
    }

    public function test_complex_query_uses_ai_pipeline_and_calls_gemini(): void
    {
        config()->set('gemini.enabled', true);
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.force_tier', '');
        config()->set('qdrant.enabled', false);
        config()->set('elasticsearch.enabled', false);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiResponse([
                'tier' => 'basic',
                'reason' => 'test',
                'title' => 'การเปรียบเทียบไคโตซาน',
                'overview' => ['intro' => 'สรุป', 'analogy' => 'เปรียบเทียบ', 'research_basis' => 'อ้างอิง', 'expert' => 'ผู้เชี่ยวชาญ'],
                'learning_path' => ['estimated_hours' => '10', 'subtitle' => 'เส้นทาง', 'phases' => []],
            ])),
        ]);

        $result = app(AgentPipeline::class)->run('เปรียบเทียบไคโตซานกับพลาสติกชีวภาพอย่างไร');

        $this->assertSame('ai', $result['_meta']['mode']);
        $this->assertGreaterThan(0, $result['_meta']['calls']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_query_router_classifies_simple_vs_complex_queries(): void
    {
        $this->assertTrue(\App\Services\GraphRag\Agent\QueryRouter::isSimpleQuery('ไคโตซาน'));
        $this->assertTrue(\App\Services\GraphRag\Agent\QueryRouter::isSimpleQuery('Carbon Footprint'));
        $this->assertTrue(\App\Services\GraphRag\Agent\QueryRouter::isSimpleQuery('ชีวมวลและพลังงานทดแทน'));
        $this->assertTrue(\App\Services\GraphRag\Agent\QueryRouter::isSimpleQuery('ผ้าไหม'));

        $this->assertFalse(\App\Services\GraphRag\Agent\QueryRouter::isSimpleQuery('เปรียบเทียบไคโตซานกับบรรจุภัณฑ์ชีวภาพ'));
        $this->assertFalse(\App\Services\GraphRag\Agent\QueryRouter::isSimpleQuery('ไคโตซานคืออะไร'));
        $this->assertFalse(\App\Services\GraphRag\Agent\QueryRouter::isSimpleQuery('ไมโครพลาสติกส่งผลต่อคุณภาพน้ำอย่างไร'));
        $this->assertFalse(\App\Services\GraphRag\Agent\QueryRouter::isSimpleQuery('does biomass reduce carbon'));
        $this->assertFalse(\App\Services\GraphRag\Agent\QueryRouter::isSimpleQuery('ป่าชายเลนช่วยลดคาร์บอนได้ไหม'));
    }
}
