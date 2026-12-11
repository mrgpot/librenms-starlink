<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

$port_stats = is_array($port_stats ?? null) ? $port_stats : [];
$deviceModel = \App\Models\Device::find($device['device_id']);
if (!$deviceModel) {
    return;
}

$clientId = trim((string) $deviceModel->getAttrib('starlink_client_id'));
$clientSecret = trim((string) $deviceModel->getAttrib('starlink_client_secret'));
if ($clientId === '' || $clientSecret === '') {
    return;
}
$base = 'https://starlink.com';

$cacheKey = 'starlink_api_token_' . $device['device_id'];
$token = Cache::get($cacheKey);

$fetchToken = function () use ($clientId, $clientSecret, $cacheKey) {
    $resp = Http::asForm()->timeout(15)->post($base . '/api/auth/connect/token', [
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'grant_type' => 'client_credentials',
    ]);
    if (!$resp->successful()) {
        return null;
    }
    $tok = $resp->json('access_token');
    if ($tok) {
        Cache::put($cacheKey, $tok, 840);
    }
    return $tok;
};

if (!$token) {
    $token = $fetchToken();
}
if (!$token) {
    return;
}

$apiGet = function (string $url) use (&$token, $fetchToken) {
    $resp = Http::withToken($token)->acceptJson()->timeout(20)->get($url);
    if ($resp->status() === 401) {
        $token = $fetchToken();
        if ($token) {
            $resp = Http::withToken($token)->acceptJson()->timeout(20)->get($url);
        }
    }
    return $resp->successful() ? $resp->json() : null;
};

// 1. Fetch Service Lines (paginated)
$serviceLines = [];
$page = 0;
do {
    $slResp = $apiGet($base . "/api/public/v2/service-lines?limit=100&page={$page}");
    $items = $slResp['content']['results'] ?? [];
    foreach ($items as $sl) {
        if (!empty($sl['serviceLineNumber'])) {
            $serviceLines[$sl['serviceLineNumber']] = $sl;
        }
    }
    $isLast = (bool) ($slResp['content']['isLastPage'] ?? true);
    $page++;
} while (!$isLast && $page < 20);

// 2. Fetch User Terminals (paginated)
$terminals = [];
$page = 0;
do {
    $utResp = $apiGet($base . "/api/public/v2/user-terminals?limit=100&page={$page}");
    $items = $utResp['content']['results'] ?? [];
    foreach ($items as $ut) {
        if (!empty($ut['userTerminalId'])) {
            $terminals[$ut['userTerminalId']] = $ut;
        }
    }
    $isLast = (bool) ($utResp['content']['isLastPage'] ?? true);
    $page++;
} while (!$isLast && $page < 20);

// 3. Fetch Telemetry Stream batch
$telemResp = Http::withToken($token)->acceptJson()->timeout(20)->post($base . '/api/public/v2/telemetry/stream', [
    'batchSize' => 500,
    'maxLingerMs' => 1500,
]);
if ($telemResp->status() === 401) {
    $token = $fetchToken();
    if ($token) {
        $telemResp = Http::withToken($token)->acceptJson()->timeout(20)->post($base . '/api/public/v2/telemetry/stream', [
            'batchSize' => 500,
            'maxLingerMs' => 1500,
        ]);
    }
}

$telemetryByUt = [];
$ipv4ByUt = [];
$alertEnums = [];

if ($telemResp->successful()) {
    $tJson = $telemResp->json();
    $uCols = array_flip($tJson['data']['columnNamesByDeviceType']['u'] ?? []);
    $iCols = array_flip($tJson['data']['columnNamesByDeviceType']['i'] ?? []);
    $alertEnums = $tJson['metadata']['enums']['AlertsByDeviceType']['u'] ?? [];

    foreach ($tJson['data']['values'] ?? [] as $row) {
        $dtype = $row[0] ?? '';
        $devId = $row[2] ?? '';
        if ($dtype === 'u' && $devId !== '') {
            $telemetryByUt[$devId] = $row;
        } elseif ($dtype === 'i' && $devId !== '' && isset($iCols['Ipv4'])) {
            $ipv4ByUt[$devId] = $row[$iCols['Ipv4']] ?? '';
        }
    }
}

