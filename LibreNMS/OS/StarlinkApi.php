<?php

namespace LibreNMS\OS;

use App\Models\Eventlog;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\OS;

class StarlinkApi extends OS implements OSPolling
{
    public function pollOS(DataStorageInterface $datastore): void
    {
        $deviceModel = $this->getDevice();
        $cached = Cache::get('starlink_latest_telemetry_' . $deviceModel->device_id);
        if (!is_array($cached)) {
            return;
        }

        $terminals = $cached['terminals'] ?? [];
        $telemetryByUt = $cached['telemetryByUt'] ?? [];
        $uCols = $cached['uCols'] ?? [];
        $alertEnums = $cached['alertEnums'] ?? [];

        if (!isset($uCols['ActiveAlerts'])) {
            return;
        }

        $currentAlerts = [];
        foreach ($telemetryByUt as $utId => $row) {
            $codes = $row[$uCols['ActiveAlerts']] ?? [];
            if (!is_array($codes)) {
                continue;
            }
            $ut = $terminals[$utId] ?? [];
            $nick = trim((string) ($ut['nickname'] ?? $utId));

            foreach ($codes as $code) {
                $key = "{$utId}:{$code}";
                $label = $alertEnums[(string) $code] ?? "alert_code_{$code}";
                $currentAlerts[$key] = "{$nick} ({$utId}): {$label}";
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
