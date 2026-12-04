<?php

namespace License\Services;

/** Why a free trial was not started, in words the app shows as they are (see Trials). */
final class TrialRefused extends \RuntimeException
{
    public string $reason;
    public int $status;

    public function __construct(string $reason, string $message, int $status)
    {
        parent::__construct($message);
        $this->reason = $reason;
        $this->status = $status;
    }
}
