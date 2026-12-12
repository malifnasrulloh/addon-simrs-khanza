<?php

declare(strict_types=1);

/**
 * BundleReferenceRegistry — resolves cross-resource references inside a FHIR
 * transaction Bundle by per-instance business keys (CLI counterpart to
 * SatusehatPanel\Util\ReferenceRegistry).
 */
final class BundleReferenceRegistry
{
    /** @var array<string, list<array{uuid:string, keys:array, keyHash:string}>> */
    private array $entries = [];

    /** @var array<string, string> "{resourceType}|{localKey}" => uuid */
    private array $byLocalKey = [];

    private array $unresolved = [];

    public function register(string $resourceType, string $uuid, array $persistKeys = [], string $localKey = ''): void
    {
        $norm = self::normalizeKeys($persistKeys);
        $this->entries[$resourceType][] = [
            'uuid'    => $uuid,
            'keys'    => $norm,
            'keyHash' => self::hashKeys($norm),
        ];
        if ($localKey !== '') {
            $this->byLocalKey[$resourceType . '|' . $localKey] = $uuid;
        }
    }

    public function resolveLocalKey(string $resourceType, string $localKey): ?string
    {
        return $this->byLocalKey[$resourceType . '|' . $localKey] ?? null;
    }

    public function count(string $resourceType): int
    {
        return count($this->entries[$resourceType] ?? []);
    }

    public function hasUuid(string $uuid): bool
    {
        foreach ($this->entries as $entries) {
            foreach ($entries as $entry) {
                if ($entry['uuid'] === $uuid) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<string, list<string>> */
    public function uuidsByType(): array
    {
        $out = [];
        foreach ($this->entries as $type => $entries) {
            $out[$type] = array_column($entries, 'uuid');
        }
        return $out;
    }

    public function resolve(string $resourceType, array $contextKeys): ?string
    {
        if (empty($this->entries[$resourceType])) {
            return null;
        }
        if (count($this->entries[$resourceType]) === 1) {
            return $this->entries[$resourceType][0]['uuid'];
        }

        $ctx = self::normalizeKeys($contextKeys);
        $ctxHash = self::hashKeys($ctx);
        foreach ($this->entries[$resourceType] as $entry) {
            if ($entry['keyHash'] === $ctxHash) {
                return $entry['uuid'];
            }
        }

        $candidates = [];
        foreach ($this->entries[$resourceType] as $entry) {
            if (!empty($entry['keys']) && self::subsetMatches($entry['keys'], $ctx)) {
                $candidates[] = $entry['uuid'];
            }
        }
        if (count($candidates) === 1) {
            return $candidates[0];
        }

        $this->unresolved[] = [
            'type'        => $resourceType,
            'contextKeys' => $ctx,
        ];
        return null;
    }

    /** @return array<int, array{type:string, contextKeys:array}> */
    public function unresolved(): array
    {
        return $this->unresolved;
    }

    private static function subsetMatches(array $entryKeys, array $contextKeys): bool
    {
        $shared = false;
        foreach ($contextKeys as $k => $v) {
            if (!array_key_exists($k, $entryKeys)) {
                continue;
            }
            $shared = true;
            if ($entryKeys[$k] !== $v) {
                return false;
            }
        }
        return $shared;
    }

    private static function normalizeKeys(array $keys): array
    {
        $out = [];
        foreach ($keys as $k => $v) {
            $out[(string) $k] = (string) ($v ?? '');
        }
        return $out;
    }

    public static function hashKeys(array $keys): string
    {
        ksort($keys);
        return hash('sha256', (string) json_encode($keys));
    }
}
