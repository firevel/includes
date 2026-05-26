<?php

namespace Firevel\Includes;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Adds a withIncludes() query scope that parses a request "include" string and
 * eager-loads the requested relationships, deriving everything it needs from the
 * query's own model.
 *
 * The trait stays out of authorization/filtering/sorting: by default every
 * requested relationship is loaded "open". Override includeConstraints() on the
 * model to apply your own per-relationship policy (filtering, visibility,
 * limiting, …) — that logic lives on your model, never in this package.
 *
 * @package Firevel\Includes
 */
trait HasIncludes
{
    /**
     * Eager-load the relationships named in an "include" string, applying this
     * model's include policy.
     *
     *     Post::withIncludes($request->input('include'), $request->user())
     *         ->paginate();
     *
     * @param  string|array<mixed>|null  $include  the raw request value
     * @param  mixed  ...$context  passed through to includeConstraints() (e.g. the user)
     */
    public function scopeWithIncludes(Builder $query, string|array|null $include, mixed ...$context): Builder
    {
        if (blank($include)) {
            return $query;
        }

        $parser = app(IncludesParser::class)->setModel($query->getModel());

        $allowed = $this->includeAllowlist();

        if ($allowed !== null) {
            $parser->setAllowedIncludes($allowed);
        }

        return $query->with(
            $parser->parseIncludes($include)->generateWith($this->includeConstraints(...$context))
        );
    }

    /**
     * Resolve the gated, clean dot-notation include names for an "include"
     * string — safe to hand to a transformer layer such as Fractal, which only
     * needs names (no parameters).
     *
     *     fractal($posts, $transformer)
     *         ->parseIncludes(Post::includeNames($request->input('include')))
     *
     * @param  string|array<mixed>|null  $include
     * @return array<int, string>
     */
    public static function includeNames(string|array|null $include): array
    {
        if (blank($include)) {
            return [];
        }

        $model = app(static::class);

        $parser = app(IncludesParser::class)->setModel($model)->parseIncludes($include);

        $allowed = $model->includeAllowlist();

        if ($allowed !== null) {
            $parser->setAllowedIncludes($allowed);
        }

        return $parser->getIncludeNames();
    }

    /**
     * The allowlist of permitted include paths for this model.
     *
     * Defaults to a `$availableIncludes` array property if the model declares
     * one; return null to allow any real relationship (validated by existence).
     *
     * @return array<int, string>|null
     */
    protected function includeAllowlist(): ?array
    {
        return property_exists($this, 'availableIncludes') ? $this->availableIncludes : null;
    }

    /**
     * Build the constraint factory passed to IncludesParser::generateWith().
     *
     * Override per model to apply your own policy. The factory receives a path's
     * parameters and returns either a closure constraining that relationship, or
     * null to load it open. By default everything is loaded open.
     *
     * @param  mixed  ...$context  whatever scopeWithIncludes() was called with (e.g. the user)
     */
    protected function includeConstraints(mixed ...$context): Closure
    {
        return fn (array $parameters) => null;
    }
}
