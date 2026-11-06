param (
    [string]$msg = "System update",
    [switch]$DbOnly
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
OUT=$(mktemp)
on_exit() {
  rc=$?
  rm -f "$OUT"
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
systemctl restart iiis-erp.service

STAGE="reopen"
$PHP artisan up
SITE_DOWN=0
STAGE="done"
echo "Deploy OK. Snapshot: $SNAP"
'@
# REMOTE_END

$remoteScript = $remoteScript.Replace("__APP_DIR__", $appDir).Replace("__PHP__", $php).Replace("__REL__", $release).Replace("__DBONLY__", $dbOnlyFlag)
$remoteScript = $remoteScript -replace "`r", ""
$encoded = [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes($remoteScript))

ssh -n $server "echo $encoded | base64 -d | bash"

if ($LASTEXITCODE -eq 0) {
    Write-Host "`n================================================================" -ForegroundColor Green
    Write-Host "   >>> Deploy successful! Site is live on http://102.203.201.67 <<<" -ForegroundColor Green
    Write-Host "================================================================" -ForegroundColor Green
} else {
    Write-Host "`nDeployment FAILED (a command on the server returned an error). Review the output above;" -ForegroundColor Red
    Write-Host "the site may be running the previous version or be partially updated." -ForegroundColor Red
    exit 1
}
