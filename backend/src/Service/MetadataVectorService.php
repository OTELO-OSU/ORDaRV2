<?php

namespace App\Service;

/**
 * Service for handling metadata and vector operations, including converting metadata to text and ensuring vector dimensions.
 * 
 * Methods:
 * - metadataToText(array $metadata): string    : Converts structured metadata into a plain text representation suitable for embedding.
 * - ensureDimensions(?array $vector): array    : Ensures that a given vector has the correct dimensions, normalizing it if necessary.
 * - defaultVector(): array                     : Returns a default vector with the correct dimensions.
 * 
 * This service provides methods to:
 * - Convert structured metadata into a plain text representation suitable for embedding.
 * - Ensure that a given vector has the correct dimensions, normalizing it if necessary.
 */
class MetadataVectorService
{
    private const DIMENSIONS = 384;

    public function metadataToText(array $metadata): string
    {
        $parts = [];
        $usedKeys = ['title', 'subtitle', 'description', 'category', 'sampleType', 'keywords']; // Prioritize these keys for embedding

        
        foreach ($metadata as $key => $value) {
            if ($value === null || $value === '' || !(in_array($key, $usedKeys))) {
                continue;
            }
            
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_array($item)) {
                        foreach ($item as $itemValue) {
                            if (is_scalar($itemValue) && $itemValue !== '') {
                                $parts[] = (string) $itemValue;
                            }
                        }
                    } elseif (is_scalar($item) && $item !== '') {
                        $parts[] = (string) $item;
                    }
                }
            } elseif (is_scalar($value)) {
                $parts[] = (string) $value;
            }
        }
        
        $text = implode(' ', array_filter(array_map('trim', $parts)));
        return $text ?: 'dataset';
    }

    public function ensureDimensions(?array $vector): array
    {
        if (!is_array($vector) || count($vector) !== self::DIMENSIONS) {
            return $this->defaultVector();
        }

        $normalized = array_map(static fn($v) => is_numeric($v) ? (float) $v : 0.0, $vector);
        $magnitudeSquared = 0.0;
        foreach ($normalized as $value) {
            $magnitudeSquared += $value * $value;
        }

        if ($magnitudeSquared <= 0.0) {
            return $this->defaultVector();
        }

        return $normalized;
    }

    public function defaultVector(): array
    {
        $vector = array_fill(0, self::DIMENSIONS, 0.0);
        $vector[0] = 1.0;
        return $vector;
    }
}