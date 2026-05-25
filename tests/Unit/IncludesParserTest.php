<?php

namespace Firevel\Includes\Tests\Unit;

use Firevel\Includes\Exceptions\DisallowedIncludeException;
use Firevel\Includes\IncludesParser;
use PHPUnit\Framework\TestCase;

/**
 * Pure grammar tests for IncludesParser. No database or Laravel app required:
 * the parser is constructed directly and asserted via getIncludes().
 */
class IncludesParserTest extends TestCase
{
    protected function parser(int $maxDepth = 5, string $onDisallowed = 'ignore'): IncludesParser
    {
        return new IncludesParser($maxDepth, $onDisallowed);
    }

    public function test_it_parses_a_simple_comma_separated_list(): void
    {
        $includes = $this->parser()->parseIncludes('author,comments')->getIncludes();

        $this->assertSame(['author' => [], 'comments' => []], $includes);
    }

    public function test_it_expands_nested_paths_into_each_level(): void
    {
        $includes = $this->parser()->parseIncludes('comments.replies,comments.author')->getIncludes();

        $this->assertSame([
            'comments' => [],
            'comments.replies' => [],
            'comments.author' => [],
        ], $includes);
    }

    public function test_it_parses_pipe_separated_parameters_into_the_owning_path(): void
    {
        $includes = $this->parser()->parseIncludes('comments(status:published|limit:5)')->getIncludes();

        $this->assertSame([
            'comments' => ['status' => 'published', 'limit' => '5'],
        ], $includes);
    }

    public function test_a_parameter_value_may_contain_commas_for_multiple_values(): void
    {
        // Comma is NOT a separator inside parentheses; it stays in the value so
        // the caller can split it (e.g. whereIn). Pipe separates parameters.
        $includes = $this->parser()
            ->parseIncludes('comments(status:active,pending|limit:5)')
            ->getIncludes();

        $this->assertSame([
            'comments' => ['status' => 'active,pending', 'limit' => '5'],
        ], $includes);
    }

    public function test_each_segment_carries_its_own_filters(): void
    {
        $includes = $this->parser()
            ->parseIncludes('comments(status:published).replies(limit:5)')
            ->getIncludes();

        $this->assertSame([
            'comments' => ['status' => 'published'],
            'comments.replies' => ['limit' => '5'],
        ], $includes);
    }

    public function test_it_splits_filter_values_on_the_first_colon_only(): void
    {
        $includes = $this->parser()->parseIncludes('comments(sort:created:desc)')->getIncludes();

        $this->assertSame(['comments' => ['sort' => 'created:desc']], $includes);
    }

    public function test_a_filter_value_may_contain_a_dot(): void
    {
        $includes = $this->parser()->parseIncludes('comments(after:2020.01.01)')->getIncludes();

        $this->assertSame(['comments' => ['after' => '2020.01.01']], $includes);
    }

    public function test_a_bare_filter_token_is_a_boolean_flag(): void
    {
        $includes = $this->parser()->parseIncludes('comments(featured)')->getIncludes();

        $this->assertSame(['comments' => ['featured' => true]], $includes);
    }

    public function test_an_empty_filter_group_yields_no_filters(): void
    {
        $includes = $this->parser()->parseIncludes('comments()')->getIncludes();

        $this->assertSame(['comments' => []], $includes);
    }

    public function test_it_trims_whitespace_around_paths_and_filters(): void
    {
        $includes = $this->parser()
            ->parseIncludes(' author , comments( status : published ) ')
            ->getIncludes();

        $this->assertSame([
            'author' => [],
            'comments' => ['status' => 'published'],
        ], $includes);
    }

    public function test_it_ignores_empty_segments(): void
    {
        $includes = $this->parser()->parseIncludes('author,,comments,')->getIncludes();

        $this->assertSame(['author' => [], 'comments' => []], $includes);

        $collapsed = $this->parser()->parseIncludes('comments..replies')->getIncludes();

        $this->assertSame(['comments' => [], 'comments.replies' => []], $collapsed);
    }

