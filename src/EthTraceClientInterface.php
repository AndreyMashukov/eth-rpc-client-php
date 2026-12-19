<?php

declare(strict_types=1);

namespace Amashukov\EthRpc;

use Amashukov\EthRpc\Vo\CallTrace;

interface EthTraceClientInterface
{
    /**
     * Every call the mined transaction made, the root call first (trace_transaction).
     *
     * A node without the method, an outage, an RPC error and an empty answer mean the trace is unavailable: a mined
     * transaction always has at least its root call. An answer that is not one whole call tree of this transaction is invalid.
     *
     * @throws EthTraceUnavailableException
     * @throws EthTraceInvalidException
     *
     * @return non-empty-list<CallTrace>
     */
    public function traceTransaction(string $hash): array;
}
