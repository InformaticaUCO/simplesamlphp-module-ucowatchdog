<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Transport;

/**
 * What a failed send did to the circuit breaker.
 */
enum FailureOutcome
{
    case Opened;
    /** A retry failed */
    case AlreadyOpen;
    /** The marker cannot be written: other requests keep sending */
    case NotShared;
}
