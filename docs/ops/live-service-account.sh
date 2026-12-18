#!/bin/bash
# Moves the live service from root to its own account (iiis). Run from this computer:
#   ssh root@102.203.201.67 "cat > /root/live-service-account.sh; bash /root/live-service-account.sh check" < docs/ops/live-service-account.sh
#   check: reads only.  apply: stops the site for a few seconds.  rollback: back to root.
# The last two run detached on the server, so a dropped connection cannot leave them half done.
# No data file is moved, copied over or edited: only owners and modes change, and root can still read everything,
# so going back only needs the old unit, web config and crontab. `apply` goes back by itself when a check fails.
set -Eeuo pipefail
L=/var/www/iiis_erp
A=iiis
H=/var/lib/$A
UNIT=/etc/systemd/system/iiis-erp.service
CADDY=/etc/frankenphp/Caddyfile
SAVE=/root/iiis-service-account
SITE=www.edartelmahed.ly
PHP="/usr/local/bin/frankenphp php-cli"
DB=$L/$(grep -E '^DB_DATABASE=' $L/.env | tail -n1 | cut -d= -f2- | tr -d "\"'[:cntrl:]")

say() { echo "== $*"; }
http() { curl -sk -o /dev/null -m 10 -w '%{http_code}' --resolve "$SITE:443:127.0.0.1" "https://$SITE$1" || true; }
serial() { echo | openssl s_client -connect 127.0.0.1:443 -servername $SITE 2>/dev/null | openssl x509 -noout -serial; }
files() { (cd $L/storage/app && find . -type f -printf '%P %s %T@\n' | LC_ALL=C sort | sha256sum); }
wait_up() { for _ in $(seq 20); do [ "$(http /login)" = 200 ] && return 0; sleep 1; done; return 1; }

