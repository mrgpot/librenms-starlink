<?php

use LibreNMS\OS\StarlinkApi;

$port_stats = is_array($port_stats ?? null) ? $port_stats : [];
$snapshot = StarlinkApi::getFleetSnapshot((int) $device['device_id'], false);
$terminals = $snapshot['terminals'] ?? [];
$serviceLines = $snapshot['serviceLines'] ?? [];

$idx = 0;
foreach ($terminals as $normId => $ut) {
    $idx++;
    $slNum = (string) ($ut['serviceLineNumber'] ?? '');
    $port_stats[1000 + $idx] = StarlinkApi::buildPortEntry($ut, $serviceLines[$slNum] ?? [], null, []);
}
