<?php

namespace LibreNMS\OS;

use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\OS;

class StarlinkApi extends OS implements OSPolling
{
    private const BASE_URL = 'https://starlink.com';
    private const TELEMETRY_TTL_SECONDS = 900;

    public static function normalizeTerminalId(?string $id): string
    {
        return strtolower(preg_replace('/^ut/i', '', trim((string) $id)));
    }

    public static function getFleetSnapshot(int $deviceId, bool $withTelemetry = true): array
    {
        $deviceModel = Device::find($deviceId);
        if (!$deviceModel) {
            return [];
        }

        $clientId = trim((string) $deviceModel->getAttrib('starlink_client_id'));
        $clientSecret = trim((string) $deviceModel->getAttrib('starlink_client_secret'));
        if ($clientId === '' || $clientSecret === '') {
            return [];
        }

        $tokenKey = "starlink_api_token_{$deviceId}";
        $token = Cache::get($tokenKey);

        $fetchToken = static function () use ($clientId, $clientSecret, $tokenKey): ?string {
            $resp = Http::asForm()->timeout(15)->post(self::BASE_URL . '/api/auth/connect/token', [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'grant_type' => 'client_credentials',
            ]);
            if (!$resp->successful()) {
                return null;
            }
            $tok = $resp->json('access_token');
            if ($tok) {
                Cache::put($tokenKey, $tok, 840);
            }
            return $tok ?: null;
        };

        if (!$token) {
            $token = $fetchToken();
        }
        if (!$token) {
            return [];
        }

        $apiGet = static function (string $path) use (&$token, $fetchToken): ?array {
            $resp = Http::withToken($token)->acceptJson()->timeout(20)->get(self::BASE_URL . $path);
            if ($resp->status() === 401) {
                $token = $fetchToken();
                if ($token) {
                    $resp = Http::withToken($token)->acceptJson()->timeout(20)->get(self::BASE_URL . $path);
                }
            }
            return $resp->successful() ? $resp->json() : null;
        };
        $serviceLines = [];
        $page = 0;
        do {
            $slResp = $apiGet("/api/public/v2/service-lines?limit=100&page={$page}");
            foreach ($slResp['content']['results'] ?? [] as $sl) {
                if (!empty($sl['serviceLineNumber'])) {
                    $serviceLines[(string) $sl['serviceLineNumber']] = $sl;
                }
            }
            $isLast = (bool) ($slResp['content']['isLastPage'] ?? true);
            $page++;
        } while (!$isLast && $page < 25);

        $terminals = [];
        $page = 0;
        do {
            $utResp = $apiGet("/api/public/v2/user-terminals?limit=100&page={$page}");
            foreach ($utResp['content']['results'] ?? [] as $ut) {
                $normId = self::normalizeTerminalId($ut['userTerminalId'] ?? '');
                if ($normId !== '') {
                    $ut['_normId'] = $normId;
                    $terminals[$normId] = $ut;
                }
            }
            $isLast = (bool) ($utResp['content']['isLastPage'] ?? true);
            $page++;
        } while (!$isLast && $page < 25);

        ksort($terminals);

        if (!$withTelemetry) {
            return [
                'terminals' => $terminals,
                'serviceLines' => $serviceLines,
            ];
        }

        $rollingKey = "starlink_rolling_telemetry_{$deviceId}";
        $rolling = Cache::get($rollingKey, ['rows' => [], 'ipv4' => [], 'uCols' => [], 'alertEnums' => []]);
        $now = time();

        for ($batch = 0; $batch < 4; $batch++) {
            $telemResp = Http::withToken($token)->acceptJson()->timeout(20)->post(self::BASE_URL . '/api/public/v2/telemetry/stream', [
                'batchSize' => 500,
                'maxLingerMs' => 500,
            ]);
            if ($telemResp->status() === 401) {
                $token = $fetchToken();
                if ($token) {
                    $telemResp = Http::withToken($token)->acceptJson()->timeout(20)->post(self::BASE_URL . '/api/public/v2/telemetry/stream', [
                        'batchSize' => 500,
                        'maxLingerMs' => 500,
                    ]);
                }
            }
            if (!$telemResp->successful()) {
                break;
            }
            $tJson = $telemResp->json();
            $values = $tJson['data']['values'] ?? [];
            if (!empty($tJson['data']['columnNamesByDeviceType']['u'])) {
                $rolling['uCols'] = array_flip($tJson['data']['columnNamesByDeviceType']['u']);
            }
            if (!empty($tJson['metadata']['enums']['AlertsByDeviceType']['u'])) {
                $rolling['alertEnums'] = $tJson['metadata']['enums']['AlertsByDeviceType']['u'];
            }
            $iCols = array_flip($tJson['data']['columnNamesByDeviceType']['i'] ?? []);

            foreach ($values as $row) {
                $dtype = $row[0] ?? '';
                $normId = self::normalizeTerminalId($row[2] ?? '');
                if ($normId === '') {
                    continue;
                }
                if ($dtype === 'u') {
                    $rolling['rows'][$normId] = ['seen_at' => $now, 'row' => $row];
                } elseif ($dtype === 'i' && isset($iCols['Ipv4']) && !empty($row[$iCols['Ipv4']])) {
                    $ipVal = $row[$iCols['Ipv4']]; $rolling['ipv4'][$normId] = is_array($ipVal) ? implode(', ', array_filter($ipVal)) : (string) $ipVal;
                }
            }
            if (count($values) < 500) {
                break;
            }
        }
        foreach ($rolling['rows'] as $normId => $entry) {
            if (($now - ($entry['seen_at'] ?? 0)) > self::TELEMETRY_TTL_SECONDS) {
                unset($rolling['rows'][$normId]);
            }
        }
        Cache::put($rollingKey, $rolling, self::TELEMETRY_TTL_SECONDS);

        $telemetryByUt = [];
        foreach ($rolling['rows'] as $normId => $entry) {
            $telemetryByUt[$normId] = $entry['row'];
        }

        $snapshot = [
            'terminals' => $terminals,
            'serviceLines' => $serviceLines,
            'telemetryByUt' => $telemetryByUt,
            'ipv4ByUt' => $rolling['ipv4'] ?? [],
            'uCols' => $rolling['uCols'] ?? [],
            'alertEnums' => $rolling['alertEnums'] ?? [],
        ];
        Cache::put("starlink_latest_telemetry_{$deviceId}", $snapshot, self::TELEMETRY_TTL_SECONDS);

        return $snapshot;
    }

