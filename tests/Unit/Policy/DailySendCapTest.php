<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Tests\Unit\Policy;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\SmsKitBundle\Event\DailySendCapEvent;
use Nowo\SmsKitBundle\Exception\PhoneNumberRefusedException;
use Nowo\SmsKitBundle\Policy\DailySendCap;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicySettings;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicySettingsProviderInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class DailySendCapTest extends TestCase
{
    /** @var list<DailySendCapEvent> */
    private array $events = [];

    private function cap(int $cap, int $alert = 80, ?ArrayAdapter $cache = null, ?MockClock $clock = null, ?PhoneNumberPolicySettingsProviderInterface $settings = null, bool $locks = true): DailySendCap
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(DailySendCapEvent::class, function (DailySendCapEvent $event): void {
            $this->events[] = $event;
        });

        return new DailySendCap($cache ?? new ArrayAdapter(), $cap, $alert, $settings, $dispatcher, $locks ? new LockFactory(new InMemoryStore()) : null, $clock ?? new MockClock('2026-12-15 10:00:00 UTC'));
    }

    public function testNoCapCountsNothing(): void
    {
        $cap = $this->cap(0);
        for ($i = 0; $i < 3; ++$i) {
            $cap->consume();
        }
        self::assertSame(0, $cap->sentToday());
        self::assertSame([], $this->events);
    }

    public function testThresholdAndCapEventsAreDispatchedOnceAndTheCapRefuses(): void
    {
        $cap = $this->cap(5);
        for ($i = 0; $i < 5; ++$i) {
            $cap->consume();
        }
        self::assertSame(5, $cap->sentToday());
        self::assertCount(2, $this->events);
        self::assertSame([DailySendCapEvent::THRESHOLD, 4, 5, 80, '2026-12-15'], [$this->events[0]->kind, $this->events[0]->sent, $this->events[0]->cap, $this->events[0]->alertPercent, $this->events[0]->day]);
        self::assertSame(DailySendCapEvent::REACHED, $this->events[1]->kind);

        try {
            $cap->consume();
            self::fail('The cap should refuse the send.');
        } catch (PhoneNumberRefusedException $e) {
            self::assertSame(PhoneNumberRefusedException::REASON_DAILY_CAP, $e->reason);
        }
        self::assertSame(5, $cap->sentToday());
        self::assertCount(2, $this->events);
    }

    public function testTheCounterRestartsOnTheNextUtcDay(): void
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock(new DateTimeImmutable('2026-12-15 23:59:00', new DateTimeZone('Europe/Madrid')));
        $cap   = $this->cap(1, cache: $cache, clock: $clock, locks: false);
        $cap->consume();
        $clock->modify('+1 hour'); // 2026-12-16 00:59 Madrid = 2026-12-15 23:59 UTC: still the same UTC day
        try {
            $cap->consume();
            self::fail('Same UTC day.');
        } catch (PhoneNumberRefusedException) {
        }
        $clock->modify('+1 hour');
        $cap->consume();
        self::assertSame(1, $cap->sentToday());
        self::assertSame([DailySendCapEvent::REACHED, DailySendCapEvent::REACHED], [$this->events[0]->kind, $this->events[1]->kind], 'a cap of one has no separate threshold');
    }

    public function testTheHostProviderOverridesTheCap(): void
    {
        $settings = new class implements PhoneNumberPolicySettingsProviderInterface {
            public ?int $cap = 1;

            public function settings(): PhoneNumberPolicySettings
            {
                return new PhoneNumberPolicySettings(dailyCap: $this->cap);
            }
        };
        $cap = $this->cap(100, settings: $settings);
        $cap->consume();
        $settings->cap = null; // the configured 100
        $cap->consume();
        $settings->cap = 0; // no cap
        $cap->consume();
        self::assertSame(2, $cap->sentToday());
    }

    public function testACorruptCounterCountsAsZero(): void
    {
        $cache = new ArrayAdapter();
        $item  = $cache->getItem(DailySendCap::KEY_PREFIX . '2026-12-15');
        $cache->save($item->set('corrupt'));
        self::assertSame(0, $this->cap(2, cache: $cache)->sentToday());
        $this->cap(2, cache: $cache)->consume();
        self::assertSame(1, $this->cap(2, cache: $cache)->sentToday());
    }

    public function testWithoutAClockTheSystemTimeIsUsed(): void
    {
        $cap = new DailySendCap(new ArrayAdapter(), 3);
        $cap->consume();
        self::assertSame(1, $cap->sentToday());
    }
}
