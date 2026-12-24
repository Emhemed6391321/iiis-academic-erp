param (
    [string]$msg = "System update",
    [switch]$DbOnly,
    [switch]$Rehearse
)

$OutputEncoding = [System.Text.Encoding]::UTF8
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

$server    = "root@102.203.201.67"
$appDir    = "/var/www/iiis_erp"
$php       = "/usr/local/bin/frankenphp php-cli"

Write-Host "================================================================" -ForegroundColor Cyan
Write-Host "   >>> Starting One-Click Deploy (GitHub -> Server) <<<   " -ForegroundColor Green
Write-Host "================================================================" -ForegroundColor Cyan

# 0. Deploy only from main
$branch = (git rev-parse --abbrev-ref HEAD).Trim()
if ($branch -ne "main") {
    Write-Host "Current branch is '$branch'. Deploy runs from 'main' only (merge your branch first)." -ForegroundColor Red
    exit 1
}

# 1. Refuse to deploy with uncommitted changes (no auto-commit: commit and review them yourself first)
Write-Host "`n[1/3] Checking local changes and pushing to GitHub..." -ForegroundColor Yellow
$status = git status --porcelain
if ($status) {
    Write-Host "You have uncommitted local changes. Commit (or stash) them first - deploy never commits for you:" -ForegroundColor Red
    $status | ForEach-Object { Write-Host "  $_" -ForegroundColor Red }
    exit 1
}

git fetch origin main
if ($LASTEXITCODE -ne 0) {
    Write-Host "Could not reach GitHub (git fetch failed)!" -ForegroundColor Red
    exit 1
}

# Commits that exist locally but not on GitHub (already-committed work counts too)
$behind = [int](git rev-list --count main..origin/main)
$ahead  = [int](git rev-list --count origin/main..main)
if ($behind -gt 0) {
    Write-Host "GitHub has $behind commit(s) that are not in your local main. Pull/merge them first, then deploy again." -ForegroundColor Red
    exit 1
}
if ($ahead -gt 0) {
    Write-Host "Pushing $ahead commit(s) to GitHub..." -ForegroundColor Cyan
    git push origin main
    if ($LASTEXITCODE -ne 0) {
        Write-Host "Error pushing to GitHub!" -ForegroundColor Red
        exit 1
    }
    Write-Host "Pushed to GitHub successfully!" -ForegroundColor Green
} else {
    Write-Host "GitHub is already up to date." -ForegroundColor Cyan
}

# 2. Server-side deploy. One remote script, fail-fast (set -e). Order:
#    dirty-tree check -> record HEAD -> git pull --ff-only -> composer (if composer.lock changed)
#    -> predeploy backup -> migrate -> seeders -> caches -> restart.
#    On ANY failure the service is NOT restarted and the script exits non-zero.
Write-Host "`n[2/3] Connecting to VPS (102.203.201.67)..." -ForegroundColor Yellow
Write-Host "[3/3] Applying updates on the server (backup runs BEFORE migrate)..." -ForegroundColor Yellow

$dbOnlyFlag = ""
if ($DbOnly) {
    $dbOnlyFlag = "--db-only"
    Write-Host "WARNING: -DbOnly: vault files are NOT mirrored in this snapshot." -ForegroundColor Yellow
}
$release = ($msg -replace "[^\w .\-]", "")

# Optional (opt-in): rehearse the pending migrations on a COPY of the live database, with the NEW code,
# before anything on the server changes. Off by default so a deploy is never blocked by it unless asked.
$rehearseFlag = "0"
if ($Rehearse) {
    $rehearseFlag = "1"
    Write-Host "-Rehearse: pending migrations will first be rehearsed on a copy of the live database (site stays online)." -ForegroundColor Cyan
}

