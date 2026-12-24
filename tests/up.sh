#!/usr/bin/env bash
# up.sh <panel>: starts receiver.py beside a test panel and lets the panel take it for chat.example.net, api.zrzur.com and hooks.example.net.
# down.sh <panel> undoes it. Only for a test panel: until then it cannot reach the real ones, which is the point.
# The network has addresses that count as public, so that the check of addresses runs as it does in real life.
set -e; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1
panel=$1-panel-1; me=$1-alertx; net=${NET:-byteprint-alertx}; work=/tmp/alertx-tls
docker network inspect $net >/dev/null 2>&1 || docker network create --internal --subnet ${SUBNET:-11.77.33.0/24} $net >/dev/null
docker rm -f "$me" >/dev/null 2>&1 || true
docker exec "$panel" sh -c "mkdir -p $work && cd $work && [ -f cert.pem ] || { cd $work && openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj '/CN=Alerts test' -keyout ca.key -out ca.pem &&
  openssl req -newkey rsa:2048 -nodes -subj '/CN=hooks.example.net' -keyout key.pem -out ask.pem && echo 'subjectAltName=DNS:chat.example.net,DNS:api.zrzur.com,DNS:hooks.example.net' > names &&
  openssl x509 -req -in ask.pem -CA ca.pem -CAkey ca.key -CAcreateserial -days 30 -extfile names -out cert.pem; } 2>/dev/null
  grep -q 'ALERTS TEST' /etc/ssl/certs/ca-certificates.crt || { echo '# ALERTS TEST'; cat $work/ca.pem; echo '# ALERTS END'; } >> /etc/ssl/certs/ca-certificates.crt"
docker create --name "$me" --network $net --network-alias chat.example.net --network-alias api.zrzur.com --network-alias hooks.example.net --network-alias badcert.example.net --entrypoint python byteprint-game:1 -u /receiver.py /cert.pem /key.pem >/dev/null
for file in cert key; do docker exec "$panel" cat $work/$file.pem > ".$file.pem"; docker cp ".$file.pem" "$me:/$file.pem" >/dev/null; rm ".$file.pem"; done
docker cp receiver.py "$me:/receiver.py" >/dev/null; docker start "$me" >/dev/null
docker network connect $net "$panel" 2>/dev/null || true
# A worker that has asked something over https before keeps the certificates of that time for a day.
docker exec -u nginx -w /app "$panel" php artisan queue:restart >/dev/null; sleep 5
docker exec "$panel" php -r 'foreach (["chat.example.net", "api.zrzur.com", "hooks.example.net"] as $one) { echo $one, " ", dns_get_record($one, DNS_A)[0]["ip"] ?? "not found", "\n"; }'
