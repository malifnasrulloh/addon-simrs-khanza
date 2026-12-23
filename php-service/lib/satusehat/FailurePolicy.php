<?php

declare(strict_types=1);

/**
 * FailurePolicy — Single source of truth for classifying SATUSEHAT sync failures
 * into `transient`, `recoverable`, or `dead_letter` with exponential backoff schedules.
 */
final class FailurePolicy
{
    public const CLASS_TRANSIENT   = 'transient';
    public const CLASS_RECOVERABLE = 'recoverable';
    public const CLASS_DEAD_LETTER = 'dead_letter';

    /** Backoff delays in hours per retry attempt */
    public const TRANSIENT_DELAYS_HOURS   = [1, 6, 24, 168];
    public const RECOVERABLE_DELAYS_HOURS = [24, 168];

    /**
     * Classify a failure state + diagnostic reason into its lifecycle class and retry schedule.
     *
     * @return array{error_class:string, max_retries:int, delays_hours:list<int>}
     */
    public static function classify(string $state, string $reason = ''): array
    {
        if (in_array($state, ['not_found_confirmed', 'permission_denied', 'privacy_error'], true)) {
            return ['error_class' => self::CLASS_DEAD_LETTER, 'max_retries' => 0, 'delays_hours' => []];
        }

        if ($state === 'not_found_transient' || self::isTransientReason($reason)) {
            return [
                'error_class'  => self::CLASS_TRANSIENT,
                'max_retries'  => count(self::TRANSIENT_DELAYS_HOURS),
                'delays_hours' => self::TRANSIENT_DELAYS_HOURS,
            ];
        }

        // Legacy `not_found` without GET confirmation is treated as transient until verified
        if ($state === 'not_found') {
            return [
                'error_class'  => self::CLASS_TRANSIENT,
                'max_retries'  => count(self::TRANSIENT_DELAYS_HOURS),
                'delays_hours' => self::TRANSIENT_DELAYS_HOURS,
            ];
        }

        if ($state === 'duplicate_remote' || self::isRecoverableReason($reason)) {
            return [
                'error_class'  => self::CLASS_RECOVERABLE,
                'max_retries'  => count(self::RECOVERABLE_DELAYS_HOURS),
                'delays_hours' => self::RECOVERABLE_DELAYS_HOURS,
            ];
        }

        return ['error_class' => self::CLASS_DEAD_LETTER, 'max_retries' => 0, 'delays_hours' => []];
    }

    /**
     * Compute updated lifecycle fields for the next occurrence of a failure.
     * Promotes to `dead_letter` once `$retryCount >= max_retries`.
     *
     * @return array{error_class:string, retry_count:int, next_retry_at:?string}
     */
    public static function computeNextRetry(string $state, string $reason, int $currentRetryCount, ?int $nowTs = null): array
    {
        $policy = self::classify($state, $reason);
        $now = $nowTs ?? time();

        if ($policy['error_class'] === self::CLASS_DEAD_LETTER || $policy['max_retries'] <= 0) {
            return [
                'error_class'   => self::CLASS_DEAD_LETTER,
                'retry_count'   => $currentRetryCount,
                'next_retry_at' => null,
            ];
        }

        $nextCount = $currentRetryCount + 1;
        if ($nextCount > $policy['max_retries']) {
            return [
                'error_class'   => self::CLASS_DEAD_LETTER,
                'retry_count'   => $nextCount,
                'next_retry_at' => null,
            ];
        }

        $delayHours = $policy['delays_hours'][$nextCount - 1] ?? end($policy['delays_hours']);
        return [
            'error_class'   => $policy['error_class'],
            'retry_count'   => $nextCount,
            'next_retry_at' => gmdate('Y-m-d H:i:s', $now + ((int) $delayHours * 3600)),
        ];
    }

    public static function isTransientReason(string $reason): bool
    {
        if ($reason === '') {
            return false;
        }
        $patterns = [
            'cannot retrieve existing resource to preserve client-organization',
            'Invalid Access Token',
            'Token validation is temporarily unavailable',
            'RuleNumber: 10006',
            'Rule Number: 10006',
            'RuleNumber: 10019',
            'Rule Number: 10019',
            'RuleNumber: 10437',
            'Rule Number: 10437',
            'Resolving timed out',
            'Connection timed out',
            'HTTP 503',
            'HTTP 502',
            'HTTP 504',
            'HTTP 429',
        ];
        foreach ($patterns as $needle) {
            if (stripos($reason, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    public static function isRecoverableReason(string $reason): bool
    {
        if ($reason === '') {
            return false;
        }
        return stripos($reason, 'Rule Number: 10109') !== false
            || stripos($reason, 'RuleNumber: 10109') !== false
            || stripos($reason, 'Rule Number: 10110') !== false
            || stripos($reason, 'RuleNumber: 10110') !== false
            || stripos($reason, 'found another EpisodeOfCare') !== false
            || stripos($reason, 'found duplicated EpisodeOfCare') !== false
            || stripos($reason, 'RuleNumber: 20002') !== false;
    }

    /**
     * Used by weekly maintenance cron to identify `dead_letter` entries that originally
     * came from transient glitches (eligible for a fresh retry cycle).
     */
    public static function isTransientExhaustedReason(string $state, string $reason): bool
    {
        if ($state === 'not_found_confirmed' || $state === 'permission_denied' || $state === 'privacy_error') {
            return false;
        }
        return $state === 'not_found_transient'
            || $state === 'not_found'
            || self::isTransientReason($reason);
    }
}
