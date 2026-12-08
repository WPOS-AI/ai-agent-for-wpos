<?php

declare(strict_types=1);

namespace WposSeo\Journal;

defined('ABSPATH') || exit;

use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\RobotsDirective;

/**
 * Decodes the JSON-encoded canonical `value_json` stored on a fact / state row
 * back into the PHP-native value the projection exposes.
 *
 * Mirrors the kernel fake (InMemoryStateProjector::decode): a JSON scalar/array
 * round-trips as itself; an undecodable string falls back to the raw string.
 * The one enrichment is FieldId::Robots — its array form is rehydrated into a
 * RobotsDirective so CanonicalSeoState carries the rich type adapters expect.
 */
final class ValueCodec
{
    public static function decode(?string $json, FieldId $field): mixed
    {
        if ($json === null) {
            return null;
        }

        $decoded = json_decode($json, true);
        if ($decoded === null && $json !== 'null') {
            // Not valid JSON — preserve the raw string (parity with the fake).
            return $json;
        }

        if ($field === FieldId::Robots && is_array($decoded)) {
            return RobotsDirective::fromArray($decoded);
        }

        return $decoded;
    }
}
