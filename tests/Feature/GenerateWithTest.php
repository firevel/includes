<?php

namespace Firevel\Includes\Tests\Feature;

use Closure;
use Firevel\Includes\IncludesParser;
use Firevel\Includes\Tests\Models\Comment;
use Firevel\Includes\Tests\Models\Post;
use Firevel\Includes\Tests\TestCase;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Integration test: the with() array generateWith() produces is a valid input
 * to Eloquent eager loading, and the caller's closure is applied per path with
 * the right filters. It deliberately does NOT depend on visibleBy()/filter() —
 * the closure here just records that it was invoked.
 */
class GenerateWithTest extends TestCase
{
    public function test_it_resolves_the_container_binding_from_config(): void
    {
        config(['includes.max_depth' => 1, 'includes.on_disallowed' => 'ignore']);

        // max_depth=1 from config rejects the whole over-deep path, but a
        // shallow path still resolves — proving the binding read the config.
        $includes = app(IncludesParser::class)
            ->parseIncludes('author,comments.replies')
            ->getIncludes();

        $this->assertSame(['author' => []], $includes);
    }

    public function test_container_binding_is_not_shared(): void
    {
        $this->assertNotSame(app(IncludesParser::class), app(IncludesParser::class));
    }

    public function test_it_builds_a_with_array_keyed_by_path_with_per_path_filters(): void
    {
        $filtersByCall = [];

        $with = app(IncludesParser::class)
            ->parseIncludes('comments(status:published).replies(limit:5)')
            ->generateWith(function (array $filters) use (&$filtersByCall) {
                $filtersByCall[] = $filters;

                return function ($relationship) {
                    return $relationship;
                };
            });

        // Keys are the dot-notation paths, ancestors first.
        $this->assertSame(['comments', 'comments.replies'], array_keys($with));
        $this->assertContainsOnlyInstancesOf(\Closure::class, $with);

        // The factory is called once per path, in key order, with that path's filters.
        $filtersByPath = array_combine(array_keys($with), $filtersByCall);

        $this->assertSame(['status' => 'published'], $filtersByPath['comments']);
        $this->assertSame(['limit' => '5'], $filtersByPath['comments.replies']);
    }

    public function test_the_caller_closure_is_applied_during_eager_loading(): void
    {
        $this->seedData();

        $applied = [];

        $with = app(IncludesParser::class)
            ->parseIncludes('comments(status:published).replies')
            ->generateWith(function (array $filters) use (&$applied) {
                return function ($relationship) use ($filters, &$applied) {
                    // Prove Eloquent handed us a real relation and our filters.
                    $applied[] = [
                        'is_relation' => $relationship instanceof Relation,
                        'filters' => $filters,
                    ];

                    return $relationship;
                };
            });

        $posts = Post::with($with)->get();

        // Eager loading succeeded and relations are populated.
        $this->assertCount(1, $posts);
        $this->assertTrue($posts->first()->relationLoaded('comments'));
        $this->assertTrue($posts->first()->comments->first()->relationLoaded('replies'));

        // Both closures fired, each received an Eloquent relation, and the
        // "comments" level carried its parsed filters.
        $this->assertCount(2, $applied);
        $this->assertTrue($applied[0]['is_relation']);
        $this->assertTrue($applied[1]['is_relation']);
        $this->assertSame(['status' => 'published'], $applied[0]['filters']);
        $this->assertSame([], $applied[1]['filters']);
    }

    public function test_existence_check_keeps_real_relationship_chains(): void
    {
        $includes = app(IncludesParser::class)
            ->setModel(Post::class)
            ->parseIncludes('comments.replies')
            ->getIncludes();

        $this->assertSame([
            'comments' => [],
            'comments.replies' => [],
        ], $includes);
    }

    public function test_existence_check_drops_unknown_relationships_by_default(): void
    {
        $includes = app(IncludesParser::class)
            ->setModel(Post::class)
            ->parseIncludes('comments,bogus')
            ->getIncludes();

        $this->assertSame(['comments' => []], $includes);
    }

