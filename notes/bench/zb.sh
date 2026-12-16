# usage: zb.sh <script> <runs>: alternating base/ours (order flipped every iteration), pinned to core 6, nice -5
f=$1; n=${2:-10}
B=/build/base-rel/sapi/cli/php; O=/build/final-nts-rel/sapi/cli/php
for i in $(seq 1 $n); do
  if [ $((i%2)) = 1 ]; then set -- base ours; else set -- ours base; fi
  for w in "$@"; do
    [ $w = base ] && P=$B || P=$O
    t=$(taskset -c 6 $P -n /build/base-rel/Zend/$f 2>&1 | awk '/Total/{print $2}')
    echo "$w $i $t"
  done
done
