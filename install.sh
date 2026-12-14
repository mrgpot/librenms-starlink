#!/usr/bin/env bash
set -euo pipefail
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="${LIBRENMS_DIR:-/opt/librenms}"

echo "Installing Starlink Enterprise API support from ${REPO_DIR} into ${APP_DIR}..."

mkdir -p "${APP_DIR}/LibreNMS/Modules"

ln -sfn "${REPO_DIR}/includes/definitions/starlink-api.yaml" "${APP_DIR}/resources/definitions/os_detection/starlink-api.yaml"
ln -sfn "${REPO_DIR}/includes/definitions/discovery/starlink-api.yaml" "${APP_DIR}/resources/definitions/os_discovery/starlink-api.yaml"
ln -sfn "${REPO_DIR}/includes/discovery/ports/starlink-api.inc.php" "${APP_DIR}/includes/discovery/ports/starlink-api.inc.php"
ln -sfn "${REPO_DIR}/includes/polling/ports/os/starlink-api.inc.php" "${APP_DIR}/includes/polling/ports/os/starlink-api.inc.php"
ln -sfn "${REPO_DIR}/LibreNMS/OS/StarlinkApi.php" "${APP_DIR}/LibreNMS/OS/StarlinkApi.php"
ln -sfn "${REPO_DIR}/LibreNMS/Modules/Ports.php" "${APP_DIR}/LibreNMS/Modules/Ports.php"

if [ -f "${REPO_DIR}/html/images/os/starlink-api.png" ]; then
    cp -f "${REPO_DIR}/html/images/os/starlink-api.png" "${APP_DIR}/html/images/os/starlink-api.png"
    chown librenms:librenms "${APP_DIR}/html/images/os/starlink-api.png" 2>/dev/null || true
fi

php -r '
    $f = $argv[1] . "/includes/discovery/ports.inc.php";
    $s = file_get_contents($f);
    $snmpBlock = "\$port_stats = [];\n"
        . "\$port_stats = snmpwalk_cache_oid(\$device, \x27ifDescr\x27, \$port_stats, \x27IF-MIB\x27, null, \$descrSnmpFlags);\n"
        . "\$port_stats = snmpwalk_cache_oid(\$device, \x27ifName\x27, \$port_stats, \x27IF-MIB\x27);\n"
        . "\$port_stats = snmpwalk_cache_oid(\$device, \x27ifAlias\x27, \$port_stats, \x27IF-MIB\x27);\n"
        . "\$port_stats = snmpwalk_cache_oid(\$device, \x27ifType\x27, \$port_stats, \x27IF-MIB\x27, null, \$typeSnmpFlags);\n"
        . "\$port_stats = snmpwalk_cache_oid(\$device, \x27ifOperStatus\x27, \$port_stats, \x27IF-MIB\x27, null, \$operStatusSnmpFlags);";
    $starlinkBlock = "\$port_stats = [];\n"
        . "if (\$device[\x27os\x27] === \x27starlink-api\x27) {\n"
        . "    require base_path(\x27includes/discovery/ports/starlink-api.inc.php\x27);\n"
        . "} else {\n"
        . "    \$port_stats = snmpwalk_cache_oid(\$device, \x27ifDescr\x27, \$port_stats, \x27IF-MIB\x27, null, \$descrSnmpFlags);\n"
        . "    \$port_stats = snmpwalk_cache_oid(\$device, \x27ifName\x27, \$port_stats, \x27IF-MIB\x27);\n"
        . "    \$port_stats = snmpwalk_cache_oid(\$device, \x27ifAlias\x27, \$port_stats, \x27IF-MIB\x27);\n"
        . "    \$port_stats = snmpwalk_cache_oid(\$device, \x27ifType\x27, \$port_stats, \x27IF-MIB\x27, null, \$typeSnmpFlags);\n"
        . "    \$port_stats = snmpwalk_cache_oid(\$device, \x27ifOperStatus\x27, \$port_stats, \x27IF-MIB\x27, null, \$operStatusSnmpFlags);\n"
        . "}";
    if (strpos($s, "starlink-api.inc.php") === false && strpos($s, $snmpBlock) !== false) {
        $s = str_replace($snmpBlock, $starlinkBlock, $s);
        file_put_contents($f, $s);
    }

    $pf = $argv[1] . "/includes/polling/ports.inc.php";
    $ps = file_get_contents($pf);
    $target = "} elseif (\$device[\x27os\x27] === \x27exalink-fusion\x27) {\n    require \x27ports/exalink-fusion.inc.php\x27;";
    $replacement = $target . "\n} elseif (\$device[\x27os\x27] === \x27starlink-api\x27) {\n    require \x27ports/os/starlink-api.inc.php\x27;";
    if (strpos($ps, "ports/os/starlink-api.inc.php") === false) {
        $ps = str_replace($target, $replacement, $ps);
        file_put_contents($pf, $ps);
    }
' "${APP_DIR}"

php -r '
    $rf = $argv[1] . "/LibreNMS/Exceptions/RrdException.php";
    if (is_file($rf)) {
        $rs = file_get_contents($rf);
        $rrdTarget = "if (str_contains(\$error, \x27No such file\x27)) {";
        $rrdReplacement = "if (str_contains(\$error, \x27No such file\x27) || str_contains(\$error, \x27stat failed with error 0\x27)) {";
        if (strpos($rs, "stat failed with error 0") === false && strpos($rs, $rrdTarget) !== false) {
            $rs = str_replace($rrdTarget, $rrdReplacement, $rs);
            file_put_contents($rf, $rs);
        }
    }
' "${APP_DIR}"

rm -f "${APP_DIR}/bootstrap/cache/os_defs.json" "${APP_DIR}/cache/os_defs.cache"

echo "Starlink Enterprise API installation complete."
