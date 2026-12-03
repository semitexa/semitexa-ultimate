#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────────────────────
# Published-install proof: install Semitexa the way a newcomer does, from
# public sources only, and fail if any step of that path does not work.
#
# tools/stack-smoke.sh proves the development lines boot together. This proves
# what people actually get: the install.sh semitexa.com serves, the
# semitexa/installer image it pulls, and the semitexa/ultimate release
# Packagist hands to `composer create-project`. Nothing from this checkout is
# used — on purpose: a release that only works from a workspace is the failure
# this exists to catch.
#
# Usage (needs docker with Compose v2 and curl; no PHP, no Composer):
#
#   tools/published-install.sh [--expect-version 2026.10.19.0811] [--workdir DIR] [--keep]
#
#   --expect-version  wait (up to 20 min) until Packagist lists this
#                     semitexa/ultimate version, and (up to 30 min) until
#                     Docker Hub has the semitexa/installer image of the
#                     installer version it pins; install with that image, not
#                     `latest`; then require the project to have installed
#                     exactly the semitexa/* versions it pins
#   --workdir         where the throwaway project goes (default: a temp dir)
#   --keep            leave the project, its containers and images behind
#
# Environment:
#   SEMITEXA_INSTALL_URL   the install.sh to run (default https://semitexa.com/install.sh)
#   SEMITEXA_APP_HOST      where the app's published port is reached (default
#                          localhost); under docker:dind it is the daemon's
#                          host, as on GitLab (tools/published-install-dind.sh)
#
# Stages, in the order the README promises them: prerequisites, packagist,
# installer-image, install (curl | bash -s <name> --start), page, orm-sync,
# self-test, cli, pins, agent-docs, test-run. The first failing stage stops the run; a summary table is printed
# last and written to <workdir>/summary.txt, with every stage's output in
# <workdir>/logs/. Exit status is non-zero when any stage failed.
# ─────────────────────────────────────────────────────────────────────────────
set -u

# One compound command, parsed before it runs: see tools/soak/soak.sh.
{

INSTALL_URL=${SEMITEXA_INSTALL_URL:-https://semitexa.com/install.sh}
APP_HOST=${SEMITEXA_APP_HOST:-localhost}
EXPECT_VERSION=''
WORKDIR=''
KEEP=0

while [ $# -gt 0 ]; do
    case $1 in
        --expect-version) EXPECT_VERSION=$2; shift 2 ;;
        --workdir) WORKDIR=$2; shift 2 ;;
        --keep) KEEP=1; shift ;;
        *) echo "unknown argument: $1" >&2; exit 2 ;;
    esac
done