preflight() {
  [ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
  [ -s "$DB" ] || { echo "live database not found: $DB"; exit 2; }
  [ "$(http /login)" = 200 ] || { echo "the site does not answer 200 before the change"; exit 2; }
  grep -q '^ExecStart=/usr/local/bin/frankenphp run --config /etc/frankenphp/Caddyfile' $UNIT || { echo "unexpected unit file"; exit 2; }
  [ "$(crontab -l | grep -c 'iiis:backup-run')" = 1 ] || { echo "unexpected crontab"; exit 2; }
  [ -z "$(cd $L && git status --porcelain --untracked-files=no)" ] || { echo "the code on the server has local changes"; exit 2; }
  [ -d /root/.local/share/caddy/certificates ] || { echo "certificates not found"; exit 2; }
  say "database $DB ($(stat -c '%U %a %s bytes' "$DB"))"
  say "service user now: $(systemctl show -p User --value iiis-erp)  certificate: $(serial)"
}

rollback() {
  say "going back to root"
  cp -p $SAVE/iiis-erp.service $UNIT
  cp -p $SAVE/Caddyfile $CADDY
  crontab $SAVE/crontab
  systemctl daemon-reload
  systemctl restart iiis-erp
  wait_up && say "the site is back on the previous setup" || { echo "!!! the site does not answer: journalctl -u iiis-erp"; exit 9; }
}

# Real work in every place the service writes to; leaves nothing behind.
probe_file() {
  cat > $H/check.php <<'EOF'
<?php
chdir($argv[1]); require 'vendor/autoload.php'; $a = require 'bootstrap/app.php'; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
DB::beginTransaction(); $n = DB::table('branches')->update(['updated_at' => now()]); DB::rollBack();
$ok = ['database' => $n > 0, 'cache' => Cache::put('svc-check', 1, 5) && Cache::pull('svc-check') === 1];
foreach (['local', 'public'] as $d) { $ok["disk $d"] = Storage::disk($d)->put('svc-check/x', 'x') && Storage::disk($d)->deleteDirectory('svc-check'); }
$v = app(App\Services\SecureFileVaultService::class); $doc = App\Models\StudentDocument::withoutGlobalScopes()->latest('id')->first();
$ok['student document'] = ! $doc || (bool) $v->retrieveDecrypted($doc->file_path);
foreach ($ok as $k => $r) { echo $k, ': ', $r ? 'ok' : 'FAILED', PHP_EOL; }
exit(in_array(false, $ok, true) ? 1 : 0);
EOF
}

own() {
  chown -R $A:$A $L/storage $L/public/uploads
  for f in "$DB" "$DB-wal" "$DB-shm"; do [ ! -e "$f" ] || chown $A:$A "$f"; done
}

apply() {
  preflight
  grep -q "^User=$A$" $UNIT && { echo "already applied"; exit 0; }
  command -v setfacl >/dev/null || DEBIAN_FRONTEND=noninteractive apt-get install -y -q acl
  say "verified backup first (the site stays online)"
  (cd $L && $PHP artisan iiis:predeploy-backup --release=before-service-account --no-prune | grep -E '^(SNAPSHOT|SHA256)=')

  mkdir -p -m 700 $SAVE
  cp -p $UNIT $SAVE/iiis-erp.service; cp -p $CADDY $SAVE/Caddyfile; crontab -l > $SAVE/crontab
  [ -s $SAVE/owners.txt ] || find $L -xdev -not -path "$L/vendor/*" -printf '%U:%G %m %p\n' > $SAVE/owners.txt
  local cert; cert=$(serial)

  id -u $A >/dev/null 2>&1 || useradd --system --user-group --home-dir $H --shell /usr/sbin/nologin $A
  install -d -o $A -g $A -m 700 $H
  mkdir -p $H/.local/share $L/public/uploads/curriculum
  cp -a /root/.local/share/caddy $H/.local/share/
  chown -R $A:$A $H

  # The new web config: same sites, without the local admin port (any account on the server could use it to change this service).
  sed '0,/^{$/s//{\n\tadmin off/' $SAVE/Caddyfile > $SAVE/Caddyfile.new
  grep -q 'admin off' $SAVE/Caddyfile.new
  /usr/local/bin/frankenphp validate --config $SAVE/Caddyfile.new --adapter caddyfile >/dev/null 2>&1 || { echo "web config rejected, nothing changed"; exit 3; }

  probe_file
  $PHP $H/check.php $L >/dev/null || { echo "a check fails on the CURRENT setup, nothing changed:"; $PHP $H/check.php $L; exit 3; }

  say "stopping the site"
  trap 'trap - ERR; echo "!!! failed at line $LINENO"; rollback; exit 8' ERR
  local t0; t0=$(date +%s%N)
  systemctl stop iiis-erp
  local sum0 files0; sum0=$(sha256sum < "$DB"); files0=$(files)

  # Code belongs to root; the account may write only its data. The database sits in the app folder and SQLite creates files beside it,
  # so the folder is group-writable and ReadOnlyPaths below keeps the code in it from being renamed or replaced.
  # No sticky bit here: with fs.protected_regular=2 (Ubuntu) it makes the database read-only for root, i.e. for deploys.
  find $L -xdev -path $L/storage -prune -o -user www-data -exec chown -h root:root {} +
  find $L/database $L/bootstrap -perm -o+w ! -type l -exec chmod go-w {} +
  chown root:$A $L $L/.env
  chmod 775 $L
  chmod 640 $L/.env
  find $L -maxdepth 1 -type f \( -name '.env.b*' -o -name 'academic_system.before*' \) -exec chmod 600 {} +
  own
  chmod 600 "$DB"
  chmod 750 $L/storage
  # Files that root creates later (logs, for example) stay usable by the service. Private folders (0700) do not: see the runbook.
  find $L/storage $L/public/uploads -type d -exec setfacl -m d:u:$A:rwX,d:o::- {} +

  cp $SAVE/Caddyfile.new $CADDY
  cat > $UNIT <<EOF
[Unit]
Description=IIIS Academic ERP Server
After=network.target

[Service]
Type=simple
User=$A
Group=$A
Environment=HOME=$H
AmbientCapabilities=CAP_NET_BIND_SERVICE
CapabilityBoundingSet=CAP_NET_BIND_SERVICE
NoNewPrivileges=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectHome=yes
ProtectSystem=strict
ReadWritePaths=$L $H $L/public/uploads
ReadOnlyPaths=$L/app $L/bootstrap $L/config $L/database $L/lang $L/public $L/resources $L/routes $L/vendor $L/.git $L/.env $L/artisan
InaccessiblePaths=-/var/backups -/var/www/iiis_staging
WorkingDirectory=$L
ExecStart=/usr/local/bin/frankenphp run --config $CADDY --adapter caddyfile

Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF
  [ "$(sha256sum < "$DB")" = "$sum0" ]
  [ "$(files)" = "$files0" ]
  say "database and stored files are byte-for-byte / file-for-file the same"
  systemctl daemon-reload
  systemctl start iiis-erp
  wait_up
  say "site answers again after $(( ($(date +%s%N) - t0) / 1000000 )) ms"

  local pid; pid=$(systemctl show -p MainPID --value iiis-erp)
  [ "$(ps -o uid= -p $pid | tr -d ' ')" = "$(id -u $A)" ]
  [ "$(serial)" = "$cert" ]
  local in="nsenter -t $pid -m setpriv --reuid=$A --regid=$A --clear-groups env HOME=$H"
  $in $PHP $H/check.php $L
  rm -f $H/check.php
  [ -z "$(cd $L && git status --porcelain --untracked-files=no)" ]
  $in test ! -w $L/public/index.php
  $in test ! -w $L/.env
  if $in mv $L/vendor $L/vendor.x 2>/dev/null; then mv $L/vendor.x $L/vendor; false; fi
  (cd $L && $PHP -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("BEGIN IMMEDIATE"); $p->exec("CREATE TABLE svc_check (a)"); $p->exec("ROLLBACK");' "$DB") # root (deploys) can still write
  $in test -w $L/public/uploads/curriculum
  for u in /up /sw.js /manifest.json; do [ "$(http $u)" = 200 ]; done

  # The nightly backup shares folders with the backup screen, so it runs as the same account.
  sed 's#/usr/local/bin/frankenphp php-cli artisan iiis:backup-run#/usr/sbin/runuser -u '$A' -- &#' $SAVE/crontab | crontab -
  crontab -l | grep -q "runuser -u $A -- .*iiis:backup-run"
  trap - ERR
  say "done. The service runs as $(systemctl show -p User --value iiis-erp). Old setup kept in $SAVE"
}

# Detached, with a log that this connection only follows.
detached() {
  local log=/root/iiis-service-account.log
  : > $log
  setsid bash "$0" "$1-now" >> $log 2>&1 < /dev/null &
  local job=$!
  tail -n +1 -f --pid=$job $log
  wait $job
}

case "${1:-check}" in
  check) preflight; say "nothing was changed" ;;
  apply|rollback) detached "$1" ;;
  apply-now) apply ;;
  rollback-now) [ -s $SAVE/iiis-erp.service ] || { echo "nothing to roll back"; exit 2; }; rollback ;;
  *) echo "check | apply | rollback"; exit 2 ;;
esac