    public function test_existence_check_drops_path_when_a_nested_segment_is_unknown(): void
    {
        $includes = app(IncludesParser::class)
            ->setModel(Post::class)
            ->parseIncludes('comments.bogus')
            ->getIncludes();

        $this->assertSame([], $includes);
    }

    public function test_existence_check_accepts_a_model_instance(): void
    {
        $includes = app(IncludesParser::class)
            ->setModel(new Post)
            ->parseIncludes('comments')
            ->getIncludes();

        $this->assertSame(['comments' => []], $includes);
    }

    public function test_existence_check_throws_when_configured(): void
    {
        $this->expectException(\Firevel\Includes\Exceptions\DisallowedIncludeException::class);

        app(IncludesParser::class)
            ->setModel(Post::class)
            ->setOnDisallowed('throw')
            ->parseIncludes('bogus')
            ->getIncludes();
    }

    public function test_existence_check_accepts_segments_below_a_morph_to(): void
    {
        // The concrete model behind a MorphTo is unknown, so anything below
        // "subject" is accepted rather than rejected.
        $includes = app(IncludesParser::class)
            ->setModel(Post::class)
            ->parseIncludes('subject.anything')
            ->getIncludes();

        $this->assertSame([
            'subject' => [],
            'subject.anything' => [],
        ], $includes);
    }

    public function test_allowlist_takes_precedence_over_existence_check(): void
    {
        // "comments" is a real relation but not allowed, so it is dropped.
        // "author" is not a real relation but is allowlisted, so it survives —
        // proving the existence check is not consulted while an allowlist is set.
        $includes = app(IncludesParser::class)
            ->setModel(Post::class)
            ->setAllowedIncludes(['author'])
            ->parseIncludes('comments,author')
            ->getIncludes();

        $this->assertSame(['author' => []], $includes);
    }

    public function test_a_null_constraint_loads_the_relationship_open(): void
    {
        $this->seedData();

        // Factory: constrain when there are parameters, otherwise load open (null).
        $with = app(IncludesParser::class)
            ->parseIncludes('comments(status:published).replies')
            ->generateWith(function (array $parameters) {
                return $parameters === [] ? null : fn ($relationship) => $relationship;
            });

        // "comments" had parameters -> key => closure.
        $this->assertInstanceOf(Closure::class, $with['comments']);
        // "comments.replies" had none -> open: a bare value, not a key.
        $this->assertContains('comments.replies', $with);
        $this->assertArrayNotHasKey('comments.replies', $with);

        // The mixed open + constrained array is valid input to Eloquent.
        $post = Post::with($with)->first();
        $this->assertTrue($post->comments->first()->relationLoaded('replies'));
    }

    public function test_parameters_can_constrain_the_eager_loaded_query(): void
    {
        $this->seedData();

        // Parameters are generic; here the caller applies them as a filter.
        $post = Post::with(
            app(IncludesParser::class)
                ->parseIncludes('comments(status:published)')
                ->generateWith(fn (array $parameters) => fn ($relationship) => $relationship->filter($parameters))
        )->first();

        $this->assertCount(1, $post->comments);
        $this->assertSame('published', $post->comments->first()->status);
    }

    public function test_constraints_resolve_per_related_model_along_the_chain(): void
    {
        $this->seedData();
        $user = null;

        // The "chain of constraint types": the closure inspects the model being
        // loaded at each link and picks a policy. Comments get the default
        // (visibleBy); replies are left open.
        $with = app(IncludesParser::class)
            ->parseIncludes('comments.replies')
            ->generateWith(function (array $parameters) use ($user) {
                return function ($relationship) use ($user) {
                    if ($relationship->getRelated() instanceof Comment) {
                        return $relationship->visibleBy($user);   // default policy
                    }

                    return $relationship;                          // replies: open
                };
            });

        $post = Post::with($with)->first();

        // Only visible comments survived visibleBy(); replies loaded unconstrained.
        $this->assertCount(1, $post->comments);
        $this->assertTrue($post->comments->every->visible);
        $this->assertTrue($post->comments->first()->relationLoaded('replies'));
    }
}
