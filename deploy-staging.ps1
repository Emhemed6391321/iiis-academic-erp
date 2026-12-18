<#
  Separate test site on the production VPS. It never writes to the live site:
  - live app dir and live database are only READ (read-only VACUUM INTO; APP_KEY read from .env);
  - the live service, its web config and cron are not touched;
  - code comes from a local git ref (scp), so nothing is pushed to GitHub;
  - .env is built from a whitelist, so no live path or secret other than APP_KEY reaches the test site;
  - no cron, mail goes to the log, backups go to the test site's own folder.
  - it runs as its own account (iiis-staging): code is read-only for it, live files are hidden from it;
  - it listens on the server only. Open it from this computer:  ssh -N -L 8081:127.0.0.1:8081 root@102.203.201.67  then http://localhost:8081

  .\deploy-staging.ps1 -Preflight                 read-only report, changes nothing
  .\deploy-staging.ps1 -Ref gate-003 -RefreshDb   first run: code + fresh copy of the live data
  .\deploy-staging.ps1 -Ref gate-004              next release on the same data
  .\deploy-staging.ps1 -SetTestPassword           choose the test password (test site only)
#>
param (
    [string]$Ref = "",
    [switch]$Preflight,
    [switch]$SetTestPassword,
    [switch]$RefreshDb,
    [int]$Port = 8081
)

$OutputEncoding = [System.Text.Encoding]::UTF8
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

$server     = "root@102.203.201.67"
$liveDir    = "/var/www/iiis_erp"
$stagingDir = "/var/www/iiis_staging"
$php        = "/usr/local/bin/frankenphp php-cli"
$testHash   = ""

function Invoke-Remote([string]$script) {
    $script = $script.Replace("__LIVE__", $liveDir).Replace("__STAGING__", $stagingDir).Replace("__PHP__", $php).Replace("__HASH__", $testHash)
    $script = $script.Replace("__PORT__", "$Port").Replace("__REF__", $Ref).Replace("__REFRESH__", $(if ($RefreshDb) { "1" } else { "0" }))
    $script = $script -replace "`r", ""
    $encoded = [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes($script))
    # Through stdin: Windows cuts a command line at about 8,000 characters. -i skips the BOM and CR that PowerShell adds.
    $encoded | ssh $server "base64 -di | bash" | Out-Host
    return $LASTEXITCODE
}

$preflightScript = @'
set -u
PHP="__PHP__"
cd __LIVE__
echo "== system";  lsb_release -ds 2>/dev/null; free -m | sed -n 1,2p; df -h /var/www | tail -n1; nproc
echo "== live";    git rev-parse --short HEAD; grep -E '^(APP_ENV|APP_URL|DB_CONNECTION)=' .env; ls -lh database/database.sqlite
echo "== service"; systemctl cat iiis-erp.service | grep -E 'ExecStart|WorkingDirectory'
echo "== port";    ss -ltn | grep -E ':(__PORT__|2019|80|443) ' || true
echo "== firewall"; ufw status 2>/dev/null | head -n 12
echo "== php version and extensions (gd is needed from release 006)"
T=$(mktemp --suffix=.php)
cat > "$T" <<'PHP_EOF'
<?php echo PHP_VERSION, "\n"; foreach (['mbstring', 'gd', 'zlib', 'intl', 'pdo_sqlite'] as $e) { echo $e, ': ', extension_loaded($e) ? 'yes' : 'NO', "\n"; }
PHP_EOF
$PHP "$T"
rm -f "$T"
echo "== tools";   command -v composer || echo "composer: MISSING"
echo "== test site"; ls -d __STAGING__ 2>/dev/null || echo "not created yet"
'@

$applyScript = @'
set -e
set -o pipefail
S=__STAGING__
L=__LIVE__
PHP="__PHP__"
export COMPOSER_ALLOW_SUPERUSER=1

[ "$S" = "/var/www/iiis_staging" ] || { echo "refusing: unexpected test site path $S"; exit 2; }
[ "$S" != "$L" ] || { echo "refusing: test site path equals live path"; exit 2; }

mkdir -p "$S/shared/backups" "$S/shared/storage/app/public" "$S/shared/storage/logs" \
         "$S/shared/storage/framework/cache/data" "$S/shared/storage/framework/sessions" "$S/shared/storage/framework/views"

id -u iiis-staging >/dev/null 2>&1 || useradd --system --user-group --home-dir /var/lib/iiis-staging --shell /usr/sbin/nologin iiis-staging

systemctl stop iiis-staging.service 2>/dev/null || true
chmod -t "$S/shared" # with fs.protected_regular=2 a sticky folder makes the database read-only for root, and migrate below runs as root

echo "== code: __REF__"
rm -rf "$S/app.new"
mkdir "$S/app.new"
tar -xf "$S/incoming.tar" -C "$S/app.new"
rm -f "$S/incoming.tar"
rm -rf "$S/app.new/storage"
ln -s "$S/shared/storage" "$S/app.new/storage"
mkdir -p "$S/app.new/bootstrap/cache"

