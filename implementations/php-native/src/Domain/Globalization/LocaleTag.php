<?php
declare(strict_types=1);

namespace Talyvane\Domain\Globalization;

use InvalidArgumentException;

/**
 * Structural BCP 47 language-tag validation, casing and RFC 4647-style lookup fallback.
 *
 * This class validates well-formed tags and canonical casing. It deliberately does
 * not claim IANA registry validity or apply registry alias replacements.
 */
final class LocaleTag
{
    public static function canonicalize(string $tag): string
    {
        if ($tag === '' || $tag !== trim($tag) || strlen($tag) > 35 ||
            preg_match('/^[A-Za-z0-9-]+$/D', $tag) !== 1) {
            throw new InvalidArgumentException('Locale must be a well-formed BCP 47 language tag of at most 35 ASCII characters.');
        }

        $parts = explode('-', $tag);
        if (in_array('', $parts, true)) {
            throw new InvalidArgumentException('Locale contains an empty BCP 47 subtag.');
        }

        if (strtolower($parts[0]) === 'x') {
            if (count($parts) < 2) {
                throw new InvalidArgumentException('Private-use locale tags require at least one subtag.');
            }
            foreach (array_slice($parts, 1) as $part) {
                if (strlen($part) > 8 || preg_match('/^[A-Za-z0-9]{1,8}$/D', $part) !== 1) {
                    throw new InvalidArgumentException('Private-use locale subtags are invalid.');
                }
            }
            return implode('-', array_map('strtolower', $parts));
        }

        $index = 0;
        $language = $parts[$index++];
        if (preg_match('/^[A-Za-z]{2,3}$/D', $language) === 1) {
            $canonical = [strtolower($language)];
            $extlangCount = 0;
            while ($index < count($parts) && $extlangCount < 3 &&
                preg_match('/^[A-Za-z]{3}$/D', $parts[$index]) === 1) {
                $canonical[] = strtolower($parts[$index++]);
                $extlangCount++;
            }
        } elseif (preg_match('/^(?:[A-Za-z]{4}|[A-Za-z]{5,8})$/D', $language) === 1) {
            $canonical = [strtolower($language)];
        } else {
            throw new InvalidArgumentException('Primary language subtag is invalid.');
        }

        if ($index < count($parts) && preg_match('/^[A-Za-z]{4}$/D', $parts[$index]) === 1) {
            $script = strtolower($parts[$index++]);
            $canonical[] = strtoupper($script[0]).substr($script, 1);
        }

        if ($index < count($parts) &&
            (preg_match('/^[A-Za-z]{2}$/D', $parts[$index]) === 1 ||
             preg_match('/^[0-9]{3}$/D', $parts[$index]) === 1)) {
            $region = $parts[$index++];
            $canonical[] = strtoupper($region);
        }

        $variants = [];
        while ($index < count($parts) &&
            (preg_match('/^[A-Za-z0-9]{5,8}$/D', $parts[$index]) === 1 ||
             preg_match('/^[0-9][A-Za-z0-9]{3}$/D', $parts[$index]) === 1)) {
            $variant = strtolower($parts[$index++]);
            if (isset($variants[$variant])) {
                throw new InvalidArgumentException('Locale contains a duplicate variant subtag.');
            }
            $variants[$variant] = true;
            $canonical[] = $variant;
        }

        $extensions = [];
        while ($index < count($parts) && preg_match('/^[A-Za-z0-9]$/D', $parts[$index]) === 1 &&
            strtolower($parts[$index]) !== 'x') {
            $singleton = strtolower($parts[$index++]);
            if (isset($extensions[$singleton])) {
                throw new InvalidArgumentException('Locale contains a duplicate extension singleton.');
            }
            $extensions[$singleton] = true;
            $canonical[] = $singleton;
            $extensionSubtags = 0;
            while ($index < count($parts) && preg_match('/^[A-Za-z0-9]{2,8}$/D', $parts[$index]) === 1) {
                $canonical[] = strtolower($parts[$index++]);
                $extensionSubtags++;
            }
            if ($extensionSubtags === 0) {
                throw new InvalidArgumentException('Locale extension singleton requires one or more extension subtags.');
            }
        }

        if ($index < count($parts) && strtolower($parts[$index]) === 'x') {
            $canonical[] = 'x';
            $index++;
            $privateCount = 0;
            while ($index < count($parts) && preg_match('/^[A-Za-z0-9]{1,8}$/D', $parts[$index]) === 1) {
                $canonical[] = strtolower($parts[$index++]);
                $privateCount++;
            }
            if ($privateCount === 0) {
                throw new InvalidArgumentException('Private-use locale extension requires one or more subtags.');
            }
        }

        if ($index !== count($parts)) {
            throw new InvalidArgumentException('Locale contains a subtag in an invalid BCP 47 position.');
        }

        return implode('-', $canonical);
    }

    public static function isValid(string $tag): bool
    {
        try {
            self::canonicalize($tag);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Return requested locale, progressively truncated lookup candidates, then
     * deployment-default candidates. More specific translations always win.
     *
     * @return list<string>
     */
    public static function fallbackChain(string $requested, string $default): array
    {
        $requested = self::canonicalize($requested);
        $default = self::canonicalize($default);
        $candidates = [];
        foreach ([$requested, $default] as $tag) {
            $parts = explode('-', $tag);
            while ($parts !== []) {
                $candidate = implode('-', $parts);
                if (!in_array($candidate, $candidates, true)) {
                    $candidates[] = $candidate;
                }
                array_pop($parts);
                if ($parts !== [] && strlen((string) end($parts)) === 1) {
                    array_pop($parts);
                }
            }
        }
        return $candidates;
    }
}
