<?php

use Illuminate\Support\Facades\Cache;
use LibreNMS\OS\StarlinkApi;

$port_stats = is_array($port_stats ?? null) ? $port_stats : [];
$deviceId = (int) $device['device_id'];
$snapshot = StarlinkApi::getFleetSnapshot($deviceId, true);

$terminals = $snapshot['terminals'] ?? [];
$serviceLines = $snapshot['serviceLines'] ?? [];
$telemetryByUt = $snapshot['telemetryByUt'] ?? [];
$ipv4ByUt = $snapshot['ipv4ByUt'] ?? [];
$uCols = $snapshot['uCols'] ?? [];

$idx = 0;
foreach ($terminals as $normId => $ut) {
    $idx++;
    $slNum = (string) ($ut['serviceLineNumber'] ?? '');
    $tRow = $telemetryByUt[$normId] ?? null;

    $dlMbps = ($tRow !== null && isset($uCols['DownlinkThroughput'])) ? max(0.0, (float) $tRow[$uCols['DownlinkThroughput']]) : 0.0;
    $ulMbps = ($tRow !== null && isset($uCols['UplinkThroughput'])) ? max(0.0, (float) $tRow[$uCols['UplinkThroughput']]) : 0.0;

    $counterKey = "starlink_octets_{$deviceId}_{$normId}";
    $prevCounters = Cache::get($counterKey, ['in' => 0, 'out' => 0]);
    $inOctets = (int) ($prevCounters['in'] + round(($dlMbps * 1000000 / 8) * 300));
    $outOctets = (int) ($prevCounters['out'] + round(($ulMbps * 1000000 / 8) * 300));
    Cache::forever($counterKey, ['in' => $inOctets, 'out' => $outOctets]);

    $port_stats[1000 + $idx] = StarlinkApi::buildPortEntry($ut, $serviceLines[$slNum] ?? [], $tRow, $uCols, (string) ($ipv4ByUt[$normId] ?? ''), $inOctets, $outOctets);
}
