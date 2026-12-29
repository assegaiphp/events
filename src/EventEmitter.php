<?php

namespace Assegai\Events;

use Assegai\Events\Exceptions\ListenerLimitExceededException;
use Assegai\Events\Interfaces\EventFailureHandlerInterface;
use Assegai\Events\Interfaces\EventEmitterInterface;
use Assegai\Events\Support\EventNameResolver;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;

class EventEmitter implements EventEmitterInterface
{
  /**
   * @var array<string, array<int, ListenerDefinition>>
   */
  private array $listeners = [];

  /**
   * @var array<int, callable|EventFailureHandlerInterface>
   */
  private array $failureHandlers = [];

  public function __construct(
    private readonly EventEmitterConfig $config = new EventEmitterConfig(),
  )
  {
  }

  public function addListener(string $event, callable $listener, int $priority = 0, bool $suppressErrors = false): static
  {
    $this->guardListenerLimit($event);
    $this->listeners[$event] ??= [];
    $this->listeners[$event][] = new ListenerDefinition($event, $listener, $priority, false, $suppressErrors);
    $this->sortListeners($event);

    return $this;
  }

  /** @deprecated Use addListener() instead. Scheduled for removal in Assegai Events 0.13.0. */
  public function on(string $event, callable $listener, int $priority = 0, bool $suppressErrors = false): static
  {
    return $this->addListener($event, $listener, $priority, $suppressErrors);
  }

  public function addOneTimeListener(string $event, callable $listener, int $priority = 0, bool $suppressErrors = false): static
  {
    $this->guardListenerLimit($event);
    $this->listeners[$event] ??= [];
    $this->listeners[$event][] = new ListenerDefinition($event, $listener, $priority, true, $suppressErrors);
    $this->sortListeners($event);

    return $this;
  }

  /** @deprecated Use addOneTimeListener() instead. Scheduled for removal in Assegai Events 0.13.0. */
  public function once(string $event, callable $listener, int $priority = 0, bool $suppressErrors = false): static
  {
    return $this->addOneTimeListener($event, $listener, $priority, $suppressErrors);
  }

  public function addFailureHandler(callable|EventFailureHandlerInterface $handler): static
  {
    $this->failureHandlers[] = $handler;

    return $this;
  }

  /** @deprecated Use addFailureHandler() instead. Scheduled for removal in Assegai Events 0.13.0. */
  public function onFailure(callable|EventFailureHandlerInterface $handler): static
  {
    return $this->addFailureHandler($handler);
  }

  public function removeListener(string $event, callable $listener): void
  {
    if (!isset($this->listeners[$event])) {
      return;
    }

    $listenerId = $this->resolveListenerId($listener);

    foreach ($this->listeners[$event] as $index => $definition) {
      if ($this->resolveListenerId($definition->listener) !== $listenerId) {
        continue;
      }

      unset($this->listeners[$event][$index]);
      $this->listeners[$event] = array_values($this->listeners[$event]);
      break;
    }

    if ($this->listeners[$event] === []) {
      unset($this->listeners[$event]);
    }
  }

  /** @deprecated Use removeListener() instead. Scheduled for removal in Assegai Events 0.13.0. */
  public function off(string $event, callable $listener): void
  {
    $this->removeListener($event, $listener);
  }

  public function clearFailureHandlers(): void
  {
    $this->failureHandlers = [];
  }

  public function emit(string|object $event, mixed $payload = null): array
  {
    $eventName = EventNameResolver::resolve($event);
    $eventObject = is_object($event) ? $event : null;
    $primaryArgument = $eventObject ?? $payload;
    $matchedListeners = $this->getListenersFor($eventName);
    $results = [];

    foreach ($matchedListeners as $definition) {
      try {
        $results[] = $this->invokeListener(
          listener: $definition->listener,
          primaryArgument: $primaryArgument,
          eventName: $eventName,
          eventObject: $eventObject,
        );
      } catch (\Throwable $throwable) {
        $this->dispatchFailure(
          new EventListenerFailure(
            eventName: $eventName,
            registeredEvent: $definition->event,
            listener: $definition->listener,
            listenerId: $this->resolveListenerId($definition->listener),
            throwable: $throwable,
            primaryArgument: $primaryArgument,
            eventObject: $eventObject,
            suppressed: $definition->suppressErrors,
            once: $definition->once,
          ),
        );

        if (! $definition->suppressErrors) {
          throw $throwable;
        }
      }

      if ($definition->once) {
        $this->removeMatchingDefinition($definition);
      }
    }

    return $results;
  }

