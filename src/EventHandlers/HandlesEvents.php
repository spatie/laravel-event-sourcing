<?php

namespace Spatie\EventSourcing\EventHandlers;

use Exception;
use Illuminate\Support\Collection;
use Spatie\BetterTypes\Handlers;
use Spatie\BetterTypes\Method;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Spatie\EventSourcing\StoredEvents\StoredEvent;

trait HandlesEvents
{
    /** @var array<string, array<int, string>> */
    private static array $eventHandlingMethodNames = [];

    public function handles(StoredEvent $storedEvent): bool
    {
        return $this->getEventHandlingMethodNamesFor($storedEvent->event) !== [];
    }

    public function handle(StoredEvent $storedEvent): void
    {
        $event = $storedEvent->event;

        collect($this->getEventHandlingMethodNamesFor($event))
            ->each(fn (string $methodName) => $this->{$methodName}($event));
    }

    /** @return array<int, string> */
    protected function getEventHandlingMethodNamesFor(?ShouldBeStored $event): array
    {
        if ($event === null) {
            return [];
        }

        $cacheKey = static::class.'|'.$event::class;

        if (isset(self::$eventHandlingMethodNames[$cacheKey])) {
            return self::$eventHandlingMethodNames[$cacheKey];
        }

        // Bound retained lookups in long-running workers, including misses and generated classes.
        if (count(self::$eventHandlingMethodNames) >= 1024) {
            self::$eventHandlingMethodNames = [];
        }

        return self::$eventHandlingMethodNames[$cacheKey] = Handlers::new($this)
            ->public()
            ->protected()
            ->reject(fn (Method $method) => $method->accepts(null))
            ->accepts($event)
            ->all()
            ->map(fn (Method $method) => $method->getName())
            ->values()
            ->all();
    }

    public function handleException(Exception $exception): void
    {
        report($exception);
    }

    public function getEventHandlingMethods(): Collection
    {
        return Handlers::new($this)
            ->public()
            ->protected()
            ->reject(fn (Method $method) => $method->accepts(null))
            ->all()
            ->groupBy(fn (Method $method) => explode('|', (string) $method->getTypes()->first()?->getName()))
            ->filter(function (Collection $group, string $key) {
                return (class_exists($key) && isset(class_parents($key)[ShouldBeStored::class]))
                    || $key === 'object';
            })
            ->map(fn (Collection $group) => $group->map(fn (Method $method) => $method->getName())->all());
    }

    public function getWeight(?StoredEvent $event): int
    {
        return $this->weight ?? 0;
    }
}
