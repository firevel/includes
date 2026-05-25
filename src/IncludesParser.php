<?php

namespace Firevel\Includes;

use Closure;
use Firevel\Includes\Exceptions\DisallowedIncludeException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Throwable;

/**
 * Parses a query-string "include" parameter (JSON:API-style relationship
 * loading) into an array suitable for Eloquent's with().
 *
 * Each include path may carry parameters — pipe-separated "key:value" pairs in
 * parentheses, e.g. "comments(status:published|limit:5)". The parser is
 * agnostic about what those parameters mean: it simply hands each path's
 * parameters to a caller-supplied factory, which returns the eager-load
 * constraint closure for that relationship (or null to load it "open").
 * Filters are the typical use of the parameters, but they could drive anything.
 *
 * The parser deliberately knows nothing about authorization, visibleBy(),
 * filter() or MorphTo *constraints*: all of that lives in the caller's closure.
 *
 * Requested paths are gated, in order of precedence:
 *   1. the maximum nesting depth (always enforced);
 *   2. an allowlist, if one was set via setAllowedIncludes();
 *   3. otherwise, relationship existence on a model, if one was set via
 *      setModel(). With neither an allowlist nor a model, every path passes.
 *
 * @package Firevel\Includes
 */
class IncludesParser
{
    /**
     * Parsed include paths. Each entry is an ordered list of segments, and
     * each segment is ['name' => string, 'parameters' => array<string, mixed>].
     *
     * @var array<int, array<int, array{name: string, parameters: array<string, mixed>}>>
     */
    protected array $parsed = [];

    /**
     * Allowlist of permitted full (dot-notation) include paths. Null means no
     * allowlist gate is applied and every requested path is permitted.
     *
     * @var array<int, string>|null
     */
    protected ?array $allowed = null;

    /**
     * Root model used to validate that requested relationships actually exist,
     * when no allowlist is set. Null disables relationship-existence validation.
     */
    protected ?Model $model = null;

    /**
     * @param  int  $maxDepth  Maximum number of segments allowed in a path.
     * @param  string  $onDisallowed  "ignore" to silently drop, "throw" to raise.
     */
    public function __construct(
        protected int $maxDepth = 5,
        protected string $onDisallowed = 'ignore',
    ) {
    }

    /**
     * Restrict accepted includes to an allowlist of full dot-notation paths.
     *
     * The allowlist is checked against the path the client requested, before
     * nested expansion. Ancestors created by expanding an allowed nested path
     * (e.g. "comments" for "comments.replies") are implicitly permitted.
     *
     * @param  array<int, string>  $allowed
     */
    public function setAllowedIncludes(array $allowed): self
    {
        $this->allowed = array_values($allowed);

        return $this;
    }

    /**
     * Validate requested includes against a model's actual relationships.
     *
     * Only consulted when no allowlist is set (an allowlist takes precedence).
     * Each segment of a requested path must resolve to a real Eloquent relation
     * on the model at that level of the chain; otherwise the path is rejected
     * per the "on_disallowed" behaviour. Once a chain reaches a polymorphic
     * MorphTo relation the concrete related model is unknown, so any deeper
     * segments are accepted rather than rejected.
     *
     * @param  Model|class-string<Model>  $model
     */
    public function setModel(Model|string $model): self
    {
        $this->model = is_string($model) ? new $model : $model;

        return $this;
    }

    /**
     * Override the maximum nesting depth.
     */
    public function setMaxDepth(int $maxDepth): self
    {
        $this->maxDepth = $maxDepth;

        return $this;
    }

    /**
     * Override the disallowed-include behaviour ("ignore" or "throw").
     */
    public function setOnDisallowed(string $onDisallowed): self
    {
        $this->onDisallowed = $onDisallowed;

        return $this;
    }

    /**
     * Parse and store an include parameter.
     *
     * Accepts the raw string from the request (e.g. "comments(status:published).replies")
     * or an array of such path strings. Parsing is pure: gating (allowlist /
     * depth) is applied lazily when the with() map is assembled, so the order
     * of setAllowedIncludes() relative to this call does not matter.
     *
     * The array form comes straight from request input, so its elements are not
     * trusted to be strings; non-string elements are skipped.
     *
     * @param  string|array<mixed>  $include
     */
    public function parseIncludes(string|array $include): self
    {
        $this->parsed = [];

        $chunks = is_array($include) ? $include : [$include];

        foreach ($chunks as $chunk) {
            if (! is_string($chunk)) {
                continue;
            }

            foreach ($this->splitOutsideParens($chunk, ',') as $pathString) {
                if (trim($pathString) === '') {
                    continue;
                }

                $segments = $this->parsePath($pathString);

                if ($segments !== []) {
                    $this->parsed[] = $segments;
                }
            }
        }

        return $this;
    }

    /**
     * Resolve the parsed includes into the eager-load map [dotPath => parameters].
     *
     * Applies the depth, allowlist and relationship-existence gates, expands
     * nested paths so each level is present (ancestors first), and dedupes paths
     * by merging their parameters (later occurrence wins on a key conflict).
     *
     * @return array<string, array<string, mixed>>
     */
    public function getIncludes(): array
    {
        $map = [];

        foreach ($this->parsed as $segments) {
            $path = implode('.', array_map(fn ($segment) => $segment['name'], $segments));

            if (count($segments) > $this->maxDepth) {
                $this->reject("Include [{$path}] exceeds the maximum nesting depth of {$this->maxDepth}.");

                continue;
            }

            if ($this->allowed !== null) {
                if (! in_array($path, $this->allowed, true)) {
                    $this->reject("Include [{$path}] is not an allowed relationship.");

                    continue;
                }
            } elseif ($this->model !== null && ! $this->relationshipExists($segments)) {
                $this->reject("Include [{$path}] is not a valid relationship on [" . $this->model::class . '].');

                continue;
            }

            $prefix = [];

            foreach ($segments as $segment) {
                $prefix[] = $segment['name'];
                $key = implode('.', $prefix);
                $map[$key] = array_merge($map[$key] ?? [], $segment['parameters']);
            }
        }

        return $map;
    }