echo "== settings"
ENVF="$S/shared/.env"
if [ ! -f "$ENVF" ]; then
  KEY=$(grep -E '^APP_KEY=' "$L/.env" | tail -n1 | cut -d= -f2- | tr -d "\"'[:cntrl:]")
  [ -n "$KEY" ] || { echo "APP_KEY not found"; exit 3; }
  PASS=$(openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | cut -c1-16)
  cat > "$S/shared/hash.php" <<'PHP_EOF'
<?php echo password_hash($argv[1], PASSWORD_BCRYPT);
PHP_EOF
  HASH=$($PHP "$S/shared/hash.php" "$PASS")
  rm -f "$S/shared/hash.php"
  case "$HASH" in '$2y$'*) ;; *) echo "password hash failed"; exit 3 ;; esac
  umask 077
  cat > "$ENVF" <<EOF
APP_NAME="IIIS Test Site"
APP_ENV=staging
APP_KEY=$KEY
APP_DEBUG=false
APP_URL=http://localhost:__PORT__
LOG_CHANNEL=single
DB_CONNECTION=sqlite
DB_DATABASE=$S/shared/database.sqlite
SESSION_DRIVER=file
SESSION_COOKIE=iiis_test_site_session
SESSION_SECURE_COOKIE=false
CACHE_STORE=file
QUEUE_CONNECTION=sync
MAIL_MAILER=log
BACKUP_PREDEPLOY_DIR=$S/shared/backups
STUDIES_TEST_GATE=true
STUDIES_TEST_PASSWORD_HASH='$HASH'
EOF
  echo "################################################"
  echo "TEST PASSWORD (shown once): $PASS"
  echo "################################################"
fi
# The test site signs its documents with its own key, never the live one.
grep -q '^DOCUMENT_SIGNATURE_KEY=' "$ENVF" || echo "DOCUMENT_SIGNATURE_KEY=$(openssl rand -hex 32)" >> "$ENVF"
ln -sf "$ENVF" "$S/app.new/.env"
grep -qx "DB_DATABASE=$S/shared/database.sqlite" "$ENVF" || { echo "refusing: .env does not point at the test database"; exit 2; }

