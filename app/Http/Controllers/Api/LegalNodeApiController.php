<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LegalNode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LegalNodeApiController extends Controller
{
    /**
     * GET /api/v1/nodes/leaf
     * Returns all leaf nodes (has_children = false).
     * Optional query param: act_id to filter by act.
     * Used by the AI agent to discover every concrete provision it can look up.
     */
    public function leafNodes(Request $request): JsonResponse
    {
        $query = LegalNode::query()
            ->where('has_children', false)
            ->select(['node_id', 'act_id'])
            ->orderBy('act_id')
            ->orderBy('level')
            ->orderBy('sort_order');

        if ($request->filled('act_id')) {
            $query->where('act_id', (int) $request->query('act_id'));
        }

        return response()->json($query->get());
    }

    /**
     * GET /api/v1/nodes/{node}/law-path
     * Walks from the given node up to the root and returns the full ancestor chain.
     * The `law_text` field is the concatenated, ready-to-inject string for AI prompts.
     */
    public function lawPath(LegalNode $node): JsonResponse
    {
        $ancestors = [];
        $current   = $node;

        while ($current) {
            array_unshift($ancestors, [
                'node_id'      => $current->node_id,
                'node_type'    => $current->node_type,
                'node_no'      => $current->node_no,
                'heading'      => $current->heading,
                'text_content' => $current->text_content,
                'level'        => $current->level,
            ]);
            $current = $current->parent_node_id ? $current->parent : null;
        }

        return response()->json([
            'node_id'   => $node->node_id,
            'law_text'  => $this->buildLawText($node),
            'ancestors' => $ancestors,
        ]);
    }

    /** Node types that form a self-contained provision (the unit Advanced mode expands to). */
    private const PROVISION_TYPES = ['SECTION', 'SCHEDULE', 'PREAMBLE', 'DEFINITIONS'];

    private const MAX_REFERENCES = 8;

    private const MAX_SUBSECTIONS = 12;

    private const MAX_SUBSECTION_DEPTH = 3;

    private const MAX_ANCESTOR_DEPTH = 12;

    /** @var array<int, LegalNode> nodes loaded for the current request, keyed by node_id */
    private array $nodes = [];

    /** @var array<int, string> act titles keyed by act_id */
    private array $actTitles = [];

    /**
     * GET /api/v1/nodes/{node}/law-context
     * Returns, for one indexed node, bounded evidence for the AI agent:
     *  - the node's current law text (with its ancestor chain),
     *  - the other subsections of its containing provision (document order, at most 12),
     *  - at most eight direct cross-references (no recursion).
     * Query count is bounded by tree depth, not by the number of records returned.
     */
    public function lawContext(LegalNode $node): JsonResponse
    {
        $limit = self::MAX_REFERENCES;
        $outgoing = $node->outgoingReferences()->with('targetNode')->orderBy('reference_id')->limit($limit + 1)->get();
        $incoming = $node->incomingReferences()->with('sourceNode')->orderBy('reference_id')->limit($limit + 1)->get();
        $related = $outgoing->toBase()->map(fn ($ref) => ['node' => $ref->targetNode, 'reference' => $ref])
            ->concat($incoming->toBase()->map(fn ($ref) => ['node' => $ref->sourceNode, 'reference' => $ref]));
        $distinct = $related->filter(fn ($entry) => $entry['node'] && ! $node->is($entry['node']))
            ->unique('node.node_id')->values();
        $references = $distinct->take($limit);

        $this->loadAncestors(collect([$node])->concat($references->pluck('node')));
        $provision = $this->containingProvision($node);
        [$subsections, $subsectionsLimited] = $this->provisionSubsections($provision, $node);
        $this->loadActTitles(collect([$node])->concat($references->pluck('node'))->concat($subsections));

        return response()->json($this->contextRecord($node) + [
            'provision' => [
                'node_id' => $provision->node_id,
                'node_type' => $provision->node_type,
                'node_no' => $provision->node_no,
                'heading' => $provision->heading,
            ],
            'subsections' => $subsections->map(fn (LegalNode $sub) => $this->subsectionRecord($sub))->values()->all(),
            'subsections_limited' => $subsectionsLimited,
            'cross_references' => $references->map(fn ($entry) => $this->contextRecord($entry['node']) + [
                'reference_type' => $entry['reference']->reference_type,
                'reference_text' => $entry['reference']->reference_text,
            ])->values()->all(),
            'references_limited' => $distinct->count() > $limit || $outgoing->count() > $limit || $incoming->count() > $limit,
            'missing_references' => $related->whereNull('node')->count(),
        ]);
    }

    /** Load every ancestor of the given nodes with one query per tree level. */
    private function loadAncestors(\Illuminate\Support\Collection $nodes): void
    {
        foreach ($nodes as $node) {
            $this->nodes[$node->node_id] = $node;
        }
        for ($depth = 0; $depth < self::MAX_ANCESTOR_DEPTH; $depth++) {
            $missing = collect($this->nodes)->pluck('parent_node_id')->filter()
                ->reject(fn ($id) => isset($this->nodes[$id]))->unique()->values();
            if ($missing->isEmpty()) {
                return;
            }
            $parents = LegalNode::whereIn('node_id', $missing)->get();
            if ($parents->isEmpty()) {
                return;
            }
            foreach ($parents as $parent) {
                $this->nodes[$parent->node_id] = $parent;
            }
        }
    }

    private function loadActTitles(\Illuminate\Support\Collection $nodes): void
    {
        $ids = $nodes->pluck('act_id')->filter()->unique()->values();
        $this->actTitles = \App\Models\Act::whereIn('act_id', $ids)->pluck('title', 'act_id')->all();
    }

    /** @return list<LegalNode> the node and its loaded ancestors, root first */
    private function chain(LegalNode $node): array
    {
        $chain = [];
        $seen = [];
        for ($current = $node; $current && ! isset($seen[$current->node_id]); $current = $this->nodes[$current->parent_node_id] ?? null) {
            $seen[$current->node_id] = true;
            array_unshift($chain, $current);
        }

        return $chain;
    }

    private function containingProvision(LegalNode $node): LegalNode
    {
        foreach (array_reverse($this->chain($node)) as $candidate) {
            if (in_array($candidate->node_type, self::PROVISION_TYPES, true)) {
                return $candidate;
            }
        }

        return $node;
    }

    /**
     * Descendants of the provision other than the matched node and its ancestors,
     * breadth-first to a fixed depth and count, returned in document order.
     *
     * @return array{0: \Illuminate\Support\Collection<int, LegalNode>, 1: bool}
     */
    private function provisionSubsections(LegalNode $provision, LegalNode $matched): array
    {
        $exclude = collect($this->chain($matched))->pluck('node_id')->flip();
        $orderKey = [$provision->node_id => ''];
        $found = collect();
        $frontier = [$provision->node_id];
        $limited = false;
        for ($depth = 0; $depth < self::MAX_SUBSECTION_DEPTH && $frontier; $depth++) {
            $children = LegalNode::where('act_id', $provision->act_id)->whereIn('parent_node_id', $frontier)
                ->orderBy('parent_node_id')->orderBy('sort_order')->orderBy('node_id')
                ->limit(self::MAX_SUBSECTIONS + $exclude->count() + 1 - $found->count())->get();
            $frontier = [];
            foreach ($children as $child) {
                $orderKey[$child->node_id] = $orderKey[$child->parent_node_id]
                    .sprintf('%010d.%012d/', $child->sort_order, $child->node_id);
                $frontier[] = $child->node_id;
                if (isset($exclude[$child->node_id])) {
                    continue;
                }
                if ($found->count() >= self::MAX_SUBSECTIONS) {
                    $limited = true;
                    break 2;
                }
                $found->push($child);
            }
        }
        if ($frontier && $depth >= self::MAX_SUBSECTION_DEPTH
            && LegalNode::whereIn('parent_node_id', $frontier)->exists()) {
            $limited = true;
        }

        $subsections = $found->filter(fn (LegalNode $sub) => trim(($sub->heading ?? '').($sub->text_content ?? '')) !== '')
            ->sortBy(fn (LegalNode $sub) => $orderKey[$sub->node_id])->values();
        foreach ($subsections as $sub) {
            $this->nodes[$sub->node_id] = $sub;
        }

        return [$subsections, $limited];
    }

    private function label(LegalNode $node): string
    {
        return trim($node->node_type.($node->node_no ? ' '.$node->node_no : ''));
    }

    private function metadata(LegalNode $node): array
    {
        return [
            'node_id' => $node->node_id,
            'act_id' => $node->act_id,
            'version_no' => $node->version_no,
            'effective_date' => $node->effective_date?->toDateString(),
            'repealed_date' => $node->repealed_date?->toDateString(),
            'status' => $node->status,
            'updated_at' => $node->updated_at?->toISOString(),
        ];
    }

    private function contextRecord(LegalNode $node): array
    {
        $title = $this->actTitles[$node->act_id] ?? $node->act?->title;
        $lawText = $this->buildLawText($node);
        if ($title) {
            $lawText = $title."\n\n".$lawText;
        }

        return ['law_text' => $lawText] + $this->metadata($node);
    }

    /** A subsection's own text, labelled with its position; ancestor bodies are not repeated. */
    private function subsectionRecord(LegalNode $node): array
    {
        $path = implode(' > ', array_map(fn (LegalNode $n) => $this->label($n), $this->chain($node)));
        $title = $this->actTitles[$node->act_id] ?? null;
        $body = trim(($node->heading ? $node->heading."\n" : '').($node->text_content ?? ''));

        return [
            'law_text' => ($title ? $title."\n" : '').$path."\n".$body,
            'parent_node_id' => $node->parent_node_id,
            'node_type' => $node->node_type,
            'node_no' => $node->node_no,
        ] + $this->metadata($node);
    }

    private function buildLawText(LegalNode $node): string
    {
        if (! isset($this->nodes[$node->node_id])) {
            $this->loadAncestors(collect([$node]));
        }

        return implode("\n\n", array_map(function (LegalNode $current) {
            $body = trim(($current->heading ? $current->heading."\n" : '').($current->text_content ?? ''));

            return $this->label($current)."\n".$body;
        }, $this->chain($node)));
    }

    public function children(LegalNode $node): JsonResponse
    {
        $children = $node->children()->get();
        return response()->json($children);
    }

    public function update(Request $request, LegalNode $node): JsonResponse
    {
        $validated = $request->validate([
            'text_content' => 'nullable|string',
            'heading' => 'nullable|string|max:500',
            'status' => 'sometimes|in:active,repealed,amended',
        ]);

        $node->update($validated);
        return response()->json($node->fresh());
    }

    public function references(LegalNode $node): JsonResponse
    {
        $outgoing = $node->outgoingReferences()
            ->with(['targetNode'])
            ->get()
            ->map(fn ($ref) => [
                'reference_id' => $ref->reference_id,
                'reference_type' => $ref->reference_type,
                'reference_text' => $ref->reference_text,
                'target_node' => $ref->targetNode ? [
                    'node_id' => $ref->targetNode->node_id,
                    'node_no' => $ref->targetNode->node_no,
                    'heading' => $ref->targetNode->heading,
                    'full_path' => $ref->targetNode->getFullPath(),
                ] : null,
            ]);

        $incoming = $node->incomingReferences()
            ->with(['sourceNode'])
            ->get()
            ->map(fn ($ref) => [
                'reference_id' => $ref->reference_id,
                'reference_type' => $ref->reference_type,
                'reference_text' => $ref->reference_text,
                'source_node' => $ref->sourceNode ? [
                    'node_id' => $ref->sourceNode->node_id,
                    'node_no' => $ref->sourceNode->node_no,
                    'heading' => $ref->sourceNode->heading,
                    'full_path' => $ref->sourceNode->getFullPath(),
                ] : null,
            ]);

        return response()->json(compact('outgoing', 'incoming'));
    }
}
