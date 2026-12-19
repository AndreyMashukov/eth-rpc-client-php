<?php

declare(strict_types=1);

namespace Amashukov\EthRpc;

final readonly class JsonRpcReply
{
    public function __construct(
        public mixed $result,
        public int $httpStatus,
    ) {}
}
