<?php

declare(strict_types=1);

namespace IwacSearch\Search;

/**
 * What every public search is held to besides `is_public:=true`: embedded in
 * each scoped key, where a request cannot override it, and spread into each
 * server-side render, which runs with the admin key.
 *
 * `filter_curated_hits` belongs with the privacy filter, not with the display
 * bounds: Typesense applies `filter_by` to curated and pinned hits only when
 * it is true, so without it the key's `is_public:=true` would not cover a
 * search's whole result list.
 */
final class PublicSearchPolicy
{
    /** @return array<string, mixed> */
    public static function parameters(): array
    {
        return [
            'exclude_fields' => 'ocr_text,toc_txt,embedding',
            'highlight_full_fields' => 'title_txt',
            'snippet_threshold' => 30,
            'highlight_affix_num_tokens' => 8,
            'filter_curated_hits' => true,
        ];
    }
}
