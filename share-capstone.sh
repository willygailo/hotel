#!/usr/bin/env bash
# ==============================================================================
# 🏨 MARVELOUS HOTEL & DORMITORY — ONE-CLICK CAPSTONE LIVE SHARING SCRIPT
# File: share-capstone.sh (Project Root Standalone Launcher)
# Engine: Cloudflare Tunnel, Ngrok Fallback, Local Wi-Fi / LAN, & Terminal QR
# Architecture: 3-Tier Stack (frontend/ + backend/ Slim 4 API + database/ MySQL)
#               Phone/Laptop/PC Guest Website + Laptop/PC-Only Staff & Admin
# ==============================================================================

set -e

# ------------------------------------------------------------------------------
# 1. Resolve Project Root Directory Dynamically (Symlink-Safe)
# ------------------------------------------------------------------------------
SOURCE="${BASH_SOURCE[0]}"
while [ -h "$SOURCE" ]; do
    DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"
    SOURCE="$(readlink "$SOURCE")"
    [[ $SOURCE != /* ]] && SOURCE="$DIR/$SOURCE"
done
CURRENT_DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"

if [ -f "$CURRENT_DIR/frontend/pages/index.php" ] || [ -f "$CURRENT_DIR/index.php" ]; then
    HOTEL_DIR="$CURRENT_DIR"
elif [ -f "$CURRENT_DIR/../frontend/pages/index.php" ] || [ -f "$CURRENT_DIR/../index.php" ]; then
    HOTEL_DIR="$(cd "$CURRENT_DIR/.." && pwd)"
else
    HOTEL_DIR="/opt/lampp/htdocs/hotel"
fi

cd "$HOTEL_DIR"

PID_FILE="/tmp/hotel_tunnel.pid"
MODE_FILE="/tmp/hotel_tunnel.mode"
CF_LOG="/tmp/cloudflared.log"
NGROK_LOG="/tmp/ngrok.log"

# ------------------------------------------------------------------------------
# 2. Shared Helpers (PHP CLI, Local IP, Port/Base-Path Detection, Permissions)
# ------------------------------------------------------------------------------
resolve_php_bin() {
    if [ -x "/opt/lampp/bin/php" ]; then
        echo "/opt/lampp/bin/php"
    elif command -v php &>/dev/null; then
        command -v php
    else
        echo ""
    fi
}

detect_local_ip() {
    local ip=""
    # Prefer the active default-route interface (e.g. wlan0) over docker0/lxcbr0/tun0
    if command -v ip &>/dev/null; then
        ip=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") {print $(i+1); exit}}' || true)
    fi
    if [ -z "$ip" ]; then
        ip=$(hostname -I 2>/dev/null | awk '{print $1}' || true)
    fi
    if [ -z "$ip" ] && command -v ip &>/dev/null; then
        ip=$(ip -4 addr show scope global 2>/dev/null | grep -oE 'inet [0-9]+(\.[0-9]+){3}' | awk '{print $2}' | head -n 1 || true)
    fi
    echo "${ip:-127.0.0.1}"
}

QR_PNG_FILE="$HOTEL_DIR/LIVE_QR.png"

render_live_qr() {
    local url="$1"
    if [ -z "$url" ] || ! command -v qrencode &>/dev/null; then
        return 0
    fi

    # Save crisp high-res PNG QR code (distortion-free fallback for any phone camera)
    qrencode -o "$QR_PNG_FILE" -s 10 -m 4 -l M "$url" 2>/dev/null || true
    chmod 666 "$QR_PNG_FILE" 2>/dev/null || true

    echo "📱 Scan QR Code (Main Hotel Website):"
    # ANSIUTF8 renders explicit black-on-white blocks on both dark and light terminals
    qrencode -t ANSIUTF8 -l M -m 2 "$url" 2>/dev/null || qrencode -t UTF8 -l M -m 2 "$url"
    if [ -f "$QR_PNG_FILE" ]; then
        local qr_preview_url="http://localhost${BASE_PATH}/LIVE_QR.png"
        [ "$TARGET_PORT" != "80" ] && qr_preview_url="http://localhost:${TARGET_PORT}${BASE_PATH}/LIVE_QR.png"
        echo "🖼️  HD QR Image (Kung malabo sa terminal): $qr_preview_url"
    fi
}

# Wait until a newly created Cloud Tunnel is registered, DNS-propagated, and serves HTTP 200/302
# so phones never hit NXDOMAIN / 530 / 502 errors when scanning the QR code immediately.
wait_for_tunnel_ready() {
    local url="$1"
    local engine="$2"
    local test_url="${url}${BASE_PATH}/"
    local host="${url#https://}"
    host="${host#http://}"
    host="${host%%/*}"

    if [ "$engine" = "Cloudflare" ]; then
        # 1. Wait for Cloudflare edge tunnel connection registration
        local reg_ok=0
        for _ in $(seq 1 12); do
            if [ -f "$CF_LOG" ] && grep -q 'Registered tunnel connection' "$CF_LOG" 2>/dev/null; then
                reg_ok=1
                break
            fi
            if [ -n "$TUNNEL_PID" ] && ! kill -0 "$TUNNEL_PID" 2>/dev/null; then
                return 1
            fi
            sleep 1
        done
        if [ "$reg_ok" -ne 1 ]; then
            return 1
        fi

        # 2. Wait for public DNS (1.1.1.1 / 8.8.8.8) BEFORE querying system DNS to avoid NXDOMAIN cache poisoning
        local dns_ip=""
        if command -v dig &>/dev/null; then
            for _ in $(seq 1 15); do
                dns_ip=$(dig +short "$host" @1.1.1.1 2>/dev/null | grep -E '^[0-9]+(\.[0-9]+){3}$' | head -n 1 || true)
                if [ -z "$dns_ip" ]; then
                    dns_ip=$(dig +short "$host" @8.8.8.8 2>/dev/null | grep -E '^[0-9]+(\.[0-9]+){3}$' | head -n 1 || true)
                fi
                [ -n "$dns_ip" ] && break
                sleep 1
            done
        else
            sleep 4
        fi

        # 3. Verify end-to-end HTTP 200/302 through Cloudflare edge
        local code=""
        for _ in $(seq 1 10); do
            if [ -n "$dns_ip" ]; then
                code=$(curl -s -o /dev/null -w "%{http_code}" --connect-timeout 4 --max-time 7 --resolve "${host}:443:${dns_ip}" "$test_url" 2>/dev/null || true)
            else
                code=$(curl -s -o /dev/null -w "%{http_code}" --connect-timeout 4 --max-time 7 "$test_url" 2>/dev/null || true)
            fi
            if [ "$code" = "200" ] || [ "$code" = "302" ]; then
                return 0
            fi
            sleep 1
        done
        return 1
    fi

    if [ "$engine" = "Ngrok" ]; then
        local code=""
        for _ in $(seq 1 10); do
            code=$(curl -s -o /dev/null -w "%{http_code}" --connect-timeout 4 --max-time 7 -H "ngrok-skip-browser-warning: true" "$test_url" 2>/dev/null || true)
            if [ "$code" = "200" ] || [ "$code" = "302" ]; then
                return 0
            fi
            sleep 1
        done
        return 1
    fi

    return 0
}

# Sets global Web Server variables: WEB_ONLINE (0/1), TARGET_PORT, BASE_PATH, WEB_HTTP_CODE
TARGET_PORT="80"
BASE_PATH="/hotel"
WEB_ONLINE=0
WEB_HTTP_CODE="000"

probe_hotel_base() {
    local port="$1"
    local base="$2"
    local root_url="http://localhost:${port}${base}"
    if [ "$port" = "80" ]; then
        root_url="http://localhost${base}"
    fi

    local main_code staff_code
    main_code=$(curl --noproxy '*' -s -o /dev/null -w "%{http_code}" --connect-timeout 2 --max-time 4 "${root_url}/index.php" 2>/dev/null || true)
    if [ "$main_code" != "200" ] && [ "$main_code" != "302" ]; then
        return 1
    fi

    # Verify /staff/login.php also resolves so XAMPP /dashboard/ or unrelated apps on :8080 never false-match
    staff_code=$(curl --noproxy '*' -s -o /dev/null -w "%{http_code}" --connect-timeout 2 --max-time 4 "${root_url}/staff/login.php" 2>/dev/null || true)
    if [ "$staff_code" = "200" ] || [ "$staff_code" = "302" ]; then
        TARGET_PORT="$port"
        BASE_PATH="$base"
        WEB_ONLINE=1
        WEB_HTTP_CODE="$main_code"
        return 0
    fi
    return 1
}

detect_web_endpoint() {
    WEB_ONLINE=0
    WEB_HTTP_CODE="000"
    if probe_hotel_base "80" "/hotel"; then return 0; fi
    if probe_hotel_base "80" ""; then return 0; fi
    if probe_hotel_base "8080" "/hotel"; then return 0; fi
    if probe_hotel_base "8080" ""; then return 0; fi

    # Fallback defaults when offline (standard XAMPP /opt/lampp/htdocs/hotel)
    TARGET_PORT="80"
    BASE_PATH="/hotel"
    WEB_HTTP_CODE=$(curl --noproxy '*' -s -o /dev/null -w "%{http_code}" --connect-timeout 2 --max-time 3 "http://localhost/hotel/index.php" 2>/dev/null || true)
    return 1
}

stop_active_tunnels() {
    if [ -f "$PID_FILE" ]; then
        local old_pid
        old_pid=$(cat "$PID_FILE" 2>/dev/null || true)
        if [ -n "$old_pid" ]; then
            kill "$old_pid" 2>/dev/null || true
        fi
    fi
    pkill -f "cloudflared tunnel" 2>/dev/null || true
    pkill -f "ngrok http" 2>/dev/null || true
    rm -f "$PID_FILE" "$MODE_FILE" "$CF_LOG" "$NGROK_LOG" 2>/dev/null || true
}

ensure_runtime_permissions() {
    mkdir -p \
        "$HOTEL_DIR/uploads/avatars" \
        "$HOTEL_DIR/uploads/documents" \
        "$HOTEL_DIR/uploads/ids" \
        "$HOTEL_DIR/uploads/proofs" \
        "$HOTEL_DIR/uploads/rooms" \
        "$HOTEL_DIR/logs" \
        "$HOTEL_DIR/storage/logs" \
        "$HOTEL_DIR/storage/sessions" \
        "$HOTEL_DIR/storage/cache/avatars" 2>/dev/null || true

    # Grant write permissions only to runtime directories (preserving storage/*.key & .htaccess security)
    chmod 777 \
        "$HOTEL_DIR/uploads" \
        "$HOTEL_DIR/uploads/avatars" \
        "$HOTEL_DIR/uploads/documents" \
        "$HOTEL_DIR/uploads/ids" \
        "$HOTEL_DIR/uploads/proofs" \
        "$HOTEL_DIR/uploads/rooms" \
        "$HOTEL_DIR/logs" \
        "$HOTEL_DIR/storage" \
        "$HOTEL_DIR/storage/logs" \
        "$HOTEL_DIR/storage/sessions" \
        "$HOTEL_DIR/storage/cache" \
        "$HOTEL_DIR/storage/cache/avatars" 2>/dev/null || true

    chmod -R 777 \
        "$HOTEL_DIR/storage/logs" \
        "$HOTEL_DIR/storage/sessions" \
        "$HOTEL_DIR/storage/cache" 2>/dev/null || true

    # Keep vault key files strictly owner-only if owned by current user
    for keyfile in "$HOTEL_DIR/storage/.cred_vault.key" "$HOTEL_DIR"/storage/*.key; do
        if [ -f "$keyfile" ]; then
            chmod 600 "$keyfile" 2>/dev/null || true
        fi
    done
}

# ------------------------------------------------------------------------------
# 3. Parse Command-Line Arguments
# ------------------------------------------------------------------------------
CMD_MODE="start"
IS_DAEMON=0
ENGINE_PREF="auto"
DO_RESTART=0

while [ $# -gt 0 ]; do
    case "$1" in
        --help|-h|help)
            CMD_MODE="help"
            ;;
        --check|-c|check)
            CMD_MODE="check"
            ;;
        --status|-s|status)
            CMD_MODE="status"
            ;;
        --stop|stop)
            CMD_MODE="stop"
            ;;
        --restart|-r|restart)
            CMD_MODE="start"
            DO_RESTART=1
            ;;
        --daemon|-d|daemon)
            IS_DAEMON=1
            ;;
        --lan|-l|lan)
            ENGINE_PREF="lan"
            ;;
        --cloudflare|--cf|cloudflare)
            ENGINE_PREF="cloudflare"
            ;;
        --ngrok|ngrok)
            ENGINE_PREF="ngrok"
            ;;
        *)
            echo "⚠️  Hindi kilalang flag: $1 (Gamitin ang ./share-capstone.sh --help)"
            exit 1
            ;;
    esac
    shift
done

# ------------------------------------------------------------------------------
# 4. Handle Utility Commands (--help, --stop, --status, --check)
# ------------------------------------------------------------------------------
if [ "$CMD_MODE" = "help" ]; then
    echo "🏨 Marvelous Hotel & Dormitory — Live Sharing Script Help"
    echo "======================================================================"
    echo "Gamit: ./share-capstone.sh [MGA FLAG]"
    echo ""
    echo "Mga Pangunahing Flags:"
    echo "  (walang flag)     Sisimulan ang live tunnel (Cloudflare -> Ngrok -> LAN)"
    echo "  --daemon, -d      Patatakbuhin sa background (ligtas isara ang terminal)"
    echo "  --lan, -l         Instant Local Wi-Fi / LAN mode (walang cloud tunnel wait)"
    echo "  --cloudflare      Pilitin ang Cloudflare Quick Tunnel engine"
    echo "  --ngrok           Pilitin ang Ngrok Tunnel engine"
    echo "  --restart, -r     I-restart ang aktibong live tunnel at gumawa ng bagong link"
    echo "  --status, -s      Ipakita ang kasalukuyang live links, QR code, at tunnel status"
    echo "  --check, -c       Pre-defense health check (Web, API, DB Migrations, PHP Lint)"
    echo "  --stop            Isara ang lahat ng aktibong tunnels at linisin ang LIVE_URL.txt"
    echo "  --help, -h        Ipakita ang tulong na ito"
    echo ""
    echo "Mga Halimbawa:"
    echo "  ./share-capstone.sh                  # Interactive Cloud/LAN sharing + QR"
    echo "  ./share-capstone.sh --daemon         # Background Cloud/LAN sharing"
    echo "  ./share-capstone.sh --lan --daemon   # Instant Local Wi-Fi / LAN background mode"
    echo "  ./share-capstone.sh --check          # Suriin ang buong system bago mag-present"
    echo "======================================================================"
    exit 0
fi

if [ "$CMD_MODE" = "stop" ]; then
    echo "🛑 Isinasara ang lahat ng aktibong tunnels (Cloudflare / Ngrok)..."
    stop_active_tunnels
    rm -f "$HOTEL_DIR/LIVE_URL.txt" "$QR_PNG_FILE" 2>/dev/null || true
    echo "✅ Nakasara na ang lahat ng live tunnels at nalinis na ang LIVE_URL.txt at LIVE_QR.png."
    exit 0
fi

if [ "$CMD_MODE" = "status" ]; then
    detect_web_endpoint >/dev/null 2>&1 || true
    if pgrep -f "cloudflared tunnel" &>/dev/null || pgrep -f "ngrok http" &>/dev/null; then
        ACTIVE_PID=$(cat "$PID_FILE" 2>/dev/null || pgrep -f "cloudflared tunnel|ngrok http" | head -n 1 || true)
        echo "🟢 May aktibong Cloud Tunnel na tumatakbo!${ACTIVE_PID:+ (PID: $ACTIVE_PID)}"
        echo ""
        if [ -f "$HOTEL_DIR/LIVE_URL.txt" ]; then
            cat "$HOTEL_DIR/LIVE_URL.txt"
            MAIN_SAVED=$(grep -m 1 'Main Website' "$HOTEL_DIR/LIVE_URL.txt" | awk '{print $NF}' || true)
            if [ -n "$MAIN_SAVED" ]; then
                PROBE_CODE=$(curl -s -o /dev/null -w "%{http_code}" --connect-timeout 4 --max-time 6 -H "ngrok-skip-browser-warning: true" "$MAIN_SAVED" 2>/dev/null || true)
                if [ "$PROBE_CODE" = "200" ] || [ "$PROBE_CODE" = "302" ]; then
                    echo "✅ Live Health Check: Verified Online (HTTP $PROBE_CODE)"
                else
                    echo "⚠️  Live Health Check: Unreachable ngayon (HTTP ${PROBE_CODE:-000}). Subukan: ./share-capstone.sh --restart"
                fi
                echo ""
                render_live_qr "$MAIN_SAVED"
            fi
        elif [ -f "$CF_LOG" ]; then
            ACTIVE_URL=$(grep -oE 'https://[-a-zA-Z0-9]+\.trycloudflare\.com' "$CF_LOG" | grep -v 'https://api\.trycloudflare\.com' | tail -n 1 || true)
            echo "URL: ${ACTIVE_URL:-unknown}"
        fi
    elif [ -f "$HOTEL_DIR/LIVE_URL.txt" ] && grep -q 'Local Wi-Fi / LAN' "$HOTEL_DIR/LIVE_URL.txt" 2>/dev/null; then
        if [ "$WEB_ONLINE" -eq 1 ]; then
            echo "🟢 Active sa Local Wi-Fi / LAN Mode (Web Server Online sa Port $TARGET_PORT)."
        else
            echo "🟡 May naka-save na Local Wi-Fi / LAN link, ngunit offline ang local Web Server."
        fi
        echo ""
        cat "$HOTEL_DIR/LIVE_URL.txt"
        MAIN_SAVED=$(grep -m 1 'Main Website' "$HOTEL_DIR/LIVE_URL.txt" | awk '{print $NF}' || true)
        if [ -n "$MAIN_SAVED" ]; then
            echo ""
            render_live_qr "$MAIN_SAVED"
        fi
    else
        echo "🔴 Walang tumatakbong live tunnel sa ngayon."
        echo "Patakbuhin: ./share-capstone.sh  (o ./share-capstone.sh --daemon)"
    fi
    exit 0
fi

if [ "$CMD_MODE" = "check" ]; then
    echo "🩺 Marvelous Hotel & Dormitory — Pre-Defense System Health Check"
    echo "======================================================================"
    PHP_BIN="$(resolve_php_bin)"
    LOCAL_IP="$(detect_local_ip)"

    if detect_web_endpoint; then
        LOCAL_BASE="http://localhost:${TARGET_PORT}${BASE_PATH}"
        [ "$TARGET_PORT" = "80" ] && LOCAL_BASE="http://localhost${BASE_PATH}"
        echo "🟢 Web Server:      Online (HTTP $WEB_HTTP_CODE -> $LOCAL_BASE/)"

        STAFF_CODE=$(curl --noproxy '*' -s -o /dev/null -w "%{http_code}" --connect-timeout 2 "${LOCAL_BASE}/staff/login.php" 2>/dev/null || true)
        ADMIN_CODE=$(curl --noproxy '*' -s -o /dev/null -w "%{http_code}" --connect-timeout 2 "${LOCAL_BASE}/admin/login.php" 2>/dev/null || true)
        API_CODE=$(curl --noproxy '*' -s -o /dev/null -w "%{http_code}" --connect-timeout 2 "${LOCAL_BASE}/backend/api/v1/health" 2>/dev/null || true)
        echo "🟢 Portal Routes:   Guest ($WEB_HTTP_CODE) | Staff ($STAFF_CODE) | Admin ($ADMIN_CODE) | Slim 4 API ($API_CODE)"
    else
        [ "$WEB_HTTP_CODE" = "000" ] && WEB_HTTP_CODE="down"
        echo "🔴 Web Server:      Offline / Unreachable (HTTP ${WEB_HTTP_CODE:-down})"
    fi

    echo "📶 Local LAN IP:    $LOCAL_IP"

    if [ -n "$PHP_BIN" ]; then
        PHP_VER=$("$PHP_BIN" -r 'echo PHP_VERSION;' 2>/dev/null || echo "?")
        echo "🐘 PHP CLI Binary:  $PHP_BIN (v$PHP_VER)"

        echo ""
        echo "🔄 Database & Migrations:"
        MIG_STATUS=$("$PHP_BIN" database/migrate.php --status 2>&1 || true)
        if echo "$MIG_STATUS" | grep -q '^\[applied\]\|^\[pending\]'; then
            APPLIED_CNT=$(echo "$MIG_STATUS" | grep -c '^\[applied\]' || true)
            PENDING_CNT=$(echo "$MIG_STATUS" | grep -c '^\[pending\]' || true)
            APPLIED_CNT=${APPLIED_CNT:-0}
            PENDING_CNT=${PENDING_CNT:-0}
            TOTAL_CNT=$((APPLIED_CNT + PENDING_CNT))
            echo "   Applied: $APPLIED_CNT / $TOTAL_CNT migrations"
            if [ "$PENDING_CNT" -gt 0 ]; then
                echo "$MIG_STATUS" | grep '^\[pending\]' | sed 's/^/   ⚠️  /'
            else
                echo "   ✅ Lahat ng database migrations (hanggang 0022) ay applied na."
            fi
        elif echo "$MIG_STATUS" | grep -qi 'Service temporarily unavailable\|Connection refused\|SQLSTATE'; then
            echo "   🔴 Database Offline (Siguraduhing tumatakbo ang XAMPP MySQL / MariaDB)."
        else
            echo "$MIG_STATUS" | head -n 4 | sed 's/^/   ⚠️  /'
        fi

        echo ""
        echo "🧪 Code & Automated Checks:"
        LINT_FAIL=0
        for f in \
            "backend/core/config.php" \
            "backend/core/functions.php" \
            "backend/core/session.php" \
            "backend/api/index.php" \
            "frontend/pages/index.php" \
            "frontend/user/booking.php" \
            "frontend/staff/check-in.php" \
            "frontend/staff/reports.php" \
            "frontend/admin/bookings.php"; do
            if [ -f "$HOTEL_DIR/$f" ]; then
                if ! "$PHP_BIN" -l "$HOTEL_DIR/$f" >/dev/null 2>&1; then
                    echo "   🔴 Syntax error sa $f"
                    LINT_FAIL=$((LINT_FAIL + 1))
                fi
            fi
        done
        if [ "$LINT_FAIL" -eq 0 ]; then
            echo "   🟢 PHP Syntax Check: Passed sa lahat ng core portals, reports, at API."
        fi

        if [ -f "$HOTEL_DIR/phpunit.phar" ] && [ -d "$HOTEL_DIR/tests" ]; then
            TEST_PHP="$PHP_BIN"
            if command -v php &>/dev/null && php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' 2>/dev/null; then
                TEST_PHP="php"
            fi
            "$TEST_PHP" phpunit.phar --no-progress 2>&1 | tail -n 5 | sed 's/^/   /' || true
        fi
    else
        echo "⚠️  PHP CLI hindi nakita sa PATH."
    fi

    echo ""
    if pgrep -f "cloudflared tunnel" &>/dev/null || pgrep -f "ngrok http" &>/dev/null; then
        echo "🟢 Live Tunnel:     Active (tingnan sa ./share-capstone.sh --status)"
    elif [ -f "$HOTEL_DIR/LIVE_URL.txt" ] && grep -q 'Local Wi-Fi / LAN' "$HOTEL_DIR/LIVE_URL.txt" 2>/dev/null; then
        echo "🟢 Live Sharing:    Local Wi-Fi / LAN Ready (tingnan sa ./share-capstone.sh --status)"
    else
        echo "⚪ Live Tunnel:     Hindi pa tumatakbo (patakbuhin: ./share-capstone.sh --daemon)"
    fi
    echo "======================================================================"
    exit 0
fi

# ------------------------------------------------------------------------------
# 5. Live Sharing Startup Flow (Default / --daemon / --restart / --lan / etc.)
# ------------------------------------------------------------------------------
if [ "$DO_RESTART" -eq 1 ]; then
    stop_active_tunnels
fi

clear 2>/dev/null || true
echo "================================================================================"
echo "🏨 INIHAHANDA ANG MARVELOUS HOTEL CAPSTONE LIVE PRESENTATION & CLOUD TUNNEL..."
echo "================================================================================"

# Step A: Safe Runtime Directory Permissions
echo "🛡️  Sinusuri ang File Permissions sa uploads, storage, cache, at logs..."
ensure_runtime_permissions

# Step B: Detect Local Network IP for Wi-Fi / LAN Sharing
LOCAL_IP="$(detect_local_ip)"

# Step C: Check & Start XAMPP / Apache + MySQL Services if Offline
echo "🔍 Sinusuri ang Web Server at Database..."
if ! detect_web_endpoint; then
    echo "⚙️  Sinisimulan ang Web Server at Database (XAMPP / Apache + MySQL)..."
    if [ -x "/opt/lampp/lampp" ]; then
        if sudo -n /opt/lampp/lampp start >/dev/null 2>&1; then
            sleep 2
        elif [ -t 0 ]; then
            sudo /opt/lampp/lampp start >/dev/null 2>&1 || true
            sleep 2
        else
            echo "⚠️  Kailangan ng sudo upang simulan ang XAMPP: sudo /opt/lampp/lampp start"
        fi
    elif command -v systemctl &>/dev/null; then
        if sudo -n systemctl start apache2 mariadb >/dev/null 2>&1; then
            sleep 1
        elif [ -t 0 ]; then
            sudo systemctl start apache2 mariadb 2>/dev/null || sudo service apache2 start 2>/dev/null || true
            sleep 1
        fi
    fi
    detect_web_endpoint || true
fi

# Step D: Run Database Migrations Automatically
echo "🔄 Sinusuri at inilalapat ang Database Migrations..."
PHP_BIN="$(resolve_php_bin)"
MIGRATE_OUT=""
if [ -n "$PHP_BIN" ] && [ -f "$HOTEL_DIR/database/migrate.php" ]; then
    MIGRATE_OUT=$("$PHP_BIN" database/migrate.php 2>&1 || true)
fi
if echo "$MIGRATE_OUT" | grep -q '\[applied\]'; then
    echo "$MIGRATE_OUT" | grep '\[applied\]' | sed 's/^/   ✅ /'
elif echo "$MIGRATE_OUT" | grep -q 'Migration run tapos na'; then
    echo "   ✅ Lahat ng database migrations ay up to date."
elif echo "$MIGRATE_OUT" | grep -qi 'Service temporarily unavailable\|Connection refused\|SQLSTATE'; then
    echo "   ⚠️  Hindi makakonekta sa MySQL/MariaDB database. Siguraduhing tumatakbo ang XAMPP MySQL."
elif [ -n "$MIGRATE_OUT" ]; then
    echo "$MIGRATE_OUT" | head -n 2 | sed 's/^/   ⚠️  /'
fi

# Step E: Clean Up Previous Tunnel Processes Before Launching New Tunnel
stop_active_tunnels

# ------------------------------------------------------------------------------
# 6. Start Selected Tunnel Engine (Cloudflare -> Ngrok -> Local Wi-Fi / LAN)
# ------------------------------------------------------------------------------
TUNNEL_URL=""
TUNNEL_ENGINE=""
TUNNEL_PID=""

cleanup() {
    echo ""
    echo "🛑 Isinasara ang live tunnel process..."
    if [ -n "$TUNNEL_PID" ]; then
        kill "$TUNNEL_PID" 2>/dev/null || true
    fi
    stop_active_tunnels
    rm -f "$HOTEL_DIR/LIVE_URL.txt" "$QR_PNG_FILE" 2>/dev/null || true
    echo "✅ Sarado na ang live link. Salamat at tagumpay ang presentation!"
    exit 0
}
trap cleanup SIGINT SIGTERM

locate_or_fetch_cloudflared() {
    local bin=""
    if command -v cloudflared &>/dev/null; then
        bin="$(command -v cloudflared)"
    elif [ -x "$HOME/.local/bin/cloudflared" ]; then
        bin="$HOME/.local/bin/cloudflared"
    elif [ -x "$HOME/bin/cloudflared" ]; then
        bin="$HOME/bin/cloudflared"
    elif [ -x "/usr/local/bin/cloudflared" ]; then
        bin="/usr/local/bin/cloudflared"
    elif [ -x "/tmp/cloudflared" ]; then
        bin="/tmp/cloudflared"
    fi

    if [ -z "$bin" ]; then
        local arch dl_arch target_bin dl_url
        arch="$(uname -m 2>/dev/null || echo x86_64)"
        case "$arch" in
            aarch64|arm64) dl_arch="arm64" ;;
            armv7*|armhf)  dl_arch="arm" ;;
            *)             dl_arch="amd64" ;;
        esac
        dl_url="https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-${dl_arch}"

        mkdir -p "$HOME/.local/bin" 2>/dev/null || true
        if [ -d "$HOME/.local/bin" ] && [ -w "$HOME/.local/bin" ]; then
            target_bin="$HOME/.local/bin/cloudflared"
        else
            target_bin="/tmp/cloudflared"
        fi

        echo "📥 Cloudflared binary hindi nakita. Sinusubukang i-download ($dl_arch)..." >&2
        if command -v curl &>/dev/null; then
            curl -fsSL --connect-timeout 6 --max-time 25 -o "$target_bin" "$dl_url" 2>/dev/null && chmod +x "$target_bin" 2>/dev/null || rm -f "$target_bin" 2>/dev/null || true
        elif command -v wget &>/dev/null; then
            wget -q --timeout=8 -O "$target_bin" "$dl_url" 2>/dev/null && chmod +x "$target_bin" 2>/dev/null || rm -f "$target_bin" 2>/dev/null || true
        fi

        if [ -x "$target_bin" ]; then
            bin="$target_bin"
            echo "✅ Handa na ang Cloudflare Tunnel binary." >&2
        fi
    fi

    echo "$bin"
}

# Option 1: Cloudflare Quick Tunnel (TCP HTTP/2 over 443 + 127.0.0.1 origin + DNS/HTTP readiness check)
if [ "$ENGINE_PREF" = "auto" ] || [ "$ENGINE_PREF" = "cloudflare" ]; then
    CLOUDFLARED_BIN="$(locate_or_fetch_cloudflared)"
    if [ -n "$CLOUDFLARED_BIN" ]; then
        echo "🌐 Ikinokonekta sa Internet via Secure High-Speed Cloudflare Tunnel (Port $TARGET_PORT, HTTP/2)..."
        nohup "$CLOUDFLARED_BIN" tunnel --url "http://127.0.0.1:$TARGET_PORT" \
            --protocol http2 \
            --no-autoupdate \
            --proxy-keepalive-connections 100 \
            --proxy-keepalive-timeout 90s \
            --proxy-tcp-keepalive 30s \
            --retries 5 \
            --logfile "$CF_LOG" </dev/null >/dev/null 2>&1 &
        TUNNEL_PID=$!
        TUNNEL_ENGINE="Cloudflare"

        for i in {1..20}; do
            if [ -f "$CF_LOG" ]; then
                TUNNEL_URL=$(grep -oE 'https://[-a-zA-Z0-9]+\.trycloudflare\.com' "$CF_LOG" | grep -v 'https://api\.trycloudflare\.com' | tail -n 1 || true)
                if [ -n "$TUNNEL_URL" ]; then
                    break
                fi
            fi
            if [ "$i" -ge 2 ] && ! kill -0 "$TUNNEL_PID" 2>/dev/null; then
                break
            fi
            sleep 1
        done

        if [ -n "$TUNNEL_URL" ]; then
            echo "⏳ Sinusuri ang Cloudflare DNS at live reachability bago ipakita ang QR code..."
            if ! wait_for_tunnel_ready "$TUNNEL_URL" "Cloudflare"; then
                echo "⚠️  Hindi pa ma-reach ang Cloudflare Quick Tunnel URL ($TUNNEL_URL). Lilipat sa fallback..."
                kill "$TUNNEL_PID" 2>/dev/null || true
                TUNNEL_PID=""
                TUNNEL_URL=""
                TUNNEL_ENGINE=""
            fi
        else
            kill "$TUNNEL_PID" 2>/dev/null || true
            TUNNEL_PID=""
            TUNNEL_ENGINE=""
        fi
    fi
fi

# Option 2: Ngrok Tunnel Fallback (or Explicit --ngrok)
if [ -z "$TUNNEL_URL" ] && { [ "$ENGINE_PREF" = "auto" ] || [ "$ENGINE_PREF" = "ngrok" ]; }; then
    if command -v ngrok &>/dev/null; then
        echo "⚡ Kumokonekta sa Ngrok Tunnel (Port $TARGET_PORT)..."
        nohup ngrok http "127.0.0.1:$TARGET_PORT" --log=stdout </dev/null > "$NGROK_LOG" 2>&1 &
        TUNNEL_PID=$!
        TUNNEL_ENGINE="Ngrok"

        for i in {1..18}; do
            if [ -f "$NGROK_LOG" ]; then
                TUNNEL_URL=$(grep -oE 'https://[-a-zA-Z0-9.]+\.ngrok(-free)?\.(app|dev|io)' "$NGROK_LOG" | tail -n 1 || true)
            fi
            if [ -z "$TUNNEL_URL" ]; then
                TUNNEL_URL=$(curl --noproxy '*' -s --connect-timeout 1 http://127.0.0.1:4040/api/tunnels 2>/dev/null | grep -oE 'https://[-a-zA-Z0-9.]+\.ngrok(-free)?\.(app|dev|io)' | head -n 1 || true)
            fi
            if [ -n "$TUNNEL_URL" ]; then
                break
            fi
            if [ "$i" -ge 2 ] && ! kill -0 "$TUNNEL_PID" 2>/dev/null; then
                break
            fi
            sleep 1
        done

        if [ -n "$TUNNEL_URL" ]; then
            echo "⏳ Sinusuri ang Ngrok live reachability bago ipakita ang QR code..."
            if ! wait_for_tunnel_ready "$TUNNEL_URL" "Ngrok"; then
                echo "⚠️  Hindi ma-reach ang Ngrok URL ($TUNNEL_URL). Lilipat sa fallback..."
                kill "$TUNNEL_PID" 2>/dev/null || true
                TUNNEL_PID=""
                TUNNEL_URL=""
                TUNNEL_ENGINE=""
            fi
        else
            kill "$TUNNEL_PID" 2>/dev/null || true
            TUNNEL_PID=""
            TUNNEL_ENGINE=""
        fi
    fi
fi

# Option 3: Local Wi-Fi / LAN Mode (Explicit --lan or Offline Fallback)
if [ -z "$TUNNEL_URL" ]; then
    if [ "$ENGINE_PREF" != "lan" ]; then
        echo "⚠️  Walang cloud tunnel na kumonekta. Gagamitin ang Local Wi-Fi / LAN IP bilang default."
    fi
    if [ "$TARGET_PORT" = "80" ]; then
        TUNNEL_URL="http://${LOCAL_IP}"
    else
        TUNNEL_URL="http://${LOCAL_IP}:${TARGET_PORT}"
    fi
    TUNNEL_ENGINE="Local Wi-Fi / LAN"
fi

# ------------------------------------------------------------------------------
# 7. Construct Role-Isolated Portal Links & Write Clean LIVE_URL.txt
# ------------------------------------------------------------------------------
MAIN_LINK="${TUNNEL_URL}${BASE_PATH}/"
STAFF_LOGIN="${TUNNEL_URL}${BASE_PATH}/staff/login.php"
ADMIN_LOGIN="${TUNNEL_URL}${BASE_PATH}/admin/login.php"

if [ "$TARGET_PORT" = "80" ]; then
    LAN_LINK="http://${LOCAL_IP}${BASE_PATH}/"
else
    LAN_LINK="http://${LOCAL_IP}:${TARGET_PORT}${BASE_PATH}/"
fi

# Write active links only (no credentials/passwords) to LIVE_URL.txt
cat << EOF > "$HOTEL_DIR/LIVE_URL.txt"
============================================================
🏨 MARVELOUS HOTEL & DORMITORY — LIVE LINKS ($TUNNEL_ENGINE)
============================================================
🌐 Main Website (Phone / Laptop / PC): $MAIN_LINK
🛎️ Staff Portal (Laptop / PC Only):    $STAFF_LOGIN
👑 Admin Portal (Laptop / PC Only):    $ADMIN_LOGIN
📶 Local Wi-Fi / LAN:                  $LAN_LINK
============================================================
EOF
chmod 666 "$HOTEL_DIR/LIVE_URL.txt" 2>/dev/null || true

# ------------------------------------------------------------------------------
# 8. Display Clean Live Presentation Links & QR Code (No Clutter / No Passwords)
# ------------------------------------------------------------------------------
clear 2>/dev/null || true
echo "============================================================"
echo "🏨 MARVELOUS HOTEL & DORMITORY — LIVE LINKS ($TUNNEL_ENGINE)"
echo "============================================================"
echo ""
echo "🌐 Main Website (Phone / Laptop / PC):"
echo "   $MAIN_LINK"
echo ""
echo "🛎️ Staff Portal (Laptop / PC Only):"
echo "   $STAFF_LOGIN"
echo ""
echo "👑 Admin Portal (Laptop / PC Only):"
echo "   $ADMIN_LOGIN"
echo ""
if [ "$LOCAL_IP" != "127.0.0.1" ]; then
    echo "📶 Local Wi-Fi / LAN:"
    echo "   $LAN_LINK"
    echo ""
fi

if [ "$TUNNEL_ENGINE" = "Local Wi-Fi / LAN" ]; then
    if command -v systemctl &>/dev/null && systemctl is-active --quiet ufw 2>/dev/null; then
        echo "⚠️  Paalala (LAN Mode): Aktibo ang UFW Firewall. Kung hindi makakonekta ang cellphone sa Wi-Fi, patakbuhin: sudo ufw allow ${TARGET_PORT}/tcp"
        echo ""
    fi
fi

# Print verified, high-contrast QR code (ANSIUTF8 + HD LIVE_QR.png) for Main Hotel Website
render_live_qr "$MAIN_LINK"

echo "============================================================"

if [ "$IS_DAEMON" -eq 1 ]; then
    echo "$TUNNEL_ENGINE" > "$MODE_FILE"
    if [ -n "$TUNNEL_PID" ]; then
        echo "$TUNNEL_PID" > "$PID_FILE"
        disown "$TUNNEL_PID" 2>/dev/null || true
    fi
    trap - SIGINT SIGTERM
    echo "🚀 Background mode active ($TUNNEL_ENGINE). Status: ./share-capstone.sh --status | Stop: ./share-capstone.sh --stop"
    exit 0
fi

echo "⏳ Live (Press Ctrl+C to stop)"

if [ -n "$TUNNEL_PID" ]; then
    wait "$TUNNEL_PID"
else
    # Keep alive in foreground mode when running purely on Local Wi-Fi / LAN
    while true; do sleep 1; done
fi
