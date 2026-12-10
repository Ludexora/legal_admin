<?php

namespace Tests\Feature;

use App\Models\Act;
use App\Models\CrossReference;
use App\Models\Gazette;
use App\Models\LegalNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LawContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_internal_context_reads_current_version_and_deleted_nodes_are_missing(): void
    {
        config(['services.internal_api.token' => 'fixture-token']);
        $gazette = Gazette::create(['title' => 'Fixture', 'gazette_no' => '1', 'gazette_date' => '2026-01-01']);
        $act = Act::create(['gazette_id' => $gazette->gazette_id, 'act_no' => 1, 'act_year' => 2026, 'title' => 'Fixture Act']);
        $node = LegalNode::create(['act_id' => $act->act_id, 'node_type' => 'SECTION', 'text_content' => '30 days']);
        $endpoint = "/api/v1/nodes/{$node->node_id}/law-context";
        for ($number = 0; $number < 10; $number++) {
            $related = LegalNode::create(['act_id' => $act->act_id, 'node_type' => 'SECTION', 'text_content' => "Reference {$number}"]);
            CrossReference::create([
                'source_node_id' => $node->node_id, 'target_node_id' => $related->node_id,
                'reference_type' => 'subject_to',
            ]);
        }

        $this->withToken('fixture-token')->getJson($endpoint)->assertOk()->assertSee('30 days')
            ->assertJsonCount(8, 'cross_references')->assertJsonPath('references_limited', true)
            ->assertJsonPath('cross_references.0.reference_type', 'subject_to');
        $node->update(['text_content' => '45 days', 'version_no' => 2, 'effective_date' => '2026-02-01']);
        $this->getJson($endpoint)->assertOk()
            ->assertJsonPath('version_no', 2)->assertJsonPath('effective_date', '2026-02-01')
            ->assertSee('45 days')->assertDontSee('30 days');
        $node->delete();
        $this->getJson($endpoint)->assertNotFound();
    }

    public function test_context_includes_sibling_exception_in_document_order_with_bounded_queries(): void
    {
        config(['services.internal_api.token' => 'fixture-token']);
        $gazette = Gazette::create(['title' => 'Fixture', 'gazette_no' => '2', 'gazette_date' => '2026-01-01']);
        $act = Act::create(['gazette_id' => $gazette->gazette_id, 'act_no' => 2, 'act_year' => 2026, 'title' => 'Refund Act']);
        $part = LegalNode::create(['act_id' => $act->act_id, 'node_type' => 'PART', 'node_no' => 'I', 'heading' => 'Part heading']);
        $section = LegalNode::create(['act_id' => $act->act_id, 'parent_node_id' => $part->node_id, 'node_type' => 'SECTION',
            'node_no' => '13', 'heading' => 'Refunds', 'has_children' => true]);
        $make = fn ($no, $order, $text, $parent = null, $status = 'active') => LegalNode::create([
            'act_id' => $act->act_id, 'parent_node_id' => $parent ?? $section->node_id, 'node_type' => 'SUBSECTION',
            'node_no' => $no, 'sort_order' => $order, 'text_content' => $text, 'status' => $status,
        ]);
        // Created out of order on purpose: response must follow sort_order.
        $exception = $make('(3)', 3, 'Nothing in subsection (1) applies to perishable goods.');
        $matched = $make('(1)', 1, 'The trader shall refund within fourteen days.');
        $make('(2)', 2, 'Old rule.', null, 'repealed');
        for ($number = 0; $number < 15; $number++) {
            $make("(x{$number})", 10 + $number, "Filler {$number}");
        }
        LegalNode::create(['act_id' => $act->act_id, 'parent_node_id' => $part->node_id, 'node_type' => 'SECTION',
            'node_no' => '14', 'text_content' => 'Unrelated section text']);

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $response = $this->withToken('fixture-token')->getJson("/api/v1/nodes/{$matched->node_id}/law-context")->assertOk();
        $queries = count(\Illuminate\Support\Facades\DB::getQueryLog());

        $response->assertJsonPath('provision.node_id', $section->node_id)
            ->assertJsonCount(12, 'subsections')
            ->assertJsonPath('subsections_limited', true)
            ->assertJsonPath('subsections.0.node_no', '(2)')
            ->assertJsonPath('subsections.0.status', 'repealed')
            ->assertJsonPath('subsections.1.node_id', $exception->node_id)
            ->assertDontSee('Unrelated section text');
        $this->assertStringContainsString('SECTION 13 > SUBSECTION (3)', $response->json('subsections.1.law_text'));
        $this->assertStringContainsString('perishable goods', $response->json('subsections.1.law_text'));
        $this->assertStringNotContainsString('fourteen days', $response->json('subsections.1.law_text'));
        $this->assertStringContainsString("Refund Act\n\nPART I", $response->json('law_text'));
        $this->assertNotContains($matched->node_id, array_column($response->json('subsections'), 'node_id'));
        $this->assertLessThanOrEqual(12, $queries, 'law-context query count must stay bounded');
    }
}