[ -n "$WORKDIR" ] || WORKDIR=$(mktemp -d "${TMPDIR:-/tmp}/semitexa-published-install.XXXXXX")
case $WORKDIR in /*) ;; *) WORKDIR=$PWD/$WORKDIR ;; esac
mkdir -p "$WORKDIR/logs"
NAME="published-install-$(date -u +%H%M%S)"
PROJECT="$WORKDIR/$NAME"
SUMMARY="$WORKDIR/summary.txt"
: > "$SUMMARY"
FAILED=0

# stage <name> <command...>: run it, time it, keep its output, stop at the first failure.
stage() {
    local name=$1 started status
    shift
    if [ "$FAILED" -ne 0 ]; then
        printf '%-16s %-5s %s\n' "$name" 'SKIP' '' >> "$SUMMARY"
        return 0
    fi
    started=$(date +%s)
    echo "── $name"
    "$@" > "$WORKDIR/logs/$name.log" 2>&1 < /dev/null
    status=$?
    if [ "$status" -eq 0 ]; then
        printf '%-16s %-5s %ss\n' "$name" 'OK' "$(( $(date +%s) - started ))" >> "$SUMMARY"
    else
        FAILED=1
        printf '%-16s %-5s %ss  exit %s, see logs/%s.log\n' "$name" 'FAIL' "$(( $(date +%s) - started ))" "$status" "$name" >> "$SUMMARY"
        tail -n 30 "$WORKDIR/logs/$name.log" | sed 's/^/   | /'
    fi
}

port() { sed -n 's/^SWOOLE_PORT=//p' "$PROJECT/.env" 2>/dev/null | tail -n 1; }

prerequisites() {
    docker info > /dev/null || { echo 'docker is not reachable'; return 1; }
    docker compose version | grep -q -E 'v[2-9]|version [2-9]' || { echo 'Compose v2 is required'; return 1; }
    curl -fsS -o /dev/null "$INSTALL_URL" || { echo "cannot fetch $INSTALL_URL"; return 1; }
}

# Packagist's view of semitexa/ultimate: what create-project will be handed.
ultimate_metadata() { curl -fsS "https://repo.packagist.org/p2/semitexa/ultimate.json"; }

wait_for_packagist() {
    local deadline=$(( $(date +%s) + 1200 ))
    while :; do
        if ultimate_metadata | grep -q "\"version\":\"$EXPECT_VERSION\""; then
            echo "Packagist lists semitexa/ultimate $EXPECT_VERSION"
            return 0
        fi
        [ "$(date +%s)" -lt "$deadline" ] || { echo "Packagist still does not list $EXPECT_VERSION after 20 min"; return 1; }
        sleep 30
    done
}

# The semitexa/installer version ultimate $EXPECT_VERSION pins, read as pins()
# reads Packagist's minified metadata, in a PHP container: the host has none.
installer_pin() {
    ultimate_metadata | docker run --rm -i -e EXPECT="$EXPECT_VERSION" php:8.4-cli-alpine php -r '
        $d = json_decode(stream_get_contents(STDIN), true);
        $current = [];
        foreach ($d["packages"]["semitexa/ultimate"] ?? [] as $v) {
            foreach ($v as $key => $value) {
                if ($value === "__unset") { unset($current[$key]); } else { $current[$key] = $value; }
            }
            if (($current["version"] ?? "") === getenv("EXPECT")) {
                echo $current["require"]["semitexa/installer"] ?? "", "\n";
                exit(0);
            }
        }
        fwrite(STDERR, "version not in the metadata\n"); exit(1);'
}

# The release's own installer image. The installer's tag builds it, and a
# release tags the installer and ultimate together, so this run used to start
# while that build was still going and test the image before it: `latest`
# moves only when the build ends. A release run waits for the image of the
# version ultimate pins and installs with exactly that one; the nightly run
# installs with `latest`, as a newcomer does.
wait_for_installer_image() {
    local version deadline
    rm -f "$WORKDIR/installer-image"
    version=$(installer_pin) || { echo "cannot read the semitexa/installer pin of ultimate $EXPECT_VERSION"; return 1; }
    case $version in
        20[0-9][0-9].[0-9]*) ;;
        '') echo "ultimate $EXPECT_VERSION pins no semitexa/installer"; return 1 ;;
        *) echo "ultimate $EXPECT_VERSION pins semitexa/installer '$version', not one release"; return 1 ;;
    esac
    local left
    deadline=$(( $(date +%s) + 1800 ))
    while :; do
        left=$(( deadline - $(date +%s) ))
        [ "$left" -gt 0 ] || { echo "Docker Hub still has no semitexa/installer:$version after 30 min"; return 1; }
        # Bounded: a Docker Hub that takes the connection and never answers
        # would otherwise hold the run past its own deadline.
        if curl -fsS --max-time "$(( left < 30 ? left : 30 ))" -o /dev/null "https://hub.docker.com/v2/repositories/semitexa/installer/tags/$version"; then
            printf '%s\n' "semitexa/installer:$version" > "$WORKDIR/installer-image"
            echo "Docker Hub has semitexa/installer:$version"
            return 0
        fi
        left=$(( deadline - $(date +%s) ))
        [ "$left" -gt 0 ] && sleep "$(( left < 30 ? left : 30 ))"
    done
}

install() {
    cd "$WORKDIR" || return 1
    local image=''
    # Only a release run reads it: a nightly run in the same --workdir must
    # not pick up the image an earlier release run saved there.
    [ -n "$EXPECT_VERSION" ] && [ -f "$WORKDIR/installer-image" ] && image=$(cat "$WORKDIR/installer-image")
    [ -z "$image" ] || echo "with the release's installer image $image"
    # Exactly the one-liner the README gives, non-interactive.
    curl -fsSL "$INSTALL_URL" | SEMITEXA_INSTALLER_IMAGE=${image:-${SEMITEXA_INSTALLER_IMAGE:-}} bash -s "$NAME" --start
}

page() {
    local p body
    p=$(port)
    [ -n "$p" ] || { echo 'no SWOOLE_PORT in the project .env'; return 1; }
    # The first request after a start can land while workers are still booting.
    body=$(curl -fsS --retry 30 --retry-connrefused --retry-delay 2 --retry-all-errors "http://$APP_HOST:$p/") || { echo "GET http://$APP_HOST:$p/ failed"; return 1; }
    printf '%s' "$body" | grep -q -i '<title>[^<]*Semitexa' || { echo 'the home page has no Semitexa title:'; printf '%s' "$body" | head -c 600; return 1; }
    echo "GET http://$APP_HOST:$p/ answered the Semitexa home page"
}

in_project() { cd "$PROJECT" && "$@"; }

# Every semitexa/* package installed at exactly the version this ultimate release pins.
pins() {
    local pinned installed
    # The project's own PHP reads the metadata: the host needs none. Packagist's
    # p2 files are minified — a version lists only what changed from the one
    # before it ("__unset" removes a key) — so the versions are replayed in order.
    pinned=$(ultimate_metadata | (cd "$PROJECT" && docker compose exec -T -e EXPECT="$EXPECT_VERSION" app php -r '
        $d = json_decode(stream_get_contents(STDIN), true);
        $current = [];
        foreach ($d["packages"]["semitexa/ultimate"] ?? [] as $v) {
            foreach ($v as $key => $value) {
                if ($value === "__unset") { unset($current[$key]); } else { $current[$key] = $value; }
            }
            if (($current["version"] ?? "") === getenv("EXPECT")) {
                foreach ($current["require"] ?? [] as $name => $c) { if (str_starts_with($name, "semitexa/")) echo $name, " ", $c, "\n"; }
                exit(0);
            }
        }
        fwrite(STDERR, "version not in the metadata\n"); exit(1);')) || return 1
    [ -n "$pinned" ] || { echo "ultimate $EXPECT_VERSION pins no semitexa/* package"; return 1; }
    installed=$(cd "$PROJECT" && docker compose exec -T app php -r '
        $d = json_decode(file_get_contents("vendor/composer/installed.json"), true);
        foreach ($d["packages"] ?? $d as $p) { if (str_starts_with($p["name"], "semitexa/")) echo $p["name"], " ", $p["version"], "\n"; }') || return 1
    local bad=0 name want got
    while read -r name want; do
        got=$(printf '%s\n' "$installed" | awk -v n="$name" '$1 == n { print $2 }')
        if [ "$got" != "$want" ]; then
            echo "$name: ultimate $EXPECT_VERSION pins $want, the project installed ${got:-nothing}"
            bad=1
        fi
    done <<EOF
$pinned
EOF
    [ "$bad" -eq 0 ] && echo "every semitexa/* package matches ultimate $EXPECT_VERSION ($(printf '%s\n' "$pinned" | grep -c .) pins)"
    return "$bad"
}

# The six agent docs, from step 7e of one source for bin/semitexa: the installer
# writes each into a new project (ultimate no longer carries them), so each must be
# there, byte for byte the copy the project's installer package ships. Release
# 2026.12.03.0000 was checked by hand (Fable's condition); this is that check.
agent_docs() {
    local doc shipped bad=0
    for doc in AGENTS.md AGENTS_DOCTRINE.md AI_CONTEXT.md AI_ENTRY.md AI_REFERENCE.md CLAUDE.md; do
        shipped="$PROJECT/vendor/semitexa/installer/scaffold/$doc"
        if [ ! -s "$PROJECT/$doc" ]; then
            echo "$doc: missing or empty in the new project"
            bad=1
        elif [ ! -f "$shipped" ]; then
            echo "$doc: vendor/semitexa/installer/scaffold ships no $doc to compare with"
            bad=1
        elif ! cmp -s "$PROJECT/$doc" "$shipped"; then
            echo "$doc: differs from the copy semitexa/installer ships"
            bad=1
        fi
    done
    [ "$bad" -eq 0 ] && echo 'the six agent docs are the installer'"'"'s'
    return "$bad"
}

# A new project's own checks on this runner, the way a CI job would run them
# (idea-projects-get-ci-for-their-own-host): a GitHub-hosted runner is a plain VM
# with a Docker daemon, nothing Semitexa-specific. A CI job starts from a clean
# checkout of the project's repository (no vendor/, no .env, nothing started), so
# the project is cloned and the two commands run there: bin/semitexa install,
# then bin/semitexa test:run. The project ships no E2E spec, so one is committed
# first, or the Playwright phase would pass by finding none.
# Proven 03.12 on runs 47014070733, 47017602221 and 47020771571 (44 s in a checkout).
test_run() {
    # A caller's GIT_DIR or GIT_WORK_TREE would point the git commands below at
    # the caller's repository: commit the new project into it, clone from it
    # (review of #192). This stage's git is the new project's only.
    unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_OBJECT_DIRECTORY GIT_COMMON_DIR
    # Named after the run, so two runs on one host do not share a compose project.
    local co="$WORKDIR/$NAME-checkout" out status
    mkdir -p "$PROJECT/src/modules/Hello/tests/E2E" || return 1
    cat > "$PROJECT/src/modules/Hello/tests/E2E/home.spec.ts" <<'SPEC' || return 1
import { test, expect } from '@playwright/test';

test('the home page answers', async ({ page }) => {
    const res = await page.goto('/');
    expect(res?.status()).toBeLessThan(400);
});
SPEC
    (cd "$PROJECT" && { [ -d .git ] || git init -q; } && git add -A \
        && git -c user.name=published-install -c user.email=published-install@example.invalid commit -q --allow-empty -m 'the project as a CI checks it out') || { echo 'could not commit the new project'; return 1; }
    rm -rf "$co" && git clone -q "$PROJECT" "$co" || { echo 'could not clone the new project'; return 1; }
    [ ! -e "$co/vendor" ] && [ ! -e "$co/.env" ] || { echo 'the checkout carries vendor/ or .env: it is not what a CI job gets'; return 1; }
    (cd "$co" && sh bin/semitexa install) || { echo 'bin/semitexa install failed in a clean checkout'; return 1; }
    out=$(cd "$co" && sh bin/semitexa test:run 2>&1)
    status=$?
    printf '%s\n' "$out"
    [ "$status" -eq 0 ] || return "$status"
    # Both phases ran: a run that skipped E2E is not the proof this stage is for.
    printf '%s\n' "$out" | grep -q 'PHPUnit phase passed' || { echo 'test:run passed without its PHPUnit phase'; return 1; }
    printf '%s\n' "$out" | grep -q 'E2E phase passed' || { echo 'test:run passed without running the E2E spec'; return 1; }
}

cleanup() {
    [ "$KEEP" -eq 1 ] && return 0
    # The test-run stage's checkout runs containers of its own (install and
    # test:run register nothing outside it: only server:start reconciles an app).
    if [ -d "$WORKDIR/$NAME-checkout" ]; then
        (cd "$WORKDIR/$NAME-checkout" && docker compose down -v --remove-orphans --rmi local > /dev/null 2>&1)
        rm -rf "$WORKDIR/$NAME-checkout" 2> /dev/null || docker run --rm -v "$WORKDIR":/w alpine rm -rf "/w/$NAME-checkout"
    fi
    [ -d "$PROJECT" ] || return 0
    (
        cd "$PROJECT" || exit 0
        app_id=$(sed -n 's/^SEMITEXA_APP_ID=//p' .env 2>/dev/null | tail -n 1)
        docker compose down -v --remove-orphans --rmi local > /dev/null 2>&1
        [ -z "$app_id" ] || sh bin/semitexa local-app:remove "$app_id" > /dev/null 2>&1
    )
    # Containers ran as the host user, but a setup step may have left root-owned files.
    rm -rf "$PROJECT" 2> /dev/null || docker run --rm -v "$WORKDIR":/w alpine rm -rf "/w/$NAME"
}
trap cleanup EXIT

echo "published install: $INSTALL_URL${EXPECT_VERSION:+, ultimate $EXPECT_VERSION}, in $WORKDIR"
stage prerequisites prerequisites
[ -z "$EXPECT_VERSION" ] || stage packagist wait_for_packagist
[ -z "$EXPECT_VERSION" ] || stage installer-image wait_for_installer_image
stage install install
stage page page
stage orm-sync in_project sh bin/semitexa orm:sync
stage self-test in_project sh bin/semitexa self-test
stage cli in_project sh bin/semitexa list
[ -z "$EXPECT_VERSION" ] || stage pins pins
stage agent-docs agent_docs
stage test-run test_run

echo
echo "published install, $(date -u +%Y-%m-%dT%H:%M:%SZ):"
cat "$SUMMARY"
[ "$FAILED" -eq 0 ] && echo 'RESULT: PASS' || echo 'RESULT: FAIL'
exit "$FAILED"
}
