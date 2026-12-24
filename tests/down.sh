#!/usr/bin/env bash
# down.sh <panel>: takes away everything up.sh made.
export MSYS_NO_PATHCONV=1; panel=$1-panel-1
docker rm -f "$1-alertx" >/dev/null 2>&1; docker network disconnect ${NET:-byteprint-alertx} "$panel" 2>/dev/null; docker network rm ${NET:-byteprint-alertx} >/dev/null 2>&1
docker exec "$panel" sh -c "cp /etc/ssl/certs/ca-certificates.crt /tmp/alertx-ca && sed '/^# ALERTS TEST/,/^# ALERTS END/d' /tmp/alertx-ca > /etc/ssl/certs/ca-certificates.crt; rm -rf /tmp/alertx-ca /tmp/alertx-tls /tmp/alertx-src"
