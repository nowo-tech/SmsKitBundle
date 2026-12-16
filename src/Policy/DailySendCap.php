<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Policy;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\SmsKitBundle\Event\DailySendCapEvent;
use Nowo\SmsKitBundle\Exception\PhoneNumberRefusedException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;

use function ceil;
use function is_int;
use function max;
use function sprintf;

/**
 * Daily send cap of the AuthKit phone verification codes for the whole instance (2.1.0), a cost guard against SMS
 * pumping: at most `daily_cap` codes per UTC day (0 = no cap; a host
 * {@see PhoneNumberPolicySettingsProviderInterface} may change it per call). One {@see DailySendCapEvent} is dispatched
 * when the sends of the day reach `daily_cap_alert_percent` of the cap, and one when the cap is reached.
 *
 * The counter lives in a PSR-6 pool (one item per UTC day, kept two days). With `symfony/lock` (a `lock.factory`
 * service) the read-increment-write runs under a lock, so parallel sends never overshoot the cap and each event is
 * dispatched exactly once; without it the counter is best effort (a few sends may slip past under contention). Use a
 * shared pool and lock store on a multi-host deployment. Stateless service (worker safe).
 */
final readonly class DailySendCap
{
    /** Cache key prefix (the UTC day is appended). */
    public const KEY_PREFIX = 'nowo_sms_kit_daily_cap_';

    private const LOCK_TTL = 10.0;

    /**
     * @param CacheItemPoolInterface $cache counter store
     * @param int $cap configured sends per UTC day (0 = no cap)
     * @param int $alertPercent alert threshold in percent of the cap (1-100)
     * @param PhoneNumberPolicySettingsProviderInterface|null $settings host cap read per send (null field keeps $cap)
     * @param EventDispatcherInterface|null $dispatcher receives {@see DailySendCapEvent}
     * @param LockFactory|null $locks serializes the counter (recommended)
     * @param ClockInterface|null $clock clock (tests)
     */
    public function __construct(
        private CacheItemPoolInterface $cache,
        private int $cap = 0,
        private int $alertPercent = 80,
        private ?PhoneNumberPolicySettingsProviderInterface $settings = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?LockFactory $locks = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * The cap in force (the host settings, else the configuration); 0 = no cap.
     */
    public function cap(): int
    {
        return max(0, $this->settings?->settings()->dailyCap ?? $this->cap);
    }

    /**
     * Counts one send, or refuses it when the cap of the day is reached.
     *
     * @throws PhoneNumberRefusedException when the cap is reached (reason `daily_cap`)
     */
    public function consume(): void
    {
        $cap = $this->cap();
        if ($cap === 0) {
            return;
        }
        $day  = ($this->clock?->now() ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        $key  = self::KEY_PREFIX . $day;
        $lock = $this->locks?->createLock($key, self::LOCK_TTL);
        $lock?->acquire(true);
        try {
            $item  = $this->cache->getItem($key);
            $value = $item->isHit() ? $item->get() : 0;
            $sent  = is_int($value) ? $value : 0;
            if ($sent >= $cap) {
                throw new PhoneNumberRefusedException(PhoneNumberRefusedException::REASON_DAILY_CAP, sprintf('Daily phone verification SMS cap reached (%d).', $cap));
            }
            $item->set(++$sent);
            $item->expiresAfter(2 * 86400);
            $this->cache->save($item);
        } finally {
            $lock?->release();
        }

        $threshold = max(1, (int) ceil($cap * $this->alertPercent / 100));
        if ($sent === $threshold && $threshold < $cap) {
            $this->dispatcher?->dispatch(new DailySendCapEvent(DailySendCapEvent::THRESHOLD, $sent, $cap, $this->alertPercent, $day));
        }
        if ($sent === $cap) {
            $this->dispatcher?->dispatch(new DailySendCapEvent(DailySendCapEvent::REACHED, $sent, $cap, $this->alertPercent, $day));
        }
    }

    /**
     * Sends counted for the current UTC day (status pages).
     */
    public function sentToday(): int
    {
        $day   = ($this->clock?->now() ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        $item  = $this->cache->getItem(self::KEY_PREFIX . $day);
        $value = $item->isHit() ? $item->get() : 0;

        return is_int($value) ? $value : 0;
    }
}
