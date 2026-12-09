<?php

namespace App\Support\Rls;

use App\Jobs\Middleware\ApplyRlsJobContext;

/**
 * Opcional em jobs específicos. Limpeza global também em AppServiceProvider (Queue::after).
 */
trait AppliesRlsJobCleanup
{
    /** @return list<object> */
    public function middleware(): array
    {
        return [new ApplyRlsJobContext];
    }
}
