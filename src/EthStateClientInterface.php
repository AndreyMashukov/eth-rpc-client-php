<?php

declare(strict_types=1);

namespace Amashukov\EthRpc;

use Amashukov\EthRpc\Vo\MinedReceipt;

interface EthStateClientInterface
{
    /**
     * Balance of the address in wei right after the block with this hash (EIP-1898, canonical chain only). An answer that is
     * not a hex quantity throws instead of reading as zero.
     *
     * @throws EthRpcException
     *
     * @return numeric-string
     */
    public function balanceAtBlock(string $address, string $blockHash): string;

    /**
     * Receipt of a mined transaction, or null while the node knows no receipt. An answer about another transaction, without an
     * explicit status or without its block throws instead of reading as a failed transaction.
     *
     * @throws EthRpcException
     */
    public function minedReceipt(string $hash): ?MinedReceipt;
}