    public static function buildPortEntry(array $ut, array $sl, ?array $tRow, array $uCols, string $ipv4 = '', ?int $inOctets = null, ?int $outOctets = null): array
    {
        $rawUtId = (string) ($ut['userTerminalId'] ?? $ut['_normId'] ?? '');
        $slNum = (string) ($ut['serviceLineNumber'] ?? '');
        $nick = trim((string) ($ut['nickname'] ?? ''));
        if ($nick === '') {
            $nick = trim((string) ($sl['nickname'] ?? ''));
        }
        $kitSerial = trim((string) ($ut['kitSerialNumber'] ?? ''));
        if ($nick !== '') {
            $ifName = $nick;
        } elseif ($kitSerial !== '') {
            $ifName = $kitSerial;
        } elseif ($slNum !== '') {
            $ifName = $slNum;
        } else {
            $ifName = $rawUtId;
        }

        $isActive = ($slNum !== '') ? (bool) ($sl['active'] ?? true) : false;
        $dropRate = ($tRow !== null && isset($uCols['PingDropRateAvg'])) ? (float) $tRow[$uCols['PingDropRateAvg']] : null;
        $latency = ($tRow !== null && isset($uCols['PingLatencyMsAvg'])) ? round((float) $tRow[$uCols['PingLatencyMsAvg']], 1) : null;
        $obstr = ($tRow !== null && isset($uCols['ObstructionPercentTime'])) ? round(((float) $tRow[$uCols['ObstructionPercentTime']]) * 100, 2) : null;
        $sigQual = ($tRow !== null && isset($uCols['SignalQuality'])) ? round(((float) $tRow[$uCols['SignalQuality']]) * 100, 0) : null;
        $isOnline = $isActive && ($tRow !== null) && ($dropRate === null || $dropRate < 0.95);

        $aliasParts = [];
        if ($slNum !== '') { $aliasParts[] = "SL: {$slNum}"; }
        if ($kitSerial !== '') { $aliasParts[] = "Kit: {$kitSerial}"; }
        if ($ipv4 !== '') { $aliasParts[] = "IP: {$ipv4}"; }
        if ($latency !== null && $isOnline) { $aliasParts[] = "Ping: {$latency}ms"; }
        if ($dropRate !== null && $dropRate > 0) { $aliasParts[] = 'Loss: ' . round($dropRate * 100, 1) . '%'; }
        if ($obstr !== null) { $aliasParts[] = "Obstr: {$obstr}%"; }
        if ($sigQual !== null && $isOnline) { $aliasParts[] = "Sig: {$sigQual}%"; }

        $entry = [
            'ifName' => $ifName,
            'ifDescr' => $ifName,
            'ifAlias' => implode(' | ', $aliasParts),
            'ifType' => 'propPointToPointSerial',
            'ifAdminStatus' => $isActive ? 'up' : 'down',
            'ifOperStatus' => $isOnline ? 'up' : 'down',
            'ifSpeed' => 1000000000,
            'ifHighSpeed' => 1000,
        ];
        if ($inOctets !== null && $outOctets !== null) {
            $entry['ifInOctets'] = $inOctets;
            $entry['ifOutOctets'] = $outOctets;
            $entry['ifInErrors'] = 0;
            $entry['ifOutErrors'] = 0;
        }
        return $entry;
    }
    public function pollOS(DataStorageInterface $datastore): void
    {
        $deviceModel = $this->getDevice();
        $cached = Cache::get('starlink_latest_telemetry_' . $deviceModel->device_id);
        if (!is_array($cached) || !isset($cached['uCols']['ActiveAlerts'])) {
            return;
        }

        $terminals = $cached['terminals'] ?? [];
        $telemetryByUt = $cached['telemetryByUt'] ?? [];
        $uCols = $cached['uCols'] ?? [];
        $alertEnums = $cached['alertEnums'] ?? [];

        $currentAlerts = [];
        foreach ($telemetryByUt as $normId => $row) {
            $codes = $row[$uCols['ActiveAlerts']] ?? [];
            if (!is_array($codes)) {
                continue;
            }
            $ut = $terminals[$normId] ?? [];
            $rawUtId = (string) ($ut['userTerminalId'] ?? $normId);
            $nick = trim((string) ($ut['nickname'] ?? $rawUtId));
            foreach ($codes as $code) {
                $label = $alertEnums[(string) $code] ?? "alert_code_{$code}";
                $currentAlerts["{$normId}:{$code}"] = "{$nick} ({$rawUtId}): {$label}";
            }
        }

        $prevJson = $deviceModel->getAttrib('starlink_active_alerts');
        $prevAlerts = is_string($prevJson) && $prevJson !== '' ? (json_decode($prevJson, true) ?: []) : [];

        foreach ($currentAlerts as $key => $desc) {
            if (!isset($prevAlerts[$key])) {
                Eventlog::log("Starlink Alert Raised - {$desc}", $deviceModel, 'interface', Severity::Warning);
            }
        }
        foreach ($prevAlerts as $key => $desc) {
            if (!isset($currentAlerts[$key])) {
                Eventlog::log("Starlink Alert Cleared - {$desc}", $deviceModel, 'interface', Severity::Ok);
            }
        }
        $deviceModel->setAttrib('starlink_active_alerts', json_encode($currentAlerts));
    }
}
