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
ln -sfn "${REPO_DIR}/LibreNMS/Modules/Os.php" "${APP_DIR}/LibreNMS/Modules/Os.php"

if [ -f "${REPO_DIR}/html/images/os/starlink-api.png" ]; then
    cp -f "${REPO_DIR}/html/images/os/starlink-api.png" "${APP_DIR}/html/images/os/starlink-api.png"
    chown librenms:librenms "${APP_DIR}/html/images/os/starlink-api.png" 2>/dev/null || true
fi

php -r '
    $f = $argv[1] . "/includes/discovery/ports.inc.php";
    $s = file_get_contents($f);
    $hook = "\nif (\$device[\"os\"] == \"starlink-api\") {\n    require base_path(\"includes/discovery/ports/starlink-api.inc.php\");\n}\n";
    if (strpos($s, "starlink-api.inc.php") === false) {
        $s = str_replace("//Get Bison ports", $hook . "\n//Get Bison ports", $s);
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

rm -f "${APP_DIR}/bootstrap/cache/os_defs.json" "${APP_DIR}/cache/os_defs.cache"

echo "Starlink Enterprise API installation complete."