// Cache latest telemetry & alert enums for StarlinkApi::pollOS() Eventlog processing
Cache::put('starlink_latest_telemetry_' . $device['device_id'], [
    'terminals' => $terminals,
    'serviceLines' => $serviceLines,
    'telemetryByUt' => $telemetryByUt,
    'uCols' => $uCols ?? [],
    'alertEnums' => $alertEnums,
], 600);

// 4. Build deterministic synthetic ports sorted by userTerminalId
ksort($terminals);
$idx = 0;
foreach ($terminals as $utId => $ut) {
    $idx++;
    $ifIndex = 1000 + $idx;
    $slNum = (string) ($ut['serviceLineNumber'] ?? '');
    $sl = $serviceLines[$slNum] ?? [];

    $nick = trim((string) ($ut['nickname'] ?? ''));
    if ($nick === '') {
        $nick = trim((string) ($sl['nickname'] ?? ''));
    }
    $ifName = ($nick !== '') ? "{$nick} ({$utId})" : $utId;

    $isActive = ($slNum !== '') ? (bool) ($sl['active'] ?? true) : false;
    $tRow = $telemetryByUt[$utId] ?? null;
    $isOnline = $isActive && ($tRow !== null);

    $dlMbps = ($tRow !== null && isset($uCols['DownlinkThroughput'])) ? (float) $tRow[$uCols['DownlinkThroughput']] : 0.0;
    $ulMbps = ($tRow !== null && isset($uCols['UplinkThroughput'])) ? (float) $tRow[$uCols['UplinkThroughput']] : 0.0;
    $latency = ($tRow !== null && isset($uCols['PingLatencyMsAvg'])) ? round((float) $tRow[$uCols['PingLatencyMsAvg']], 1) : null;
    $obstr = ($tRow !== null && isset($uCols['ObstructionPercentTime'])) ? round(((float) $tRow[$uCols['ObstructionPercentTime']]) * 100, 2) : null;
    $swVer = ($tRow !== null && isset($uCols['RunningSoftwareVersion'])) ? (string) $tRow[$uCols['RunningSoftwareVersion']] : '';

    // Integrate Mbps * 300s / 8 into cumulative byte counters for LibreNMS RRD rate calculation
    $counterKey = "starlink_octets_{$device['device_id']}_{$utId}";
    $prevCounters = Cache::get($counterKey, ['in' => 0, 'out' => 0]);
    $inOctets = (int) ($prevCounters['in'] + round(($dlMbps * 1000000 / 8) * 300));
    $outOctets = (int) ($prevCounters['out'] + round(($ulMbps * 1000000 / 8) * 300));
    Cache::forever($counterKey, ['in' => $inOctets, 'out' => $outOctets]);

    $aliasParts = [];
    if ($slNum !== '') {
        $aliasParts[] = "SL: {$slNum}";
    }
    if (!empty($ut['kitSerialNumber'])) {
        $aliasParts[] = 'Kit: ' . $ut['kitSerialNumber'];
    }
    if (!empty($ipv4ByUt[$utId])) {
        $aliasParts[] = 'IP: ' . $ipv4ByUt[$utId];
    }
    if ($latency !== null) {
        $aliasParts[] = "Ping: {$latency}ms";
    }
    if ($obstr !== null) {
        $aliasParts[] = "Obstr: {$obstr}%";
    }
    if ($swVer !== '') {
        $aliasParts[] = "SW: {$swVer}";
    }

    $port_stats[$ifIndex] = [
        'ifName' => $ifName,
        'ifDescr' => $ifName,
        'ifAlias' => implode(' | ', $aliasParts),
        'ifType' => 'propPointToPointSerial',
        'ifAdminStatus' => $isActive ? 'up' : 'down',
        'ifOperStatus' => $isOnline ? 'up' : 'down',
        'ifSpeed' => 1000000000,
        'ifHighSpeed' => 1000,
        'ifInOctets' => $inOctets,
        'ifOutOctets' => $outOctets,
        'ifInErrors' => 0,
        'ifOutErrors' => 0,
    ];
}
