<?php

namespace App\Support;

final class ProgramNameFormatter
{
    /**
     * Philippine academic, CHED/TESDA, credential, and Roman numeral tokens that stay uppercase.
     *
     * @var list<string>
     */
    private const array ACRONYMS = [
        'BSIT', 'BSHM', 'BSBA', 'BSCS', 'BSIS', 'BSTM', 'BSED', 'BEED',
        'ACT', 'DIT', 'DHM', 'DBM', 'DTHM',
        'IT', 'ICT', 'TESDA', 'TVET', 'CHED', 'DEPED', 'NC', 'OJT', 'PQF',
        'STEM', 'ABM', 'HUMSS', 'GAS',
        'HRM', 'HRS', 'HR', 'AI', 'QA', 'UI', 'UX',
        'I', 'II', 'III', 'IV', 'V', 'VI',
    ];

    /**
     * Minor title-case words kept lowercase when not first, last, or immediately after a major separator.
     *
     * @var list<string>
     */
    private const array MINOR_WORDS = [
        'in', 'of', 'and', 'for', 'with', 'to', 'on', 'at', 'by', 'from',
        'a', 'an', 'the', 'or', 'nor', 'per', 'as',
    ];

    /**
     * Trim, strip ASCII control characters, replace NBSP/whitespace runs with a single ASCII space.
     */
    public static function normalizeWhitespace(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $spaced = preg_replace('/[\r\n\t\x{00A0}\p{Z}]+/u', ' ', $value) ?? $value;
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $spaced) ?? $spaced;
        $collapsed = preg_replace('/ +/', ' ', $cleaned) ?? $cleaned;

        return trim($collapsed);
    }

    /**
     * Normalize an internal program code (trimmed, single-spaced, uppercase).
     */
    public static function normalizeCode(?string $value): string
    {
        return strtoupper(self::normalizeWhitespace($value));
    }

    /**
     * Case- and whitespace-folded key for duplicate program name detection.
     */
    public static function canonicalKey(?string $value): string
    {
        return mb_strtolower(self::normalizeWhitespace($value), 'UTF-8');
    }

    /**
     * True when the input contains letters and is all-lowercase or all-uppercase,
     * so on-blur auto-formatting never overwrites intentional mixed casing.
     */
    public static function looksUnformatted(string $value): bool
    {
        $normalized = self::normalizeWhitespace($value);

        if ($normalized === '' || preg_match('/\p{L}/u', $normalized) !== 1) {
            return false;
        }

        return $normalized === mb_strtolower($normalized, 'UTF-8')
            || $normalized === mb_strtoupper($normalized, 'UTF-8');
    }

    /**
     * Format a program name in formal Philippine/TESDA Academic Title Case while
     * preserving known acronyms, Roman numerals, hyphenated compounds, and minor words.
     */
    public static function formatAcademicTitle(string $value): string
    {
        $normalized = self::normalizeWhitespace($value);

        if ($normalized === '') {
            return '';
        }

        $tokens = explode(' ', $normalized);
        $lastIndex = count($tokens) - 1;
        $forceNextToken = true;
        $formattedTokens = [];

        foreach ($tokens as $index => $token) {
            $isLastToken = $index === $lastIndex;

            if (in_array($token, [':', '–', '—', '/'], true)) {
                $formattedTokens[] = $token;
                $forceNextToken = true;

                continue;
            }

            if (preg_match('/^[^\p{L}\p{N}]+$/u', $token) === 1) {
                $formattedTokens[] = $token;
                $forceNextToken = false;

                continue;
            }

            $parts = preg_split('/([-\/–—])/u', $token, -1, PREG_SPLIT_DELIM_CAPTURE);

            if (! is_array($parts)) {
                $formattedTokens[] = $token;
                $forceNextToken = false;

                continue;
            }

            $lastPartIndex = count($parts) - 1;
            $forcePart = $forceNextToken;
            $afterHyphen = false;
            $rebuilt = '';
            $endsWithMajorSeparator = false;

            foreach ($parts as $partIndex => $part) {
                if ($part === '') {
                    continue;
                }

                if (in_array($part, ['/', '–', '—'], true)) {
                    $rebuilt .= $part;
                    $forcePart = true;
                    $afterHyphen = false;

                    continue;
                }

                if ($part === '-') {
                    $rebuilt .= $part;
                    $afterHyphen = true;

                    continue;
                }

                $isLastSegment = $isLastToken && $partIndex === $lastPartIndex;
                [$formattedPart, $partEndsWithColon] = self::formatWordSegment(
                    segment: $part,
                    forceCapitalize: $forcePart,
                    afterHyphen: $afterHyphen,
                    isLastSegment: $isLastSegment,
                );

                $rebuilt .= $formattedPart;
                $forcePart = false;
                $afterHyphen = false;
                $endsWithMajorSeparator = $partEndsWithColon;
            }

            $formattedTokens[] = $rebuilt;
            $forceNextToken = $endsWithMajorSeparator;
        }

        return implode(' ', $formattedTokens);
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private static function formatWordSegment(
        string $segment,
        bool $forceCapitalize,
        bool $afterHyphen,
        bool $isLastSegment,
    ): array {
        if (preg_match('/^([^\p{L}\p{N}]*)([\p{L}\p{N}\'’]+)([^\p{L}\p{N}]*)$/u', $segment, $matches) !== 1) {
            return [$segment, str_ends_with($segment, ':')];
        }

        [, $prefix, $core, $suffix] = $matches;
        $opensGroup = $prefix !== '' && preg_match('/[("\'\[“‘]/u', $prefix) === 1;
        $mustCapitalize = $forceCapitalize || $opensGroup;
        $upperCore = mb_strtoupper($core, 'UTF-8');
        $lowerCore = mb_strtolower($core, 'UTF-8');

        if (in_array($upperCore, self::ACRONYMS, true)) {
            $formattedCore = $upperCore;
        } elseif (! $mustCapitalize && ! $isLastSegment && in_array($lowerCore, self::MINOR_WORDS, true)) {
            $formattedCore = $lowerCore;
        } elseif ($mustCapitalize || $afterHyphen || $isLastSegment || ! in_array($lowerCore, self::MINOR_WORDS, true)) {
            $formattedCore = mb_strtoupper(mb_substr($lowerCore, 0, 1, 'UTF-8'), 'UTF-8')
                .mb_substr($lowerCore, 1, null, 'UTF-8');
        } else {
            $formattedCore = $lowerCore;
        }

        return [$prefix.$formattedCore.$suffix, str_ends_with($suffix, ':')];
    }
}
