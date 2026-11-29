<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk\Tests;

/**
 * Locates the shared contract corpus: `sdk/contract` in the monorepo and
 * `contract` at the root of the public split repository.
 */
final class ContractCorpus
{
    public static function fixturePath(string $name): ?string
    {
        return self::find('fixtures/' . $name);
    }

    public static function baselinePath(): ?string
    {
        return self::find('baseline/operations.json');
    }

    private static function find(string $relative): ?string
    {
        $directory = __DIR__;
        while ($directory !== dirname($directory)) {
            $candidate = $directory . '/contract/' . $relative;
            if (is_file($candidate)) {
                return $candidate;
            }
            $directory = dirname($directory);
        }

        return null;
    }
}