if [ "__REFRESH__" = "1" ] || [ ! -f "$S/shared/database.sqlite" ]; then
  echo "== data: read-only copy of the live database"
  LIVE_DB=$(grep -E '^DB_DATABASE=' "$L/.env" | tail -n1 | cut -d= -f2- | tr -d "\"'[:cntrl:]") || LIVE_DB=""
  [ -n "$LIVE_DB" ] || LIVE_DB="$L/database/database.sqlite"
  case "$LIVE_DB" in /*) ;; *) LIVE_DB="$L/$LIVE_DB" ;; esac
  [ -f "$LIVE_DB" ] || { echo "live database not found: $LIVE_DB"; exit 3; }
  [ "$(stat -c %s "$LIVE_DB")" -gt 1048576 ] || { echo "refusing: $LIVE_DB is empty or too small to be the live database"; exit 3; }
  echo "source: $LIVE_DB ($(du -h "$LIVE_DB" | cut -f1))"
  rm -f "$S/shared/database.sqlite" "$S/shared/database.sqlite-wal" "$S/shared/database.sqlite-shm"
  cat > "$S/shared/snapshot.php" <<'PHP_EOF'
<?php $p = new PDO('sqlite:' . $argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]); $p->exec('VACUUM INTO ' . $p->quote($argv[2])); $c = new PDO('sqlite:' . $argv[2]); echo 'students in copy: ', $c->query('SELECT COUNT(*) FROM students')->fetchColumn(), "\n";
PHP_EOF
  SNAP_OUT=$($PHP "$S/shared/snapshot.php" "$LIVE_DB" "$S/shared/database.sqlite")
  echo "$SNAP_OUT"
  case "$SNAP_OUT" in *"students in copy: "[1-9]*) ;; *) echo "refusing: the copy has no students"; rm -f "$S/shared/snapshot.php" "$S/shared/database.sqlite"; exit 3 ;; esac
  rm -f "$S/shared/snapshot.php"
  [ -s "$S/shared/database.sqlite" ] || { echo "copy of the live database failed"; exit 3; }
  chmod 600 "$S/shared/database.sqlite"
fi

umask 022 # the settings step above tightens it; the service account must be able to read vendor
echo "== dependencies"
cd "$S/app.new"
command -v composer >/dev/null 2>&1 || { echo "composer not found"; exit 4; }
composer install --no-dev --no-interaction --no-scripts --optimize-autoloader
export DB_DATABASE="$S/shared/database.sqlite"
$PHP artisan package:discover --ansi

echo "== migrate (test database only)"
$PHP artisan migrate --force
$PHP artisan db:seed --class=SystemChangelogSeeder --force
$PHP artisan db:seed --class=OfficialSignatoriesSeeder --force

echo "== switch"
rm -rf "$S/app"
mv "$S/app.new" "$S/app"
cd "$S/app"
$PHP artisan storage:link --force 2>/dev/null || true
$PHP artisan optimize:clear
$PHP artisan package:discover # rebuilds bootstrap/cache, which the service account cannot write

echo "== ownership"
mkdir -p "$S/app/public/uploads/curriculum"
chown -R iiis-staging:iiis-staging "$S/shared/storage" "$S/app/public/uploads" "$S"/shared/database.sqlite*
# SQLite needs to create files next to the database; ReadOnlyPaths and InaccessiblePaths below protect .env and backups.
chown root:iiis-staging "$S/shared" "$ENVF"
chmod 770 "$S/shared"
chmod 640 "$ENVF"
chmod 700 "$S/shared/backups"

cat > /etc/systemd/system/iiis-staging.service <<EOF
[Unit]
Description=IIIS test site (separate from iiis-erp)
After=network.target

[Service]
User=iiis-staging
Group=iiis-staging
StateDirectory=iiis-staging
Environment=HOME=/var/lib/iiis-staging
NoNewPrivileges=yes
CapabilityBoundingSet=
PrivateTmp=yes
PrivateDevices=yes
ProtectHome=yes
ProtectSystem=strict
ReadWritePaths=$S/shared $S/app/public/uploads
ReadOnlyPaths=$ENVF
InaccessiblePaths=$L /var/backups $S/shared/backups
WorkingDirectory=$S/app
ExecStart=/usr/local/bin/frankenphp php-server --root $S/app/public --listen 127.0.0.1:__PORT__
Restart=on-failure
MemoryMax=768M
CPUQuota=100%

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable --now iiis-staging.service
sleep 2
systemctl is-active iiis-staging.service
curl -s -o /dev/null -w "test site /login: HTTP %{http_code}\n" "http://127.0.0.1:__PORT__/login"
curl -s -o /dev/null -w "live site /login: HTTP %{http_code}\n" "http://127.0.0.1/login" || true
echo "Test site OK: __REF__ on port __PORT__"
'@

$setPasswordScript = @'
set -e
S=__STAGING__
[ "$S" = "/var/www/iiis_staging" ] || { echo "refusing: unexpected test site path $S"; exit 2; }
ENVF="$S/shared/.env"
[ -f "$ENVF" ] || { echo "test site not created yet"; exit 3; }
HASH='__HASH__'
case "$HASH" in '$2y$'*) ;; *) echo "bad hash"; exit 3 ;; esac
umask 077
grep -v '^STUDIES_TEST_PASSWORD_HASH=' "$ENVF" > "$ENVF.new"
printf "STUDIES_TEST_PASSWORD_HASH='%s'\n" "$HASH" >> "$ENVF.new"
chown root:iiis-staging "$ENVF.new"
chmod 640 "$ENVF.new"
mv "$ENVF.new" "$ENVF"
cd "$S/app"
runuser -u iiis-staging -- __PHP__ artisan cache:clear
systemctl restart iiis-staging.service
sleep 1
systemctl is-active iiis-staging.service
echo "Test password updated on the test site."
'@

if ($SetTestPassword) {
    $first  = Read-Host "New test password (12 characters or more, English letters and numbers)" -AsSecureString
    $second = Read-Host "Repeat it" -AsSecureString
    $plain  = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($first))
    $again  = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($second))
    if ($plain -cne $again) { Write-Host "The two entries differ." -ForegroundColor Red; exit 1 }
    if ($plain.Length -lt 12) { Write-Host "Too short: 12 characters or more." -ForegroundColor Red; exit 1 }
    $env:IIIS_TP = $plain
    $testHash = (& "C:\xampp\php\php.exe" -r "echo password_hash(getenv('IIIS_TP'), PASSWORD_BCRYPT);")
    Remove-Item Env:\IIIS_TP
    if ($testHash -notlike '$2y$*') { Write-Host "Could not hash the password." -ForegroundColor Red; exit 1 }
    exit (Invoke-Remote $setPasswordScript)
}

if ($Preflight) {
    exit (Invoke-Remote $preflightScript)
}

if ($Ref -eq "") {
    Write-Host "Give -Ref <branch> or -Preflight." -ForegroundColor Red
    exit 1
}

Set-Location (Resolve-Path "C:\Users\user\.gemini\antigravity-ide\scratch\*\academic_system" | Select-Object -First 1).Path
$commit = (git rev-parse --verify "$Ref^{commit}")
if ($LASTEXITCODE -ne 0) { exit 1 }
$tar = Join-Path $env:TEMP "iiis-staging-$($commit.Substring(0, 8)).tar"
git archive --format=tar -o $tar $commit
if ($LASTEXITCODE -ne 0) { exit 1 }

ssh -n $server "mkdir -p $stagingDir"
if ($LASTEXITCODE -ne 0) { Remove-Item $tar -Force; exit 1 }
scp -q $tar "${server}:$stagingDir/incoming.tar"
$scpCode = $LASTEXITCODE
Remove-Item $tar -Force
if ($scpCode -ne 0) { exit 1 }

exit (Invoke-Remote $applyScript)
