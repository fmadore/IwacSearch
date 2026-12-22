<?php

declare(strict_types=1);

namespace IwacSearch\Site\BlockLayout;

use Closure;
use IwacSearch\Search\FilterExpression;

/**
 * What a posted page block becomes before it is stored: the rules of
 * {@see IwacSearchBlock::onHydrate()}, over plain arrays.
 *
 * Two of them are security boundaries. The intro is printed raw on the public
 * page and page-edit rights are much broader than global admin, so an intro
 * that was not purified is stored XSS. The locked filter runs with the admin
 * key in the server-side render, so one that could escape that render's
 * public guard must keep the page from being saved. Every other field is
 * catalogue normalisation, which {@see BlockSettings} does for render() too.
 */
final class BlockHydration
{
    /** The form field an unusable locked filter is reported against. */
    public const LOCKED_FILTERS_FIELD = 'o:block[o:data][locked_filters]';

    /**
     * @param  mixed $data The block data as posted; anything but an array is
     *                     an empty block.
     * @param  Closure(string): string $purify
     * @return array{data: array<array-key, mixed>, errors: array<string, string>}
     *         The data to store, and why it must not be, by form field (msgids).
     */
    public static function sanitise(mixed $data, Closure $purify): array
    {
        $data = is_array($data) ? $data : [];
        $errors = [];

        $intro = $data['intro_html'] ?? '';
        $intro = is_scalar($intro) ? (string) $intro : '';
        $data['intro_html'] = $intro === '' ? '' : $purify($intro);
        $data[IntroHtml::PURIFIED_FLAG] = true;

        // Free text, so checked rather than normalised, and whatever the
        // scope: a preset block ignores the field, but switching it back to
        // Custom would make the stored value live.
        $locked = $data['locked_filters'] ?? '';
        $locked = is_scalar($locked) ? trim((string) $locked) : '';
        $problem = FilterExpression::problem($locked);
        if ($problem !== null) {
            $errors[self::LOCKED_FILTERS_FIELD] = $problem;
        }
        $data['locked_filters'] = $locked;

        return ['data' => BlockSettings::normalise($data), 'errors' => $errors];
    }
}