  public function clear(?string $event = null): void
  {
    if (null === $event) {
      $this->listeners = [];
      return;
    }

    unset($this->listeners[$event]);
  }

  /**
   * @return array<int, ListenerDefinition>
   */
  public function getListenersFor(string $eventName): array
  {
    return $this->listenersFor($eventName);
  }

  /**
   * @return array<int, ListenerDefinition>
   * @deprecated Use getListenersFor() instead. Scheduled for removal in Assegai Events 0.13.0.
   */
  public function listenersFor(string $eventName): array
  {
    $matched = [];

    foreach ($this->listeners as $pattern => $definitions) {
      if (!$this->matches($pattern, $eventName)) {
        continue;
      }

      foreach ($definitions as $definition) {
        $matched[] = $definition;
      }
    }

    usort($matched, fn (ListenerDefinition $left, ListenerDefinition $right): int => $right->priority <=> $left->priority);

    return $matched;
  }

  private function sortListeners(string $event): void
  {
    usort(
      $this->listeners[$event],
      fn (ListenerDefinition $left, ListenerDefinition $right): int => $right->priority <=> $left->priority,
    );
  }

  private function guardListenerLimit(string $event): void
  {
    if ($this->config->maxListeners === null) {
      return;
    }

    $existingCount = count($this->listeners[$event] ?? []);

    if ($existingCount < $this->config->maxListeners) {
      return;
    }

    throw new ListenerLimitExceededException(
      event: $event,
      maxListeners: $this->config->maxListeners,
    );
  }

  private function matches(string $pattern, string $eventName): bool
  {
    if ($pattern === $eventName) {
      return true;
    }

    if (!$this->config->wildcards || (!str_contains($pattern, '*') && !str_contains($pattern, '**'))) {
      return false;
    }

    $quotedDelimiter = preg_quote($this->config->delimiter, '/');
    $expression = preg_quote($pattern, '/');
    $expression = str_replace('\*\*', '.*', $expression);
    $expression = str_replace('\*', '[^' . $quotedDelimiter . ']+', $expression);

    return 1 === preg_match('/^' . $expression . '$/', $eventName);
  }

  private function resolveListenerId(callable $listener): string
  {
    if (is_array($listener)) {
      $target = is_object($listener[0]) ? spl_object_id($listener[0]) : (string) $listener[0];
      return $target . '::' . (string) $listener[1];
    }

    return match (true) {
      is_string($listener) => $listener,
      $listener instanceof \Closure => (string) spl_object_id($listener),
      is_object($listener) => spl_object_id($listener) . '::__invoke',
      default => throw new \TypeError('Unsupported listener type ' . get_debug_type($listener)),
    };
  }

  private function invokeListener(
    callable $listener,
    mixed $primaryArgument,
    string $eventName,
    ?object $eventObject,
  ): mixed
  {
    $reflection = $this->reflectCallable($listener);
    $parameters = $reflection->getParameters();

    if ($parameters === []) {
      return $listener();
    }

    if (count($parameters) === 1) {
      return $listener($primaryArgument);
    }

    if (count($parameters) === 2) {
      return $listener($primaryArgument, $eventName);
    }

    return $listener($primaryArgument, $eventName, $eventObject);
  }

  private function reflectCallable(callable $listener): ReflectionFunctionAbstract
  {
    if (is_array($listener)) {
      return new ReflectionMethod($listener[0], (string) $listener[1]);
    }

    if (is_string($listener) && str_contains($listener, '::')) {
      [$className, $method] = explode('::', $listener, 2);
      return new ReflectionMethod($className, $method);
    }

    if (is_object($listener) && !($listener instanceof \Closure)) {
      return new ReflectionMethod($listener, '__invoke');
    }

    return new ReflectionFunction($listener(...));
  }

  private function dispatchFailure(EventListenerFailure $failure): void
  {
    foreach ($this->failureHandlers as $handler) {
      try {
        if ($handler instanceof EventFailureHandlerInterface) {
          $handler->handle($failure);
          continue;
        }

        $handler($failure);
      } catch (\Throwable) {
        // Failure hooks are observational. They must not mask the original listener failure.
      }
    }
  }

  private function removeMatchingDefinition(ListenerDefinition $target): void
  {
    if (!isset($this->listeners[$target->event])) {
      return;
    }

    foreach ($this->listeners[$target->event] as $index => $definition) {
      if ($definition !== $target) {
        continue;
      }

      unset($this->listeners[$target->event][$index]);
      $this->listeners[$target->event] = array_values($this->listeners[$target->event]);
      break;
    }

    if ($this->listeners[$target->event] === []) {
      unset($this->listeners[$target->event]);
    }
  }
}
