<?php

namespace Firevel\Includes\Tests\Models;

use Firevel\Includes\HasIncludes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Post extends Model
{
    use HasIncludes;

    protected $guarded = [];

    public function comments(): HasMany
    {
        // Explicit foreign key so subclasses (e.g. ConstrainedPost) don't infer
        // "constrained_post_id" from the child class name.
        return $this->hasMany(Comment::class, 'post_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
