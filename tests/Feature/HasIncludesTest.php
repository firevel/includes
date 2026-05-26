<?php

namespace Firevel\Includes\Tests\Feature;

use Firevel\Includes\Tests\Models\ApiPost;
use Firevel\Includes\Tests\Models\ConstrainedPost;
use Firevel\Includes\Tests\Models\Post;
use Firevel\Includes\Tests\TestCase;

/**
 * Exercises the HasIncludes trait: the withIncludes() query scope (model derived
 * from the query, no setModel) and the includeNames() helper for transformers.
 */
class HasIncludesTest extends TestCase
{
    public function test_with_includes_eager_loads_from_the_builder_chain(): void
    {
        $this->seedData();

        $post = Post::withIncludes('comments.replies')->first();

        $this->assertTrue($post->relationLoaded('comments'));
        $this->assertTrue($post->comments->first()->relationLoaded('replies'));
    }

    public function test_with_includes_is_a_no_op_for_blank_input(): void
    {
        $this->seedData();

        $post = Post::withIncludes(null)->first();

        $this->assertFalse($post->relationLoaded('comments'));
    }

    public function test_default_policy_loads_relationships_open(): void
    {
        $this->seedData();

        // Post does not override includeConstraints(), so parameters are ignored
        // and every matching row is loaded (both published and draft comments).
        $post = Post::withIncludes('comments(status:published)')->first();

        $this->assertCount(2, $post->comments);
    }

    public function test_unknown_relationships_are_dropped_via_model_existence(): void
    {
        $this->seedData();

        // No allowlist on Post -> validated against the model; "bogus" is dropped.
        $post = Post::withIncludes('comments,bogus')->first();

        $this->assertTrue($post->relationLoaded('comments'));
        $this->assertFalse($post->relationLoaded('bogus'));
    }

    public function test_custom_policy_applies_parameters(): void
    {
        $this->seedData();

        $post = ConstrainedPost::withIncludes('comments(status:published)')->first();

        $this->assertCount(1, $post->comments);
        $this->assertSame('published', $post->comments->first()->status);
    }

    public function test_allowlist_property_gates_the_scope(): void
    {
        $this->seedData();

        // "subject" is a real relation but not in ConstrainedPost::$availableIncludes.
        $post = ConstrainedPost::withIncludes('comments,subject')->first();

        $this->assertTrue($post->relationLoaded('comments'));
        $this->assertFalse($post->relationLoaded('subject'));
    }

    public function test_include_names_returns_gated_clean_names_for_transformers(): void
    {
        // Existence-gated against the model (no allowlist on Post): real paths pass.
        $this->assertSame(
            ['comments', 'comments.replies'],
            Post::includeNames('comments.replies(limit:3)')
        );

        // A bogus relation is dropped (existence), matching what withIncludes loads.
        $this->assertSame(['comments'], Post::includeNames('comments,bogus'));

        // ConstrainedPost has an allowlist: "subject" is dropped, parameters stripped.
        $this->assertSame(
            ['comments'],
            ConstrainedPost::includeNames('comments(limit:3),subject')
        );

        $this->assertSame([], Post::includeNames(null));
    }

    public function test_composes_with_visibleby_filterable_and_sortable_scopes(): void
    {
        $p1 = Post::create(['title' => 'P1']);
        $c1 = $p1->comments()->create(['body' => 'c1', 'status' => 'active', 'visible' => true]);
        $c2 = $p1->comments()->create(['body' => 'c2', 'status' => 'pending', 'visible' => true]);
        $p1->comments()->create(['body' => 'c3', 'status' => 'closed', 'visible' => true]);   // filtered out
        $p1->comments()->create(['body' => 'c4', 'status' => 'active', 'visible' => false]);  // visibleBy out

        $p2 = Post::create(['title' => 'P2']);
        $c5 = $p2->comments()->create(['body' => 'c5', 'status' => 'active', 'visible' => true]);
        $p2->comments()->create(['body' => 'c6', 'status' => 'pending', 'visible' => false]); // visibleBy out

        // visibleBy(visible) + filter(status in active,pending) + sort(-id) + limit(1), per parent.
        $posts = ApiPost::withIncludes('comments(status:active,pending|sort:-id|limit:1)')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $posts);

        $p1Comments = $posts->firstWhere('id', $p1->id)->comments;
        $this->assertCount(1, $p1Comments);                       // per-parent limit
        $this->assertSame($c2->id, $p1Comments->first()->id);     // sort -id picked the newest of {c1,c2}
        $this->assertSame('pending', $p1Comments->first()->status);

        $p2Comments = $posts->firstWhere('id', $p2->id)->comments;
        $this->assertCount(1, $p2Comments);
        $this->assertSame($c5->id, $p2Comments->first()->id);     // c6 excluded by visibleBy
        $this->assertTrue($p2Comments->every->visible);

        // c1, c3, c4, c6 never load: filtered/hidden, or beyond the per-parent limit.
        $this->assertNotContains($c1->id, $p1Comments->pluck('id')->all());
    }
}
