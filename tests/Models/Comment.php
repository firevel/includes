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

    public function scopeFilter($query, array $parameters)
    {
        foreach ($parameters as $column => $value) {
            $query->where($column, $value);
        }

        return $query;
    }
}
