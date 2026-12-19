<?php

declare(strict_types=1);

namespace Amashukov\EthRpc;

use RuntimeException;
use Throwable;

final class JsonRpcCallException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly JsonRpcFailure $failure,
        public readonly int $rpcCode = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
