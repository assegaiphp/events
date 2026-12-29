<?php
use Assegai\Events\Attributes\OnEvent;
use Assegai\Events\EventEmitter;
use Assegai\Events\EventEmitterConfig;
use Assegai\Events\EventEmitterReadinessWatcher;
use Assegai\Events\EventListenerFailure;
use Assegai\Events\Exceptions\EventEmitterNotReadyException;
use Assegai\Events\Exceptions\ListenerLimitExceededException;
use Assegai\Events\Interfaces\OutboxStoreInterface;
use Assegai\Events\Outbox\OutboxMessage;
use Assegai\Events\Outbox\OutboxRecorder;
use Assegai\Events\ReflectiveListenerProvider;

it('emits exact named events', function (): void {
  $emitter = new EventEmitter();
  $calls = [];

  $emitter->on('orders.created', function (array $payload) use (&$calls): void {
    $calls[] = $payload['orderId'];
  });

  $emitter->emit('orders.created', ['orderId' => 42]);

  expect($calls)->toBe([42]);
});

it('supports once listeners', function (): void {
  $emitter = new EventEmitter();
  $calls = 0;

  $emitter->once('orders.created', function () use (&$calls): void {
    $calls++;
  });

  $emitter->emit('orders.created');
  $emitter->emit('orders.created');

  expect($calls)->toBe(1);
});

it('supports invokable object listeners', function (): void {
  $emitter = new EventEmitter();
  $listener = new class {
    /**
     * @var array<int, int>
     */
    public array $received = [];

    public function __invoke(array $payload): void
    {
      $this->received[] = $payload['orderId'];
    }
  };

  $emitter->on('orders.created', $listener);
  $emitter->emit('orders.created', ['orderId' => 55]);

  expect($listener->received)->toBe([55]);
});

it('removes only the once registration when the same callable is also persistent', function (): void {
  $emitter = new EventEmitter();
  $calls = 0;
  $listener = function () use (&$calls): void {
    $calls++;
  };

  $emitter->on('orders.created', $listener);
  $emitter->once('orders.created', $listener);

  $emitter->emit('orders.created');
  $emitter->emit('orders.created');

  expect($calls)->toBe(3);
});

it('orders listeners by priority', function (): void {
  $emitter = new EventEmitter();
  $calls = [];

  $emitter->on('orders.created', function () use (&$calls): void {
    $calls[] = 'low';
  }, 10);

  $emitter->on('orders.created', function () use (&$calls): void {
    $calls[] = 'high';
  }, 50);

  $emitter->emit('orders.created');

  expect($calls)->toBe(['high', 'low']);
});

it('supports wildcard event names', function (): void {
  $emitter = new EventEmitter(new EventEmitterConfig(wildcards: true));
  $calls = [];

  $emitter->on('orders.*', function (array $payload, string $eventName) use (&$calls): void {
    $calls[] = $eventName . ':' . $payload['orderId'];
  });

  $emitter->emit('orders.created', ['orderId' => 1]);
  $emitter->emit('orders.cancelled', ['orderId' => 2]);

  expect($calls)->toBe([
    'orders.created:1',
    'orders.cancelled:2',
  ]);
});

it('can dispatch event objects by class name', function (): void {
  $emitter = new EventEmitter();
  $calls = [];

  $emitter->on(OrderCreated::class, function (OrderCreated $event) use (&$calls): void {
    $calls[] = $event->orderId;
  });

  $emitter->emit(new OrderCreated(99));

  expect($calls)->toBe([99]);
});

it('can register listener classes with OnEvent attributes', function (): void {
  $emitter = new EventEmitter();
  $provider = new ReflectiveListenerProvider($emitter);
  $listener = new OrderListener();

  $provider->register($listener);

  $emitter->emit('orders.created', ['orderId' => 7]);
  $emitter->emit(new OrderCreated(8));

  expect($listener->received)->toBe([
    'named:7',
    'object:8',
  ]);
});

it('honors suppressErrors on OnEvent attributes', function (): void {
  $emitter = new EventEmitter();
  $provider = new ReflectiveListenerProvider($emitter);
  $listener = new SuppressedOrderListener();

  $provider->register($listener);
  $emitter->emit('orders.failed');

  expect($listener->afterFailureWasReached)->toBeTrue();
});

