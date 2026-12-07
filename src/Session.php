<?php

namespace EpicTracking;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Session
{
    const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    const ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /**
     * Normalise a client-supplied session ID. Returns '' unless it is a valid UUID v4.
     */
    public static function sanitizeId(string $raw): string
    {
        $id = strtolower(trim($raw));
        return preg_match(self::ID_PATTERN, $id) === 1 ? $id : '';
    }

    public static function sanitizeUtm(string $raw): string
    {
        return mb_substr(trim(sanitize_text_field($raw)), 0, 255);
    }
}
