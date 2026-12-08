<?php

declare(strict_types=1);

namespace CiviKitchen\Toolbelt\Version;

/**
 * SemVer 2.0 precedence (semver.org §11) with one deliberate deviation:
 * alphanumeric pre-release identifiers compare in natural order, so an
 * embedded counter keeps counting past nine (`alpha9` < `alpha9.1` <
 * `alpha10`). Pure ASCII order would read `alpha10` below `alpha9`, because
 * the `1` of `10` sorts before the `9`. That breaks the dotted-free release
 * series people actually write, and it disagrees with composer/semver, the
 * resolver CiviCRM installs through, which orders `alpha10` above `alpha9`.
 * Identifiers without digit runs (`alpha`, `beta`, `rc`) are unaffected, so
 * the §11 example chain still holds. version_compare() is not the fallback:
 * it reads `1.0.0-rc` equal to `1.0.0rc` and collapses `.` separators the
 * spec keeps.
 */
final class SemVer
{
    private const PATTERN = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)'
        . '(?:-((?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*))?'
        . '(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/';

    public static function valid(string $version): bool
    {
        return preg_match(self::PATTERN, $version) === 1;
    }

    /** <0, 0 or >0 as $a is below, equal to or above $b. Both must be valid(). */
    public static function compare(string $a, string $b): int
    {
        preg_match(self::PATTERN, $a, $left);
        preg_match(self::PATTERN, $b, $right);
        for ($i = 1; $i <= 3; $i++) {
            $order = self::compareNumeric($left[$i], $right[$i]);
            if ($order !== 0) {
                return $order;
            }
        }

        $leftPre = $left[4] ?? '';
        $rightPre = $right[4] ?? '';
        if ($leftPre === '' || $rightPre === '') {
            // A release outranks its own pre-releases.
            return ($leftPre === '' ? 1 : 0) - ($rightPre === '' ? 1 : 0);
        }

        $leftIds = explode('.', $leftPre);
        $rightIds = explode('.', $rightPre);
        foreach ($leftIds as $index => $id) {
            if (!isset($rightIds[$index])) {
                return 1;
            }
            $order = self::compareIdentifier($id, $rightIds[$index]);
            if ($order !== 0) {
                return $order;
            }
        }

        return count($leftIds) <=> count($rightIds);
    }

    private static function compareIdentifier(string $a, string $b): int
    {
        $aNumeric = ctype_digit($a);
        $bNumeric = ctype_digit($b);
        if ($aNumeric && $bNumeric) {
            return self::compareNumeric($a, $b);
        }
        if ($aNumeric !== $bNumeric) {
            // Numeric identifiers rank below alphanumeric ones.
            return $aNumeric ? -1 : 1;
        }

        return self::compareNatural($a, $b);
    }

    /**
     * Natural order: walk both strings, compare digit runs by value (leading
     * zeros dropped) and single characters otherwise. A digit run where the
     * other string has a character sorts below it; a string that runs out
     * first is below; equal values spelled differently fall back to ASCII.
     */
    private static function compareNatural(string $a, string $b): int
    {
        $lengthA = strlen($a);
        $lengthB = strlen($b);
        $i = 0;
        $j = 0;
        while ($i < $lengthA && $j < $lengthB) {
            $aDigit = ctype_digit($a[$i]);
            $bDigit = ctype_digit($b[$j]);
            if ($aDigit !== $bDigit) {
                return $aDigit ? -1 : 1;
            }
            if ($aDigit) {
                $endA = self::digitRunEnd($a, $i);
                $endB = self::digitRunEnd($b, $j);
                $order = self::compareNumeric(
                    ltrim(substr($a, $i, $endA - $i), '0'),
                    ltrim(substr($b, $j, $endB - $j), '0')
                );
                if ($order !== 0) {
                    return $order;
                }
                $i = $endA;
                $j = $endB;
            } else {
                if ($a[$i] !== $b[$j]) {
                    return strcmp($a[$i], $b[$j]) <=> 0;
                }
                $i++;
                $j++;
            }
        }

        return (($lengthA - $i) <=> ($lengthB - $j)) ?: strcmp($a, $b) <=> 0;
    }

    private static function digitRunEnd(string $s, int $start): int
    {
        $length = strlen($s);
        $i = $start;
        while ($i < $length && ctype_digit($s[$i])) {
            $i++;
        }
        return $i;
    }

    /** Digit strings without leading zeros, of any length: longer is larger. */
    private static function compareNumeric(string $a, string $b): int
    {
        return [strlen($a), $a] <=> [strlen($b), $b];
    }
}
