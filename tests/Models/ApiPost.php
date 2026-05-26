<?php

namespace Firevel\Includes\Tests\Models;

use Closure;
use Illuminate\Support\Arr;

/**
 * Realistic consumer: routes convention-A parameters to visibleBy() + filter()
 * + sort() + limit(), exactly as a firevel/api model would once filterable,
 * sortable and visibleBy are in place. Multi-value (comma) parameters are mapped
 * to filterable's "in" operator.
 */
class ApiPost extends Post
{
    protected $table = 'posts';

    protected function includeConstraints(mixed ...$context): Closure
    {
        [$user] = $context + [null];

        return function (array $parameters) use ($user) {
            return function ($relationship) use ($parameters, $user) {
                $sort = $parameters['sort'] ?? null;
                $limit = $parameters['limit'] ?? null;

                // Map flat params to filterable's shape: a comma value becomes
                // an "in" filter, a single value stays a plain equality match.
                $filters = [];
                foreach (Arr::except($parameters, ['sort', 'limit']) as $column => $value) {
                    $filters[$column] = str_contains((string) $value, ',') ? ['in' => $value] : $value;
                }

                $relationship->visibleBy($user);

                if ($filters) {
                    $relationship->filter($filters);
                }

                if ($sort !== null) {
                    $relationship->sort($sort);
                }

                if ($limit !== null) {
                    $relationship->limit((int) $limit);
                }

                return $relationship;
            };
        };
    }
}