it('captures listener failures with failure hooks', function (): void {
  $emitter = new EventEmitter();
  $failures = [];

  $emitter->onFailure(function (EventListenerFailure $failure) use (&$failures): void {
    $failures[] = $failure;
  });

  $emitter->on('orders.failed', function (): void {
    throw new RuntimeException('Listener exploded.');
  });

  expect(fn () => $emitter->emit('orders.failed'))
    ->toThrow(RuntimeException::class, 'Listener exploded.');

  expect($failures)->toHaveCount(1)
    ->and($failures[0]->eventName)->toBe('orders.failed')
    ->and($failures[0]->suppressed)->toBeFalse();
});

it('does not duplicate reflective listener registrations for the same instance', function (): void {
  $emitter = new EventEmitter();
  $provider = new ReflectiveListenerProvider($emitter);
  $listener = new OrderListener();

  $provider->register($listener);
  $provider->register($listener);

  $emitter->emit('orders.created', ['orderId' => 9]);

  expect($listener->received)->toBe(['named:9']);
});

it('registers a new listener after the previous instance has been released', function (): void {
  $emitter = new EventEmitter();
  $provider = new ReflectiveListenerProvider($emitter);
  $deliveries = [];

  for ($orderId = 1; $orderId <= 4; $orderId++) {
    $listener = new OrderListener();
    $provider->register($listener, $listener);
    $emitter->emit('orders.created', ['orderId' => $orderId]);
    $deliveries[] = $listener->received;
    $emitter->clear();
    unset($listener);
  }

  expect($deliveries)->toBe([['named:1'], ['named:2'], ['named:3'], ['named:4']]);
});

it('removes only the selected invokable object or method', function (): void {
  $emitter = new EventEmitter();
  $first = new class {
    public string $name = 'first';

    public function __invoke(): string
    {
      return $this->name;
    }

    public function handle(): string
    {
      return $this->name . ' method';
    }
  };
  $second = clone $first;
  $second->name = 'second';
  $emitter->addListener('post', $first);
  $emitter->addListener('post', $second);
  $emitter->addListener('post', [$first, 'handle']);
  $emitter->addListener('post', [$second, 'handle']);
  $emitter->removeListener('post', [$first, '__invoke']);
  $emitter->off('post', [$second, 'handle']);

  expect($emitter->emit('post'))->toBe(['second', 'first method']);
});

it('enforces the configured listener limit', function (): void {
  $emitter = new EventEmitter(new EventEmitterConfig(maxListeners: 1));

  $emitter->on('orders.created', fn () => null);

  expect(fn () => $emitter->on('orders.created', fn () => null))
    ->toThrow(ListenerLimitExceededException::class);
});

it('can wait for readiness', function (): void {
  $watcher = new EventEmitterReadinessWatcher();

  $watcher->markReady();
  $watcher->waitUntilReady(5);

  expect($watcher->isReady())->toBeTrue();
});

it('throws a custom exception when readiness times out', function (): void {
  $watcher = new EventEmitterReadinessWatcher();

  expect(fn () => $watcher->waitUntilReady(1, 0))
    ->toThrow(EventEmitterNotReadyException::class, 'The event emitter is not ready yet.');
});

it('can record durable events into an outbox store', function (): void {
  $collector = new \ArrayObject();
  $store = new class($collector) implements OutboxStoreInterface {
    public function __construct(
      private \ArrayObject $collector,
    )
    {
    }

    public function append(OutboxMessage $message): void
    {
      $this->collector->append($message);
    }
  };

  $outbox = new OutboxRecorder($store);
  $message = $outbox->record('orders.created', ['orderId' => 42], ['source' => 'tests']);

  expect($collector)->toHaveCount(1)
    ->and($collector[0])->toBe($message)
    ->and($message->eventName)->toBe('orders.created')
    ->and($message->payload)->toBe(['orderId' => 42]);
});

it('shares registration,priority and removal across listener methods', function (): void {
  $emitter = new EventEmitter();
  $normal = static fn () => 'normal';
  $first = static fn () => 'first';

  expect($emitter->addListener(event: 'order.*', listener: $normal))->toBe($emitter)
    ->and($emitter->addOneTimeListener(event: 'order.saved', listener: $first, priority: 9))->toBe($emitter)
    ->and($emitter->getListenersFor(eventName: 'order.saved'))->toBe($emitter->listenersFor('order.saved'))
    ->and($emitter->emit('order.saved'))->toBe(['first', 'normal'])
    ->and($emitter->emit('order.saved'))->toBe(['normal']);

  $emitter->off(event: 'order.*', listener: $normal);
  expect($emitter->getListenersFor('order.saved'))->toBe([]);

  $emitter->on(event: 'order.saved', listener: $normal)->once(event: 'order.saved', listener: $first);
  $emitter->removeListener(event: 'order.saved', listener: $normal);
  expect($emitter->emit('order.saved'))->toBe(['first'])
    ->and($emitter->emit('order.saved'))->toBe([]);
});