# REMOTE_BEGIN
$remoteScript = @'
set -e
set -o pipefail
APP_DIR=__APP_DIR__
PHP="__PHP__"
REL='__REL__'
export COMPOSER_ALLOW_SUPERUSER=1
STAGE="start"
SNAP=""
PREV_HEAD=""
SITE_DOWN=0
REH_DIR=""
OUT=$(mktemp)
# The service runs as its own account (docs/ops/live-service-account.sh): hand back what the root steps below wrote.
own_data() {
  if id -u iiis >/dev/null 2>&1; then
    chown -R iiis:iiis "$APP_DIR/storage"
    # migrate runs as root: a WAL or SHM file it leaves behind must stay writable for the service (as in live-service-account.sh)
    for f in "$LIVE_DBF" "$LIVE_DBF-wal" "$LIVE_DBF-shm"; do
      if [ -n "$LIVE_DBF" ] && [ -e "$f" ]; then chown iiis:iiis "$f"; fi
    done
  fi
}
LIVE_DBF=$(grep -E '^DB_DATABASE=' "$APP_DIR/.env" | tail -n1 | cut -d= -f2- | tr -d "\"'[:cntrl:]") || LIVE_DBF=""
case "$LIVE_DBF" in "") ;; /*) ;; *) LIVE_DBF="$APP_DIR/$LIVE_DBF" ;; esac
on_exit() {
  rc=$?
  rm -f "$OUT"
  own_data
  if [ -n "$REH_DIR" ]; then rm -rf "$REH_DIR"; fi
  if [ "$rc" -ne 0 ]; then
    echo ""
    echo "!!! DEPLOY FAILED at stage: $STAGE (exit $rc). Service NOT restarted."
    case "$STAGE" in
      git-pull|composer|predeploy-backup)
        # Database untouched: put the previous code back and reopen the site.
        if [ -n "$PREV_HEAD" ]; then
          git reset --keep "$PREV_HEAD" && echo "!!! Code restored to previous HEAD $PREV_HEAD (database untouched)." \
            || echo "!!! Could not restore previous code automatically - site left in maintenance mode."
        fi
        if [ "$SITE_DOWN" = "1" ] && [ "$(git rev-parse HEAD)" = "$PREV_HEAD" ]; then
          $PHP artisan up && echo "!!! Site is back online on the previous version."
        fi
        ;;
    esac
    if [ "$STAGE" = "migrate" ] || [ "$STAGE" = "seed" ] || [ "$STAGE" = "caches" ] || [ "$STAGE" = "restart" ]; then
      echo "!!! Site is still in maintenance mode (users see the maintenance page; no data can be written)."
      echo "!!! When fixed, reopen with: cd $APP_DIR && $PHP artisan up"
      echo "!!! The database may be partially migrated. Do NOT restart blindly."
      echo "!!! Predeploy snapshot: ${SNAP:-unknown}"
      echo "!!! Manifest: ${SNAP:-unknown}.manifest.json"
      echo "!!! To restore (manual, after stopping the service): copy the snapshot over the live database file,"
      echo "!!! then run: $PHP artisan migrate:status  - see docs/ops/restore-runbook.md"
    fi
    if [ -n "$PREV_HEAD" ]; then echo "!!! Previous HEAD was: $PREV_HEAD"; fi
  fi
}
trap on_exit EXIT

STAGE="dirty-check"
cd "$APP_DIR"
DIRTY=$(git status --porcelain --untracked-files=no)
if [ -n "$DIRTY" ]; then
  echo "The server has local changes that would block or be overwritten by the deploy:"
  echo "$DIRTY"
  exit 3
fi
PREV_HEAD=$(git rev-parse HEAD)
echo "Previous HEAD: $PREV_HEAD"

# Optional rehearsal (-Rehearse): runs the NEW release's migrations on a copy of the live database while the
# site is still online. Nothing on the server has changed yet, so a failure here simply aborts the deploy.
STAGE="rehearsal"
if [ "__REHEARSE__" = "1" ]; then
  echo "== Migration rehearsal on a copy of the live database =="
  LIVE_DB=$(grep -E '^DB_DATABASE=' .env | tail -n1 | cut -d= -f2- | tr -d "\"'" | tr -d "[:cntrl:]") || LIVE_DB=""
  if [ -z "$LIVE_DB" ]; then LIVE_DB="$APP_DIR/database/database.sqlite"; fi
  case "$LIVE_DB" in /*) ;; *) LIVE_DB="$APP_DIR/$LIVE_DB" ;; esac
  [ -f "$LIVE_DB" ] || { echo "!!! Rehearsal aborted: live database file not found: $LIVE_DB (nothing was changed)."; exit 6; }
  git fetch origin main
  REH_DIR=$(mktemp -d)
  git archive origin/main | tar -x -C "$REH_DIR"
  cp -a vendor "$REH_DIR/vendor"
  cp .env "$REH_DIR/.env"
  mkdir -p "$REH_DIR/storage/framework/cache/data" "$REH_DIR/storage/framework/sessions" "$REH_DIR/storage/framework/views" "$REH_DIR/storage/logs" "$REH_DIR/bootstrap/cache"
  # The live file is only READ, by a read-only VACUUM INTO through its own PDO handle.
  # The new code then boots with its default connection on that throw-away copy, so
  # nothing it does (error logger, cache, sessions) can ever reach the live database.
  REH_COPY="$REH_DIR/live-copy.sqlite"
  $PHP -r '$p = new PDO("sqlite:" . $argv[1], null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]); $p->exec("VACUUM INTO " . $p->quote($argv[2]));' "$LIVE_DB" "$REH_COPY" \
    || { echo "!!! Rehearsal aborted: could not snapshot the live database (nothing was changed)."; exit 6; }
  cd "$REH_DIR"
  DB_DATABASE="$REH_COPY" $PHP artisan iiis:rehearse-migration --from-file="$REH_COPY" --with-seeders || { echo "!!! Rehearsal FAILED: deploy aborted before any change (site never put in maintenance mode, database untouched, code not pulled)."; exit 6; }
  cd "$APP_DIR"
  rm -rf "$REH_DIR"
  REH_DIR=""
  echo "Rehearsal OK - continuing with the deploy."
else
  echo "Rehearsal not requested (-Rehearse not given)."
fi

# Classic FrankenPHP serves pulled files on the next request: close the site (with the
# OLD code) so no request runs new code against the old schema until migrations finish.
STAGE="maintenance"
$PHP artisan down --retry=60
SITE_DOWN=1

STAGE="git-pull"
git pull --ff-only origin main
NEW_HEAD=$(git rev-parse HEAD)

STAGE="composer"
LOCK_CHANGED=$(git diff --name-only "$PREV_HEAD" HEAD -- composer.lock)
if [ -n "$LOCK_CHANGED" ] || [ ! -f vendor/autoload.php ]; then
  command -v composer >/dev/null 2>&1 || { echo "composer not found in PATH"; exit 4; }
  composer install --no-dev --no-interaction --no-scripts --optimize-autoloader
  $PHP artisan package:discover --ansi
else
  echo "composer.lock unchanged - skipping composer install"
fi

STAGE="predeploy-backup"
$PHP artisan iiis:predeploy-backup --release="$REL-$(git rev-parse --short HEAD)" __DBONLY__ | tee "$OUT"
SNAP=$(grep '^SNAPSHOT=' "$OUT" | head -n1 | cut -d= -f2-)
[ -n "$SNAP" ] || { echo "predeploy backup did not report a snapshot"; exit 5; }

STAGE="migrate"
$PHP artisan migrate --force

STAGE="seed"
$PHP artisan db:seed --class=SystemChangelogSeeder --force
$PHP artisan db:seed --class=OfficialSignatoriesSeeder --force

STAGE="caches"
$PHP artisan view:clear
$PHP artisan route:clear
$PHP artisan cache:clear
$PHP artisan config:clear

STAGE="restart"
own_data
systemctl restart iiis-erp.service

STAGE="reopen"
$PHP artisan up
SITE_DOWN=0
STAGE="done"
echo "Deploy OK. Snapshot: $SNAP"
'@
# REMOTE_END

$remoteScript = $remoteScript.Replace("__APP_DIR__", $appDir).Replace("__PHP__", $php).Replace("__REL__", $release).Replace("__DBONLY__", $dbOnlyFlag).Replace("__REHEARSE__", $rehearseFlag)
$remoteScript = $remoteScript -replace "`r", ""
$encoded = [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes($remoteScript))

# What the server runs now, so the client's project page can be told what this deploy adds (deploy-report.ps1).
$before = "$(ssh $server "git -C $appDir rev-parse HEAD")".Trim()

# Through stdin: Windows cuts a command line at about 8,000 characters. -i skips the BOM and CR that PowerShell adds.
# The script runs on the server on its own (setsid): closing this window or losing the connection must not stop it half way,
# which on 2026-12-24 left the site closed for five hours. This side only follows the log; it stays in /tmp/iiis-deploy.*.log.
$encoded | ssh $server 'f=$(mktemp /tmp/iiis-deploy.XXXXXX); base64 -di > $f; touch $f.log; setsid nohup bash -c ''bash $0; echo $? > $0.rc'' $f > $f.log 2>&1 < /dev/null & until [ -s $f.rc ]; do sleep 1; done & tail --pid=$! -n +1 -f $f.log; exit $(cat $f.rc)'

if ($LASTEXITCODE -eq 0) {
    Write-Host "`n================================================================" -ForegroundColor Green
    Write-Host "   >>> Deploy successful! Site is live on http://102.203.201.67 <<<" -ForegroundColor Green
    Write-Host "================================================================" -ForegroundColor Green
    # Tell the client's project page what went live. A problem there is printed and never fails the deploy.
    try { & "$PSScriptRoot\deploy-report.ps1" -From $before } catch { Write-Host "Project page was not updated: $_" -ForegroundColor Yellow }
} else {
    Write-Host "`nDeployment FAILED (a command on the server returned an error). Review the output above;" -ForegroundColor Red
    Write-Host "the site may be running the previous version or be partially updated." -ForegroundColor Red
    exit 1
}
