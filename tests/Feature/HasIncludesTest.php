<?php

namespace Firevel\Includes\Tests\Feature;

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
        // Existence-free here: no allowlist on Post, so names pass through.
        $this->assertSame(
            ['comments', 'comments.replies'],
            Post::includeNames('comments.replies(limit:3)')
        );

        // ConstrainedPost has an allowlist: "subject" is dropped, parameters stripped.
        $this->assertSame(
            ['comments'],
            ConstrainedPost::includeNames('comments(limit:3),subject')
        );

        $this->assertSame([], Post::includeNames(null));
    }
}
