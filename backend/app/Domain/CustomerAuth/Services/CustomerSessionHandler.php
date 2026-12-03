<?php

namespace App\Domain\CustomerAuth\Services;

use Illuminate\Session\ExistenceAwareInterface;
use SessionHandlerInterface;

/** A renamed administrator cookie can never select an administrator session payload. */
class CustomerSessionHandler implements ExistenceAwareInterface, SessionHandlerInterface
{
    public function __construct(private readonly SessionHandlerInterface $handler) {}

    private function key(string $id): string
    {
        return hash('sha256', 'customer_web:'.$id);
    }

    public function open(string $path, string $name): bool
    {
        return $this->handler->open($path, $name);
    }

    public function close(): bool
    {
        return $this->handler->close();
    }

    public function read(string $id): string|false
    {
        $this->setExists(false);

        return $this->handler->read($this->key($id));
    }

    /** @param bool $value */
    public function setExists($value): SessionHandlerInterface
    {
        if ($this->handler instanceof ExistenceAwareInterface) {
            $this->handler->setExists($value);
        }

        return $this;
    }

    public function write(string $id, string $data): bool
    {
        return $this->handler->write($this->key($id), $data);
    }

    public function destroy(string $id): bool
    {
        return $this->handler->destroy($this->key($id));
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->handler->gc($max_lifetime);
    }
}
