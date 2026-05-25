<?php

namespace Firevel\Includes\Tests\Models;

use Closure;
use Illuminate\Support\Arr;

/**
 * Example of a model that opts into an allowlist and a custom include policy.
 * The policy here uses only native Eloquent (where / limit) so the test models
 * stay free of any filter()/visibleBy() dependency — a real app would route to
 * its own scopes instead.
 */
class ConstrainedPost extends Post
{
    protected $table = 'posts';

    protected $availableIncludes = ['comments', 'comments.replies'];

    protected function includeConstraints(mixed ...$context): Closure
    {
        return function (array $parameters) {
            return function ($relationship) use ($parameters) {
                $limit = $parameters['limit'] ?? null;
                $filters = Arr::except($parameters, ['sort', 'limit']);

                if ($filters) {
                    $relationship->where($filters);
                }

                if ($limit !== null) {
                    $relationship->limit((int) $limit);
                }

                return $relationship;
            };
        };
    }
}
