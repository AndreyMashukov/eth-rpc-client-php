<?php

declare(strict_types=1);

namespace Amashukov\EthRpc\Vo;

final readonly class CallTrace
{
    /**
     * @param list<int>      $path     position in the call tree, empty for the root call
     * @param numeric-string $value    decimal wei the call carries
     * @param ?string        $callType call, delegatecall, staticcall or callcode; null for a creation and a self-destruct
     * @param ?string        $to       the called, created or refunded address; null for a creation that failed
     */
    public function __construct(
        public array $path,
        public CallTraceType $type,
        public ?string $callType,
        public string $from,
        public ?string $to,
        public string $value,
        public bool $failed,
        public int $children,
        public string $transactionHash,
        public string $blockHash,
        public int $blockNumber,
    ) {}

    public function isRoot(): bool
    {
        return [] === $this->path;
    }
}