    public function test_it_dedupes_paths_and_merges_filters_with_later_wins(): void
    {
        $includes = $this->parser()
            ->parseIncludes('comments(a:1),comments(b:2),comments(a:overridden)')
            ->getIncludes();

        $this->assertSame([
            'comments' => ['a' => 'overridden', 'b' => '2'],
        ], $includes);
    }

    public function test_it_accepts_an_array_of_paths(): void
    {
        $includes = $this->parser()
            ->parseIncludes(['author', 'comments.replies'])
            ->getIncludes();

        $this->assertSame([
            'author' => [],
            'comments' => [],
            'comments.replies' => [],
        ], $includes);
    }

    public function test_it_returns_an_empty_array_for_empty_input(): void
    {
        $this->assertSame([], $this->parser()->parseIncludes('')->getIncludes());
        $this->assertSame([], $this->parser()->parseIncludes('  ')->getIncludes());
        $this->assertSame([], $this->parser()->parseIncludes([])->getIncludes());
    }

    public function test_it_passes_relationship_names_through_verbatim(): void
    {
        // Decision #12: names are not camelCased.
        $includes = $this->parser()->parseIncludes('comment_replies')->getIncludes();

        $this->assertSame(['comment_replies' => []], $includes);
    }

    public function test_allowlist_silently_drops_disallowed_paths_by_default(): void
    {
        $includes = $this->parser()
            ->setAllowedIncludes(['comments', 'comments.replies'])
            ->parseIncludes('author,comments.replies')
            ->getIncludes();

        $this->assertSame([
            'comments' => [],
            'comments.replies' => [],
        ], $includes);
    }

    public function test_allowlist_implicitly_permits_expanded_ancestors(): void
    {
        // "comments" is not listed, but it is created by expanding the allowed
        // "comments.replies" path, so it survives.
        $includes = $this->parser()
            ->setAllowedIncludes(['comments.replies'])
            ->parseIncludes('comments.replies')
            ->getIncludes();

        $this->assertSame([
            'comments' => [],
            'comments.replies' => [],
        ], $includes);
    }

    public function test_allowlist_throws_when_configured_to_throw(): void
    {
        $this->expectException(DisallowedIncludeException::class);

        $this->parser(maxDepth: 5, onDisallowed: 'throw')
            ->setAllowedIncludes(['comments'])
            ->parseIncludes('author')
            ->getIncludes();
    }

    public function test_allowlist_order_does_not_matter(): void
    {
        // setAllowedIncludes after parseIncludes still gates, because gating is lazy.
        $includes = $this->parser()
            ->parseIncludes('author,comments')
            ->setAllowedIncludes(['comments'])
            ->getIncludes();

        $this->assertSame(['comments' => []], $includes);
    }

    public function test_depth_limit_drops_paths_that_are_too_deep(): void
    {
        $includes = $this->parser(maxDepth: 2)
            ->parseIncludes('comments.replies.author')
            ->getIncludes();

        $this->assertSame([], $includes);
    }

    public function test_depth_limit_allows_paths_at_the_limit(): void
    {
        $includes = $this->parser(maxDepth: 2)
            ->parseIncludes('comments.replies')
            ->getIncludes();

        $this->assertSame([
            'comments' => [],
            'comments.replies' => [],
        ], $includes);
    }

    public function test_depth_limit_throws_when_configured_to_throw(): void
    {
        $this->expectException(DisallowedIncludeException::class);

        $this->parser(maxDepth: 1, onDisallowed: 'throw')
            ->parseIncludes('comments.replies')
            ->getIncludes();
    }

    public function test_malformed_input_is_tolerated_rather_than_fatal(): void
    {
        // Unbalanced parens and stray separators must not throw.
        $includes = $this->parser()->parseIncludes('comments(status:published,,')->getIncludes();

        $this->assertIsArray($includes);

        // A balanced group amid the noise still parses cleanly.
        $clean = $this->parser()->parseIncludes('comments(status:published),  ,')->getIncludes();

        $this->assertSame(['comments' => ['status' => 'published']], $clean);
    }
}
