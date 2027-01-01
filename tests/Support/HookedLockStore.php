<?php

namespace Tests\Support;

use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;

/** An array cache store whose locks can fail at chosen points, or run a callback just before a lock is taken. */
final class HookedLockStore extends ArrayStore
{
    public const ERROR = 'synthetic cache failure text';

    /** @var string|list<string>|null 'lock', 'get', 'after get' or 'release' */
    public string|array|null $failAt = null;

    public ?\Closure $beforeTake = null;

    /** @var list<string> every lock name asked for */
    public array $names = [];

    /** Makes this the default cache store of the running test. */
    public static function install(string|array|null $failAt = null): self
    {
        $store = new self;
        $store->failAt = $failAt;
        Cache::extend('hooked', fn () => Cache::repository($store));
        config(['cache.stores.hooked' => ['driver' => 'hooked'], 'cache.default' => 'hooked']);

        return $store;
    }

    public function failIf(string $point): void
    {
        if (in_array($point, (array) $this->failAt, true)) {
            throw new \RuntimeException(self::ERROR);
        }
    }

    public function lock($name, $seconds = 0, $owner = null)
    {
        $this->names[] = $name;
        $this->failIf('lock');

        return new class($this, $name, $seconds, $owner) extends ArrayLock
        {
            public function acquire()
            {
                $this->store->failIf('get');
                $hook = $this->store->beforeTake;
                $this->store->beforeTake = null;
                if ($hook !== null) {
                    $hook();
                }

                $taken = parent::acquire();
                $this->store->failIf('after get');

                return $taken;
            }

            public function release()
            {
                $this->store->failIf('release');

                return parent::release();
            }
        };
    }
}
