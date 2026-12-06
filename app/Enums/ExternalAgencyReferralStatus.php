<?php

namespace App\Enums;

enum ExternalAgencyReferralStatus: string
{
    case Pending = 'pending';
    case Contacted = 'contacted';
    case AwaitingResponse = 'awaiting_response';
    case Resolved = 'resolved';
    case UnableToReach = 'unable_to_reach';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending contact',
            self::Contacted => 'Contacted',
            self::AwaitingResponse => 'Awaiting response',
            self::Resolved => 'Resolved by agency',
            self::UnableToReach => 'Unable to reach',
        };
    }
}
