<?php

namespace Firevel\Includes\Tests\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Comment extends Model
{
    protected $guarded = [];

    public function replies(): HasMany
    {
        return $this->hasMany(Reply::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Example scopes — NOT part of the firevel/includes package.
    |--------------------------------------------------------------------------
    |
    | The package never references visibleBy()/filter(); these only exist on
    | the test models to demonstrate how a caller's closure might apply include
    | parameters. visibleBy() stands in for the default policy; filter() shows
    | parameters being consumed.
    |
    */

    public function scopeVisibleBy($query, $user = null)
    {
        return $query->where('visible', true);
    }

    /**
     * Mirrors firevel/filterable's contract closely enough to validate
     * composition: a scalar value uses "=", an ['operator' => value] array
     * applies that operator, and the "in" operator explodes a comma-separated
     * value into a whereIn.
     */
    public function scopeFilter($query, array $filters)
    {
        foreach ($filters as $column => $value) {
            if (is_array($value)) {
                foreach ($value as $operator => $operand) {
                    $operator === 'in'
                        ? $query->whereIn($column, array_map('trim', explode(',', (string) $operand)))
                        : $query->where($column, $operator, $operand);
                }

                continue;
            }

            $query->where($column, $value);
        }

        return $query;
    }

    /**
     * Mirrors firevel/sortable: a comma-separated string of fields, "-" = desc.
     */
    public function scopeSort($query, $sortingAttributes)
    {
        foreach (explode(',', (string) $sortingAttributes) as $field) {
            $field = trim($field);

            if ($field === '') {
                continue;
            }

            $query->orderBy(ltrim($field, '-'), str_starts_with($field, '-') ? 'desc' : 'asc');
        }

        return $query;
    }
}