    /**
     * The resolved, gated include paths as plain dot-notation names (no
     * parameters). Useful for handing to a transformer layer (e.g. Fractal)
     * that only needs the relationship names.
     *
     * @return array<int, string>
     */
    public function getIncludeNames(): array
    {
        return array_keys($this->getIncludes());
    }

    /**
     * Assemble the with() array from the parsed includes.
     *
     * For each resolved include path the parser calls $constraintFactory($parameters),
     * where $parameters are the parameters parsed for THAT path (an empty array
     * when none were given). The factory returns either:
     *
     *   - a Closure — used as the eager-load constraint for that relationship
     *     ([path => closure]); Eloquent invokes it with the relation/query; or
     *   - null — the relationship is loaded "open": added as a bare with() entry
     *     with no constraint applied.
     *
     * The $parameters are arbitrary key/value pairs from the include string; what
     * they mean is entirely up to the factory (filtering is the typical case).
     *
     * @param  Closure  $constraintFactory  fn(array $parameters): ?Closure
     * @return array<int|string, string|Closure>
     */
    public function generateWith(Closure $constraintFactory): array
    {
        $with = [];

        foreach ($this->getIncludes() as $path => $parameters) {
            $constraint = $constraintFactory($parameters);

            if ($constraint instanceof Closure) {
                $with[$path] = $constraint;
            } else {
                // Null (or anything non-closure): load the relationship open.
                $with[] = $path;
            }
        }

        return $with;
    }

    /**
     * Reject a disallowed include according to the configured behaviour.
     *
     * @throws DisallowedIncludeException when on_disallowed is "throw".
     */
    protected function reject(string $message): void
    {
        if ($this->onDisallowed === 'throw') {
            throw new DisallowedIncludeException($message);
        }
    }

    /**
     * Walk a requested path's segments against the configured model, verifying
     * each is a real Eloquent relation on the model at that level of the chain.
     *
     * @param  array<int, array{name: string, parameters: array<string, mixed>}>  $segments
     */
    protected function relationshipExists(array $segments): bool
    {
        $model = $this->model;

        if ($model === null) {
            return true;
        }

        foreach ($segments as $segment) {
            $name = $segment['name'];

            if (! method_exists($model, $name)) {
                return false;
            }

            try {
                $relation = $model->{$name}();
            } catch (Throwable) {
                return false;
            }

            if (! $relation instanceof Relation) {
                return false;
            }

            // Polymorphic: the concrete related model is unknown, so deeper
            // segments cannot be verified here. Accept the remainder.
            if ($relation instanceof MorphTo) {
                return true;
            }

            $model = $relation->getRelated();
        }

        return true;
    }

    /**
     * Parse a single path string into its ordered segments.
     *
     * @return array<int, array{name: string, parameters: array<string, mixed>}>
     */
    protected function parsePath(string $path): array
    {
        $segments = [];

        foreach ($this->splitOutsideParens($path, '.') as $segmentString) {
            $segment = $this->parseSegment($segmentString);

            if ($segment['name'] !== '') {
                $segments[] = $segment;
            }
        }

        return $segments;
    }

    /**
     * Parse a single "name" or "name(parameters)" segment.
     *
     * @return array{name: string, parameters: array<string, mixed>}
     */
    protected function parseSegment(string $segment): array
    {
        $segment = trim($segment);

        if (preg_match('/^(?<name>[^()]+)\((?<parameters>.*)\)$/s', $segment, $matches)) {
            return [
                'name' => trim($matches['name']),
                'parameters' => $this->parseParameters($matches['parameters']),
            ];
        }

        return ['name' => $segment, 'parameters' => []];
    }

    /**
     * Parse the body of a "(...)" group into key/value parameters.
     *
     * Pairs are pipe-separated ("|"); each pair is "key:value" (split on the
     * first colon only, so values may contain colons). A value may freely
     * contain commas — the common multi-value convention (e.g. "status:a,b"),
     * which the caller can split downstream — but not a pipe. A bare token with
     * no colon is treated as a boolean flag (key => true). Values are returned
     * as trimmed strings; the caller is responsible for any further casting.
     *
     * @return array<string, mixed>
     */
    protected function parseParameters(string $body): array
    {
        $parameters = [];

        foreach ($this->splitOutsideParens($body, '|') as $pair) {
            $pair = trim($pair);

            if ($pair === '') {
                continue;
            }

            if (str_contains($pair, ':')) {
                [$key, $value] = explode(':', $pair, 2);
                $key = trim($key);

                if ($key === '') {
                    continue;
                }

                $parameters[$key] = trim($value);

                continue;
            }

            $parameters[$pair] = true;
        }

        return $parameters;
    }

    /**
     * Split a string on a single-character delimiter, ignoring any delimiter
     * that falls inside parentheses. This lets parameter values safely contain
     * the path separator (".") and keeps the list separator top-level only.
     *
     * @return array<int, string>
     */
    protected function splitOutsideParens(string $input, string $delimiter): array
    {
        $segments = [];
        $buffer = '';
        $depth = 0;
        $length = strlen($input);

        for ($i = 0; $i < $length; $i++) {
            $char = $input[$i];

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = max(0, $depth - 1);
            }

            if ($char === $delimiter && $depth === 0) {
                $segments[] = $buffer;
                $buffer = '';

                continue;
            }

            $buffer .= $char;
        }

        $segments[] = $buffer;

        return $segments;
    }
}
