<?php

function ggs_product_personalization_limit(array $product): int
{
    return ($product['sku'] ?? '') === 'GGS-SD-PLA-CF-BLK'
        || ($product['slug'] ?? '') === 'studio-dock-personalized-desk-organizer' ? 10 : 0;
}

function ggs_product_personalization_name(mixed $value, int $limit): ?string
{
    if (!is_string($value) || $limit < 1) return null;
    $name = preg_replace('/\A[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $value);
    return $name !== null && preg_match('/\A[^\p{Cc}]{1,' . $limit . '}\z/u', $name) === 1 ? $name : null;
}
