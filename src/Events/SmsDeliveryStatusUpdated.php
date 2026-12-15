<?php

namespace HoomanMirghasemi\Sms\Events;

use HoomanMirghasemi\Sms\Models\SmsReport;

/**
 * A provider told us a message changed state (e.g. Najva delivery webhook). Listen to this
 * to follow delivery in your own tables; the SmsReport row is already updated.
 */
class SmsDeliveryStatusUpdated
{
    public function __construct(public SmsReport $report, public int $status)
    {
    }
}
