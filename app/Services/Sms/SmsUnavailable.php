<?php

namespace App\Services\Sms;

use RuntimeException;

/** Phase 13. A text that cannot be queued, with the reason shown to the school (never a provider detail). */
class SmsUnavailable extends RuntimeException {}
