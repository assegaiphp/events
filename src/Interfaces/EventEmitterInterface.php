<?php

namespace Assegai\Events\Interfaces;

use Assegai\Events\EventEmitter;

interface EventEmitterInterface
{
  /** @deprecated Use EventEmitter::addListener() instead. Scheduled for removal in Assegai Events 0.13.0. */
  public function on(string $event, callable $listener, int $priority = 0, bool $suppressErrors = false): static;

  /** @deprecated Use EventEmitter::addOneTimeListener() instead. Scheduled for removal in Assegai Events 0.13.0. */
  public function once(string $event, callable $listener, int $priority = 0, bool $suppressErrors = false): static;

  /** @deprecated Use EventEmitter::addFailureHandler() instead. Scheduled for removal in Assegai Events 0.13.0. */
  public function onFailure(callable|EventFailureHandlerInterface $handler): static;

  /** @deprecated Use EventEmitter::removeListener() instead. Scheduled for removal in Assegai Events 0.13.0. */
  public function off(string $event, callable $listener): void;

  public function clearFailureHandlers(): void;

  /**
   * @return array<int, mixed>
   */
  public function emit(string|object $event, mixed $payload = null): array;

  public function clear(?string $event = null): void;
}
