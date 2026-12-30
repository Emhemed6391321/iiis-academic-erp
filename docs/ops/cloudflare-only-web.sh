#!/bin/bash
# Web ports 80 and 443 open to Cloudflare only, so nobody reaches the server around it. Port 22 is never touched. Run from this computer:
#   ssh root@102.203.201.67 "bash -s check" < docs/ops/cloudflare-only-web.sh
#   check: reads only.  apply: refuses unless both names already answer through Cloudflare, and goes back by itself if they stop.
#   rollback: ports 80 and 443 open to everybody again. Do it BEFORE turning the records back to «DNS only».
# Cloudflare rarely changes its ranges (https://www.cloudflare.com/ips): then run apply again and update app.trusted_proxies.
set -Eeuo pipefail
SITE=www.edartelmahed.ly
APEX=edartelmahed.ly

through() { curl -s -o /dev/null -D - -m 20 "https://$1/login" | tr -d '\r' | grep -i '^cf-ray:' >/dev/null; } # not grep -q: it closes the pipe early and pipefail calls that a failure
answers() { [ "$(curl -s -o /dev/null -m 20 -w '%{http_code}' "https://$SITE/login")" = 200 ] && through $SITE && through $APEX; }
ranges() {
  local r; r=$(curl -fsS -m 20 https://www.cloudflare.com/ips-v4; echo; curl -fsS -m 20 https://www.cloudflare.com/ips-v6)
  r=$(grep -E '^[0-9a-f.:]+/[0-9]+$' <<<"$r")
  [ "$(wc -l <<<"$r")" -ge 15 ] || { echo "the Cloudflare list looks wrong" >&2; return 1; }
  echo "$r"
}
open_all() { ufw allow 80/tcp; ufw allow 443/tcp; ufw allow 443/udp; }

main() { # a function, so the whole script is read before it starts and no command inside can swallow the rest of it
  [ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
  ufw status | grep -E '^22/tcp +ALLOW' >/dev/null || { echo "port 22 is not open in ufw: stop"; exit 2; }
  R=$(ranges)
  case "${1:-check}" in
    check)
      ufw status; echo "ranges: $(wc -l <<<"$R")"
      for n in $SITE $APEX; do through $n && echo "$n: through Cloudflare" || echo "$n: NOT through Cloudflare, apply would refuse"; done
      while read -r r; do ufw --dry-run allow proto tcp from "$r" to any port 80,443 >/dev/null </dev/null || { echo "ufw refuses $r"; exit 1; }; done <<<"$R"
      echo "ufw accepts every range" ;;
    apply)
      answers || { echo "the site does not answer through Cloudflare: nothing changed"; exit 2; }
      while read -r r; do ufw allow proto tcp from "$r" to any port 80,443 comment cloudflare >/dev/null </dev/null; done <<<"$R"
      ufw delete allow 80/tcp; ufw delete allow 443/tcp; ufw delete allow 443/udp
      sleep 3
      answers || { sleep 10; answers; } || { open_all; echo "the site stopped answering: ports opened again"; exit 1; }
      ufw status; echo "done" ;;
    rollback)
      open_all
      while read -r r; do ufw delete allow proto tcp from "$r" to any port 80,443 >/dev/null </dev/null; done <<<"$R"
      ufw status ;;
    *) echo "check | apply | rollback"; exit 2 ;;
  esac
}
main "$@" </dev/null
