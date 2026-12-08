<?php

declare(strict_types=1);

namespace LinkedDataSets\Application\Service;

/**
 * Decides which linked Omeka resources must be crawled for a data dump.
 *
 * Only the top-level keys of a resource's JSON-LD are inspected:
 * - metadata properties (vocabulary terms such as schema:license): values whose
 *   type is an Omeka resource link ("resource", "resource:item", ...);
 * - a fixed whitelist of Omeka structural keys (o:media, o:item_set, ...).
 * Everything else (o:site, o:page, o:block, o:owner, nested structures,
 * uri/literal values) is never followed.
 */
final class LinkSelector
{
    /**
     * Omeka structural keys whose referenced resources belong in a dump.
     */
    private const FOLLOWED_STRUCTURAL_KEYS = [
        'o:media',
        'o:primary_media',
        'o:item',
        'o:item_set',
        'o:resource_class',
        'o:resource_template',
        'o:property',
        'o:vocabulary',
    ];

    /**
     * Structural key whose entries each reference a property via a nested o:property.
     */
    private const TEMPLATE_PROPERTY_KEY = 'o:resource_template_property';

    private string $apiPrefix;

    public function __construct(string $baseUrl)
    {
        $this->apiPrefix = rtrim($baseUrl, '/') . '/';
    }

    /**
     * @param array<mixed> $resource decoded JSON-LD of one Omeka resource
     * @return list<string> unique URIs of resources to crawl
     */
    public function select(array $resource): array
    {
        $uris = [];

        foreach ($resource as $key => $value) {
            if (!is_string($key) || !is_array($value)) {
                continue;
            }

            if ($key === self::TEMPLATE_PROPERTY_KEY) {
                foreach ($this->asList($value) as $templateProperty) {
                    if (is_array($templateProperty) && is_array($templateProperty['o:property'] ?? null)) {
                        $uris[] = $this->idOf($templateProperty['o:property']);
                    }
                }
            } elseif (in_array($key, self::FOLLOWED_STRUCTURAL_KEYS, true)) {
                foreach ($this->asList($value) as $reference) {
                    $uris[] = is_array($reference) ? $this->idOf($reference) : null;
                }
            } elseif ($this->isMetadataKey($key)) {
                foreach ($this->asList($value) as $propertyValue) {
                    if (is_array($propertyValue) && $this->isResourceValue($propertyValue)) {
                        $uris[] = $this->idOf($propertyValue);
                    }
                }
            }
        }

        $uris = array_filter($uris, fn (?string $uri): bool => $uri !== null && $this->isLocal($uri));

        return array_values(array_unique($uris));
    }

    /**
     * Vocabulary terms ("schema:license") are metadata; "@..." keywords,
     * plain keys and Omeka/module keys ("o:...", "o-module-...:...") are not.
     */
    private function isMetadataKey(string $key): bool
    {
        $colon = strpos($key, ':');
        if ($colon === false || $colon === 0 || $key[0] === '@') {
            return false;
        }
        $prefix = substr($key, 0, $colon);

        return $prefix !== 'o' && !str_starts_with($prefix, 'o-');
    }

    /**
     * @param array<mixed> $propertyValue
     */
    private function isResourceValue(array $propertyValue): bool
    {
        $type = $propertyValue['type'] ?? null;

        return is_string($type) && ($type === 'resource' || str_starts_with($type, 'resource:'));
    }

    /**
     * @param array<mixed> $reference
     */
    private function idOf(array $reference): ?string
    {
        $id = $reference['@id'] ?? null;

        return is_string($id) ? $id : null;
    }

    /**
     * A reference is either a single object or a list of objects.
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private function asList(array $value): array
    {
        return array_is_list($value) ? $value : [$value];
    }

    private function isLocal(string $uri): bool
    {
        return str_starts_with($uri, $this->apiPrefix)
            && filter_var($uri, FILTER_VALIDATE_URL) !== false;
    }
}
