<?php

namespace Spatie\EventSourcing\Tests;

use function PHPUnit\Framework\assertEquals;
use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertTrue;

use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;
use Spatie\EventSourcing\Projectionist;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Spatie\EventSourcing\StoredEvents\StoredEvent;
use Spatie\EventSourcing\Tests\TestClasses\Events\EventWithArray;
use Spatie\EventSourcing\Tests\TestClasses\Events\MoneyAddedEvent;
use Spatie\EventSourcing\Tests\TestClasses\Events\MoneySubtractedEvent;
use Spatie\EventSourcing\Tests\TestClasses\Events\SpecialMoneyAddedEvent;
use Spatie\EventSourcing\Tests\TestClasses\Events\TestEvent;
use Spatie\EventSourcing\Tests\TestClasses\Models\Account;
use Spatie\EventSourcing\Tests\TestClasses\Projectors\ChildEventHandlingMethodsProjector;
use Spatie\EventSourcing\Tests\TestClasses\Projectors\EventHandlingMethodsProjector;

function storedEventFor(ShouldBeStored $event): StoredEvent
{
    return new StoredEvent([
        'event_properties' => '{}',
        'aggregate_uuid' => '',
        'aggregate_version' => 0,
        'event_class' => $event::class,
        'meta_data' => [],
        'created_at' => now(),
    ], $event);
}

beforeEach(function () {
    EventHandlingMethodsProjector::$log = [];
});

it('handles an event only through public and protected methods that do not accept null', function (ShouldBeStored $event, bool $handled, array $calledMethods) {
    $projector = new EventHandlingMethodsProjector();

    assertSame($handled, $projector->handles(storedEventFor($event)));

    $projector->handle(storedEventFor($event));

    assertEquals($calledMethods, EventHandlingMethodsProjector::$log);
})->with([
    'the class a method takes' => [fn () => new MoneyAddedEvent(new Account(), 10), true, ['onMoneyAdded', 'onMoneyChanged']],
    'a subclass of the class a method takes' => [fn () => new SpecialMoneyAddedEvent(new Account(), 10), true, ['onMoneyAdded', 'onMoneyChanged']],
    'a class in a union a method takes' => [fn () => new MoneySubtractedEvent(new Account(), 10), true, ['onMoneyChanged']],
    'a class only a nullable method takes' => [fn () => new TestEvent(), false, []],
    'a class only a private method takes' => [fn () => new EventWithArray([]), false, []],
]);

it('gives the same answer every time it is asked', function () {
    $projector = new EventHandlingMethodsProjector();
    $event = new MoneySubtractedEvent(new Account(), 10);

    assertTrue($projector->handles(storedEventFor($event)));
    assertTrue((new EventHandlingMethodsProjector())->handles(storedEventFor($event)));

    $projector->handle(storedEventFor($event));
    $projector->handle(storedEventFor($event));

    assertEquals(['onMoneyChanged', 'onMoneyChanged'], EventHandlingMethodsProjector::$log);
});

it('looks up the methods for each handler class separately', function () {
    $event = new TestEvent();

    assertFalse((new EventHandlingMethodsProjector())->handles(storedEventFor($event)));
    assertTrue((new ChildEventHandlingMethodsProjector())->handles(storedEventFor($event)));

    (new EventHandlingMethodsProjector())->handle(storedEventFor($event));
    (new ChildEventHandlingMethodsProjector())->handle(storedEventFor($event));

    assertEquals(['onTestEvent'], EventHandlingMethodsProjector::$log);
});

it('invokes protected methods on the current reactor instance and stops when a method returns false', function () {
    $first = new class () extends Reactor {
        public array $log = [];

        protected function onMoneyAdded(MoneyAddedEvent $event): bool
        {
            $this->log[] = $event->amount;

            return false;
        }

        public function onEvent(ShouldBeStored $event): void
        {
            $this->log[] = 'should not run';
        }
    };
    $second = clone $first;

    assertTrue($first->handles(storedEventFor(new MoneyAddedEvent(new Account(), 10))));

    $second->handle(storedEventFor(new MoneyAddedEvent(new Account(), 17)));
    $first->handle(storedEventFor(new MoneyAddedEvent(new Account(), 10)));
    $second->handle(storedEventFor(new MoneyAddedEvent(new Account(), 23)));

    assertSame([10], $first->log);
    assertSame([17, 23], $second->log);
});

it('dispatches to projectors and reactors registered after an event was already handled', function () {
    $projectionist = new Projectionist(['catch_exceptions' => false]);
    $projectionist->addProjector(EventHandlingMethodsProjector::class);
    $event = storedEventFor(new TestEvent());

    $projectionist->handleWithSyncEventHandlers($event);

    $reactor = new class () extends Reactor {
        public int $handled = 0;

        public function onTestEvent(TestEvent $event): void
        {
            $this->handled++;
        }
    };
    app()->instance($reactor::class, $reactor);

    $projectionist->addProjector(ChildEventHandlingMethodsProjector::class);
    $projectionist->addReactor($reactor);
    $projectionist->handleWithSyncEventHandlers($event);

    $projectionist->withoutEventHandlers();
    $projectionist->handleWithSyncEventHandlers($event);

    $replacement = clone $reactor;
    $replacement->handled = 0;
    app()->instance($reactor::class, $replacement);

    $projectionist->addProjector(ChildEventHandlingMethodsProjector::class);
    $projectionist->addReactor($replacement);
    $projectionist->handleWithSyncEventHandlers($event);

    assertSame(['onTestEvent', 'onTestEvent'], EventHandlingMethodsProjector::$log);
    assertSame(1, $reactor->handled);
    assertSame(1, $replacement->handled);
});
