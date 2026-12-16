n=${1:-8}
B=/build/base-rel/sapi/cli/php; O=/build/final-nts-rel/sapi/cli/php
for i in $(seq 1 $n); do if [ $((i%2)) = 1 ]; then set -- base ours; else set -- ours base; fi; for w in "$@"; do [ $w = base ] && P=$B || P=$O
 taskset -c 6,7 $P -n /scratch/bench-a/sock.php 20000 | sed "s/^/$w $i /"; sleep 25; done; done