it('retains function and method identity when removing listeners', function (): void {
  $emitter = new EventEmitter();
  $listener = new class {
    #[OnEvent('greet')]
    public function greet(string $name): string
    {
      return "Hello $name";
    }
  };

  $emitter->addListener('greet', 'strtoupper');
  (new ReflectiveListenerProvider($emitter))->register($listener);
  expect($emitter->emit('greet', 'Ada'))->toBe(['ADA', 'Hello Ada']);

  $emitter->removeListener('greet', [$listener, 'greet']);
  expect($emitter->emit('greet', 'Ada'))->toBe(['ADA']);
  $emitter->off('greet', 'strtoupper');
  expect($emitter->getListenersFor('greet'))->toBe([]);
});

it('sends suppressed failures to both failure handler APIs', function (): void {
  $emitter = new EventEmitter();
  $errors = [];
  $handler = static function (EventListenerFailure $error) use (&$errors): void {
    $errors[] = $error->throwable->getMessage();
  };

  $emitter->addFailureHandler(handler: $handler)
    ->onFailure(handler: $handler)
    ->addListener('fail', static fn () => throw new RuntimeException('bad event'), suppressErrors: true);

  expect($emitter->emit('fail'))->toBe([])
    ->and($errors)->toBe(['bad event', 'bad event']);
});

it('keeps a string identifier for each live callback in failure reports', function (): void {
  $emitter = new EventEmitter();
  $ids = [];
  $emitter->addFailureHandler(static function (EventListenerFailure $error) use (&$ids): void {
    $ids[] = $error->listenerId;
  });
  $callback = static fn () => throw new RuntimeException('callback failed');
  $other = clone $callback;
  $emitter->on('task', $callback, suppressErrors: true);
  $emitter->addListener('task', $other, suppressErrors: true);
  $emitter->emit('task');
  $emitter->removeListener('task', $other);
  $emitter->emit('task');

  expect($ids)->toBe([(string) spl_object_id($callback), (string) spl_object_id($other), (string) spl_object_id($callback)]);
});

it('honours an existing listener lookup override on dispatch', function (): void {
  $emitter = new class extends EventEmitter {
    public function listenersFor(string $eventName): array
    {
      return parent::listenersFor('other');
    }
  };

  $emitter->addListener('other', static fn () => 'overridden');
  expect($emitter->getListenersFor('order.saved'))->toHaveCount(1)
    ->and($emitter->emit('order.saved'))->toBe(['overridden']);
});

it('accepts the same event configuration through both factory names', function (): void {
  $settings = ['wildcard' => false, 'delimiter' => ':', 'maxListeners' => '2'];
  $config = EventEmitterConfig::createFromArray(config: $settings);

  expect($config)->toEqual(EventEmitterConfig::fromArray(config: $settings))
    ->and($config->wildcards)->toBeFalse()
    ->and($config->delimiter)->toBe(':')
    ->and($config->maxListeners)->toBe(2);
});

final readonly class OrderCreated
{
  public function __construct(
    public int $orderId,
  )
  {
  }
}

final class OrderListener
{
  /**
   * @var array<int, string>
   */
  public array $received = [];

  #[OnEvent('orders.created')]
  public function onNamedEvent(array $payload): void
  {
    $this->received[] = 'named:' . $payload['orderId'];
  }

  #[OnEvent(OrderCreated::class)]
  public function onObjectEvent(OrderCreated $event): void
  {
    $this->received[] = 'object:' . $event->orderId;
  }
}

final class SuppressedOrderListener
{
  public bool $afterFailureWasReached = false;

  #[OnEvent('orders.failed', suppressErrors: true)]
  public function failSilently(): void
  {
    throw new RuntimeException('Ignore this listener failure.');
  }

  #[OnEvent('orders.failed')]
  public function afterFailure(): void
  {
    $this->afterFailureWasReached = true;
  }
}
