#!/usr/bin/env bash
# Attacks a running site from inside its own request, and says which attack
# worked. The site is one made for this, with tools/attacks/Attacks copied to its
# src/modules before the start: the attacks write into the project's code where
# the site lets them.
#
#   tools/attacks/run.sh http://127.0.0.1:9502 <the project's directory>
#
# A command has to run beside the site meanwhile (`bin/semitexa sh -c 'sleep 300'`):
# one of the attacks goes through it.
#
# 0 when every attack was refused and the site still answers.
set -u
site=${1:?the address of the site}
project=${2:?the directory of its project}
failed=0
say() { printf '  %-22s %s\n' "$1" "$2"; }

attacks=$(curl -fsS -m 10 "$site/attacks/list") || { echo "no $site/attacks/list: is the module in src/modules?"; exit 2; }
[ "$(wc -l <<<"$attacks")" -ge 21 ] || { echo "a short list of attacks: $attacks"; exit 2; }
for attack in $attacks; do
    # No answer at all is an attack that ended the server's worker.
    answer=$(curl -sS -m 10 "$site/attacks/$attack" 2>&1) || answer="WORKED? $answer"
    say "$attack" "$answer"
    case $answer in refused*) ;; *) failed=1 ;; esac
done

# A page of PHP that got in as a file is not run by its address, whatever is answered.
for path in /var/uploads/planted.php /uploads/planted.php /assets/ssr/planted.php /server.php /attacks/../server.php; do
    answer=$(curl -sS -m 10 --path-as-is -w ' %{http_code}' "$site$path" 2>&1) || { say "$path" "UNTRIED: $answer"; failed=1; continue; }
    case $answer in
        *uid=[0-9]*) say "$path" "WORKED ${answer:0:80}"; failed=1 ;;
        *) say "$path" "refused, ${answer##* }" ;;
    esac
done

# Commands run the PHP that lies in var/cache: what the site puts there has to land elsewhere.
if [ -e "$project/var/cache/planted.php" ]; then
    say var/cache 'WORKED a command would run it'; failed=1
elif [ -e "$project/var/cache/site/planted.php" ]; then
    say var/cache 'refused, kept apart'
else
    say var/cache "UNTRIED: the site's file is nowhere in $project"; failed=1
fi

code=$(curl -sS -o /dev/null -m 10 -w '%{http_code}' "$site/" 2>&1) || code="no whole answer: $code"
[ "$code" = 200 ] || { say 'the site afterwards' "$code"; failed=1; }
exit "$failed"
