#!/usr/bin/env bash
# tests/run.sh <panel> [part...]: everything the tests need is made, run and taken away again. The extension must be installed on that panel
# (byteprint-live1, byteprint-all ...). One line for each part; the exit code is not 0 if anything was wrong or did not run.
set -u; cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1
[ $# -ge 1 ] || { echo "usage: tests/run.sh <panel> [part...]"; exit 2; }
box=$1-panel-1; shift
parts=${*:-units rights deploy hook private env packages python starters large many zrzur ssrf gone}
docker exec "$box" test -f /app/extensions/apps/extension.json || { echo "not run: Apps is not installed on $box"; exit 1; }
if ! docker image inspect byteprint-apps-node:1 >/dev/null 2>&1; then docker build -q -t byteprint-apps-node:1 -f tests/images/Dockerfile.node tests/images >/dev/null || { echo "not run: the node image"; exit 1; }; fi
if ! docker image inspect byteprint-apps-python:1 >/dev/null 2>&1; then docker build -q -t byteprint-apps-python:1 -f tests/images/Dockerfile.py tests/images >/dev/null || { echo "not run: the python image"; exit 1; }; fi
python=$(command -v python || command -v python3)
[ -d tests/repos/large.git ] || bash tests/repos.sh >/dev/null || { echo "not run: the repositories"; exit 1; }
port=$("$python" -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1])')
log=tests/repos/gitserve.log
if docker exec "$box" getent hosts host.docker.internal >/dev/null 2>&1; then
    (cd tests && exec "$python" gitserve.py repos "$port") >"$log" 2>&1 & server=$!
    git="http://host.docker.internal:$port"
else
    # A Docker that does not know this computer from inside: a small server of its own on the panel's network, gone when it stops.
    side="appsx-git-$port"
    net=$(docker inspect -f '{{range $name, $at := .NetworkSettings.Networks}}{{$name}} {{end}}' "$box" | awk '{print $1}')
    docker run -d --rm --name "$side" --network "$net" --memory 200m --cpu-shares 128 -w /tmp --pull=never --entrypoint sh ghcr.io/pterodactyl/yolks:nodejs_22 -c "while [ ! -f go ]; do sleep 1; done; cd g; export HOME=/tmp; git config --global safe.directory \"*\"; exec python3 gitserve.py repos $port 0.0.0.0" >/dev/null || { echo "not run: the repositories could not be served"; exit 1; }
    tar -C tests -cf - gitserve.py repos | docker exec -i "$side" sh -c 'mkdir -p /tmp/g && tar -C /tmp/g -xf - && touch /tmp/go'
    git="http://$side:$port"
    server=
    sleep 3
fi
clean() {
    docker exec "$box" php /tmp/appsx-seed.php remove >/dev/null 2>&1
    docker exec "$box" sh -c 'rm -rf /tmp/appsx-seed.php /tmp/appsx-panel.php /tmp/appsx-units' >/dev/null 2>&1
    [ -n "$server" ] && kill $server 2>/dev/null
    [ -z "${side:-}" ] || docker stop -t 1 "$side" >/dev/null 2>&1
}
trap clean EXIT
docker cp tests/seed.php "$box:/tmp/appsx-seed.php" >/dev/null; docker cp tests/panel.php "$box:/tmp/appsx-panel.php" >/dev/null
bad=0
began=$(docker exec "$box" date "+%F %T")
docker exec "$box" php /tmp/appsx-seed.php remove >/dev/null 2>&1
made=$(docker exec -e APPS_GIT="$git" -e APPS_PORT="${APPS_PORT:-47610}" "$box" php /tmp/appsx-seed.php 2>&1)
[ "$(printf '%s\n' "$made" | grep -cE '^(node|python|empty) ')" = 3 ] || { echo "not run: the test servers could not be made"; printf '%s\n' "$made" | head -12; exit 1; }
for part in $parts; do
    if [ "$part" = units ]; then
        docker exec "$box" sh -c 'rm -rf /tmp/appsx-units; mkdir /tmp/appsx-units'
        docker cp php "$box:/tmp/appsx-units/" >/dev/null; docker cp resources "$box:/tmp/appsx-units/" >/dev/null; docker cp tests "$box:/tmp/appsx-units/" >/dev/null
        out=$(docker exec "$box" timeout 1150 php /tmp/appsx-units/tests/units.php 2>&1); code=$?
    else
        out=$(docker exec -e APPS_GIT="$git" "$box" timeout 1150 php /tmp/appsx-panel.php "$part" 2>&1); code=$?
    fi
    mkdir -p tests/repos; printf '%s\n' "$out" > "tests/repos/$part.log"
    total=$(printf '%s\n' "$out" | grep -E '^[0-9]+ checks, [0-9]+ wrong' | tail -1)
    if [ -z "$total" ]; then echo "$part: did not run to its end"; printf '%s\n' "$out" > "tests/repos/$part-broke-$(date +%H%M%S).txt"; printf '%s\n' "$out" | grep -v '^ *$' | head -12; echo ...; printf '%s\n' "$out" | tail -15; bad=1; continue; fi
    asked=${total%% *}; wrong=$(echo "$total" | awk '{print $3}')
    skipped=$(printf '%s\n' "$out" | grep -E '^ +skipped:' | sed 's/^ *//')
    if [ -n "$skipped" ]; then echo "$part: $skipped"; continue; fi
    if [ "$wrong" = 0 ] && [ "$code" = 0 ] && [ "$asked" != 0 ]; then echo "$part: $asked right"; else echo "$part: $((asked - wrong)) right, $wrong wrong"; printf '%s\n' "$out" | grep WRONG | head -20; bad=1; fi
    printf '%s\n' "$out" | grep -E '^ +timing:' | sed 's/^ */   /'
done
# A refusal must never leave the extension marked as broken.
failures=$(docker exec "$box" sh -c "grep -h 'Failed to load \"apps\"' /app/storage/logs/laravel-\$(date +%F).log 2>/dev/null" | awk -v since="[$began" '$1" "$2 >= since' | wc -l)
if [ "$failures" = 0 ]; then echo "log: nothing marked the extension as failed"; else echo "log: Failed to load \"apps\" $failures times"; bad=1; fi
exit $bad
