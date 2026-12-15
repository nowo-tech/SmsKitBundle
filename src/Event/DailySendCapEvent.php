<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Event;

/**
 * Daily SMS send cap of the phone verification notifier (2.1.0), dispatched at most once per UTC day for each kind:
 *
 * - {@see self::THRESHOLD}: the sends of the day reached `daily_cap_alert_percent` of the cap (raise an ops alert);
 * - {@see self::REACHED}: the last send the cap allows went out; further codes are refused until the next UTC day.
 *
 * Holds counts only (no number, no message).
 */
final readonly class DailySendCapEvent
{
    /** The alert threshold was reached. */
    public const THRESHOLD = 'threshold';

    /** The cap was reached. */
    public const REACHED = 'reached';

    /**
     * @param string $kind {@see self::THRESHOLD} or {@see self::REACHED}
     * @param int $sent sends counted today, this one included
     * @param int $cap the daily cap in force
     * @param int $alertPercent the alert threshold in percent of the cap
     * @param string $day the UTC day (Y-m-d)
     */
    public function __construct(
        public string $kind,
        public int $sent,
        public int $cap,
        public int $alertPercent,
        public string $day,
    ) {
    }
}
