<?php

declare(strict_types=1);

namespace Amashukov\EthRpc\Vo;

final readonly class MinedReceipt
{
    /**
     * @param numeric-string $fee decimal wei the sender paid, blob gas included
     */
    public function __construct(
        public string $hash,
        public bool $succeeded,
        public string $blockHash,
        public int $blockNumber,
        public string $from,
        public ?string $to,
        public string $fee,
    ) {}
}
