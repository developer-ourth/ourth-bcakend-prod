<?php

namespace App\Services\Marketing;

use RuntimeException;

/** Meta asked us to slow down (or was unreachable): retry later, don't mark the message failed. */
class WhatsAppRateLimited extends RuntimeException
{
}
