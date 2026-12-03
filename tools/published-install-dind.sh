#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────────────────────
# The published install, test:run included, on a GitLab-style container runner:
# a job container with no Docker daemon of its own, next to a privileged
# docker:dind service it reaches over TCP.
#
# GitLab's docker executor gives a job and its services one /builds volume, so
# a path under the job's directory means the same files to the dind daemon,
# and the project's bind mounts (`.:/var/www/html`) resolve there. This script
# builds that shape on any Docker host and runs tools/published-install.sh in it.
# It proves what `make:ci --host=gitlab` writes for the docker executor; a
# runner that shares the host's socket instead stays unsupported (the host's
# daemon has no /builds).
#
# Usage (needs docker; nothing else on the host):
#
#   tools/published-install-dind.sh [--expect-version V] [--out DIR] [--keep]
#
#   --expect-version  passed to tools/published-install.sh
#   --out             where summary.txt and logs/ are copied (default: a temp dir)
#   --keep            leave the dind service, its network and volume behind
#
# Exit status is tools/published-install.sh's own.
# ─────────────────────────────────────────────────────────────────────────────
{
set -uo pipefail

DIND_IMAGE=docker:27-dind
JOB_IMAGE=docker:27-cli
RUN_ID="semitexa-dind-$$"
EXPECT=''
OUT=''
KEEP=0
while [ $# -gt 0 ]; do
    case "$1" in
        --expect-version|--out)
            # An option with no value is a usage error: `shift 2` past the
            # end fails and leaves the arguments as they are (review, #193).
            [ $# -ge 2 ] && [ -n "$2" ] || { echo "$1 needs a value" >&2; exit 2; }
            if [ "$1" = --out ]; then OUT=$2; else EXPECT=$2; fi
            shift 2 ;;
        --keep) KEEP=1; shift ;;
        *) echo "unknown option: $1" >&2; exit 2 ;;
    esac
done
OUT=${OUT:-$(mktemp -d)}
mkdir -p "$OUT" || exit 1
# Absolute: `-v results:/out` would name a Docker volume, not this directory (review, #193).
OUT=$(cd "$OUT" && pwd) || exit 1
GATE_DIR=$(cd "$(dirname "$0")" && pwd)

cleanup() {
    [ "$KEEP" = 1 ] && return 0
    # -v: the service's /var/lib/docker is an anonymous volume, gigabytes of images.
    docker rm -fv "$RUN_ID-docker" >/dev/null 2>&1
    docker network rm "$RUN_ID" >/dev/null 2>&1
    docker volume rm "$RUN_ID-builds" >/dev/null 2>&1
    return 0
}
trap cleanup EXIT

docker network create "$RUN_ID" >/dev/null || exit 1
docker volume create "$RUN_ID-builds" >/dev/null || exit 1

# The service, named `docker` on the job's network as GitLab names it. TLS off,
# as GitLab's docs show for a dind service reached at tcp://docker:2375.
docker run -d --privileged --name "$RUN_ID-docker" --network "$RUN_ID" --network-alias docker \
    -e DOCKER_TLS_CERTDIR= -v "$RUN_ID-builds:/builds" "$DIND_IMAGE" >/dev/null || exit 1

# The job: the same /builds, the daemon over TCP, the gate read-only.
docker run --rm --network "$RUN_ID" \
    -e DOCKER_HOST=tcp://docker:2375 -e SEMITEXA_APP_HOST=docker -e EXPECT="$EXPECT" \
    -v "$RUN_ID-builds:/builds" -v "$GATE_DIR:/gate:ro" -w /builds \
    "$JOB_IMAGE" sh -c '
        for i in $(seq 1 60); do docker info >/dev/null 2>&1 && break; sleep 1; done
        docker info >/dev/null 2>&1 || { echo "the dind service never answered"; exit 1; }
        apk add --no-cache bash curl git >/dev/null || exit 1
        bash /gate/published-install.sh ${EXPECT:+--expect-version "$EXPECT"} --workdir /builds/published-install
    ' 2>&1
status=$?

# What the gate kept, out of the shared volume.
docker run --rm -v "$RUN_ID-builds:/builds:ro" -v "$OUT:/out" "$JOB_IMAGE" \
    sh -c 'cp /builds/published-install/summary.txt /out/ 2>/dev/null; cp -r /builds/published-install/logs /out/ 2>/dev/null; true'

exit "$status"
}
