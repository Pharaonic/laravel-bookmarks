<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Laravel Bookmarks messages
    |--------------------------------------------------------------------------
    |
    | The messages of the exceptions the package throws. Override them in
    | lang/vendor/bookmarks/{locale}/messages.php.
    |
    */

    'side_bookmarker' => 'bookmarker',
    'side_bookmarkable' => 'bookmarkable',

    'invalid_model_setting' => 'The pharaonic.bookmarks.model setting must name :expected or a subclass of it, not [:given].',
    'unsaved_model' => 'The :side [:model] is not saved: save it before it bookmarks or is bookmarked.',
    'missing_key' => 'The :side [:model] has no usable primary key.',
    'key_too_long' => 'The key of the :side [:model] is :length characters long; the bookmarks table stores keys of up to :max characters.',
    'type_too_long' => 'The morph type of the :side [:model] is :length characters long; the bookmarks table stores types of up to :max characters. Register a shorter alias with Relation::morphMap().',
    'deleted_while_writing' => 'The bookmark was deleted while it was being written, :attempts times in a row. Try again.',
    'save_cancelled_created' => 'A model event cancelled saving the bookmark, so it was not created.',
    'save_cancelled_updated' => 'A model event cancelled saving the bookmark, so it was not updated.',
    'table_exists' => 'The [:table] table already exists, so pharaonic/laravel-bookmarks cannot create it. Set pharaonic.bookmarks.table to another name, or move the existing table out of the way.',

    'meta_null' => 'Bookmark metadata cannot be null: assign [] to store the empty object {}.',
    'meta_list' => 'Bookmark metadata must be a JSON object, not a list: pass an array with string keys, a stdClass, or a BookmarkMeta.',
    'meta_not_object' => 'Bookmark metadata must be a JSON object: pass an array with string keys, a stdClass, or a BookmarkMeta, not :type.',
    'meta_contains_itself' => 'Bookmark metadata cannot contain itself (at :path).',
    'meta_nul_key' => 'Bookmark metadata keys cannot start with a NUL byte (at :path).',
    'meta_too_deep' => 'Bookmark metadata is nested deeper than :depth levels (at :path).',
    'meta_not_finite' => 'JSON cannot store NAN or INF (at :path).',
    'meta_invalid_utf8' => 'Bookmark metadata must be valid UTF-8 (at :path).',
    'meta_invalid_value' => 'Bookmark metadata can only hold JSON values: strings, numbers, booleans, null, lists, and objects (arrays with string keys, stdClass, or BookmarkMeta), not :type (at :path).',
    'meta_read_only_set' => 'Bookmark metadata is read-only, so [:key] cannot be set. Pass the whole new metadata to bookmark(), or assign the bookmark\'s meta attribute.',
    'meta_read_only_unset' => 'Bookmark metadata is read-only, so [:key] cannot be unset. Pass the whole new metadata to bookmark(), or assign the bookmark\'s meta attribute.',

    'stored_not_string' => 'The stored bookmark metadata is :type, not a JSON object.',
    'stored_invalid_json' => 'The stored bookmark metadata is not valid JSON: :error.',
    'stored_list' => 'The stored bookmark metadata is a JSON list, not a JSON object.',
    'stored_scalar' => 'The stored bookmark metadata is a JSON :type, not a JSON object.',
    'stored_corrupt' => 'The meta column of bookmark [:key] in the [:table] table holds :value, not a JSON object. Repair the row, or assign new metadata to replace it.',
    'stored_corrupt_invalid' => 'an invalid value (:reason)',

];
