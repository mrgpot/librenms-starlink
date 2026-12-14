<?php

namespace LibreNMS\Modules;

use App\Models\Device;
use LibreNMS\Enum\PollingMethodType;

class Ports extends LegacyModule
{
    public function __construct()
    {
        parent::__construct('ports');
    }

    public function pollingMethods(Device $device): array
    {
        if ($device->os === 'starlink-api') {
            return [PollingMethodType::Icmp, PollingMethodType::Snmp];
        }

        return parent::pollingMethods($device);
    }
}
