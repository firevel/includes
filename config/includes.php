<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Maximum nesting depth
    |--------------------------------------------------------------------------
    |
    | The deepest dot-notation relationship path the parser will accept,
    | counted in segments. For example "comments.replies" has a depth of 2.
    | Requested paths deeper than this are handled per "on_disallowed" below.
    |
    */

    'max_depth' => 5,

    /*
    |--------------------------------------------------------------------------
    | Behaviour for disallowed includes
    |--------------------------------------------------------------------------
    |
    | Controls what happens when a requested include is rejected either by
    | the allowlist (see IncludesParser::setAllowedIncludes()) or by the
    | "max_depth" limit above.
    |
    | Supported: "ignore" (silently drop the path), "throw" (raise a
    | Firevel\Includes\Exceptions\DisallowedIncludeException).
    |
    */

    'on_disallowed' => 'ignore',

];
