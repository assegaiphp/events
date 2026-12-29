<?php

namespace Assegai\Events;

use Assegai\Events\Attributes\OnEvent;
use Assegai\Events\Interfaces\EventEmitterInterface;
use Assegai\Events\Interfaces\ListenerProviderInterface;
use ReflectionClass;
use ReflectionMethod;
use WeakMap;

class ReflectiveListenerProvider implements ListenerProviderInterface
{
  /**
   * @var WeakMap<object, array<string, true>>
   */
  private readonly WeakMap $registeredListeners;

  public function __construct(
    private readonly EventEmitterInterface $emitter,
  )
  {
    $this->registeredListeners = new WeakMap();
  }

  public function register(object ...$listeners): void
  {
    foreach ($listeners as $listener) {
      $this->registerListener($listener);
    }
  }

  private function registerListener(object $listener): void
  {
    $reflection = new ReflectionClass($listener);

    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
      foreach ($method->getAttributes(OnEvent::class) as $attribute) {
        /** @var OnEvent $metadata */
        $metadata = $attribute->newInstance();
        $events = is_array($metadata->event) ? $metadata->event : [$metadata->event];

        foreach ($events as $eventName) {
          $registrationKey = $this->createRegistrationKey($method, $eventName, $metadata->once);

          if (isset($this->registeredListeners[$listener][$registrationKey])) {
            continue;
          }

          $callback = [$listener, $method->getName()];
          if (!is_callable($callback)) {
            throw new \TypeError("Event listener {$method->class}::{$method->name} is not callable.");
          }

          // Custom emitters only have to implement the original interface through 0.12.x.
          if ($metadata->once) {
            $this->emitter->once($eventName, $callback, $metadata->priority, $metadata->suppressErrors);
          } else {
            $this->emitter->on($eventName, $callback, $metadata->priority, $metadata->suppressErrors);
          }
          $this->registeredListeners[$listener] ??= [];
          $this->registeredListeners[$listener][$registrationKey] = true;
        }
      }
    }
  }

  private function createRegistrationKey(ReflectionMethod $method, string $eventName, bool $once): string
  {
    return $method->getName() . '@' . $eventName . '#once:' . ($once ? '1' : '0');
  }
}
