# Task A4: 2000 x php -n -r '' per build, 5 alternating blocks
for r in 1 2 3 4 5; do
  if [ $((r%2)) = 1 ]; then set -- base ours; else set -- ours base; fi
  for w in "$@"; do
    [ $w = base ] && P=/build/base-rel/sapi/cli/php || P=/build/final-nts-rel/sapi/cli/php
    s=$(date +%s.%N); i=0; while [ $i -lt 2000 ]; do taskset -c 6 $P -n -r '' ; i=$((i+1)); done; e=$(date +%s.%N)
    echo "$w $r $(awk -v s=$s -v e=$e "BEGIN{printf \"%.4f\", (e-s)/2000*1000}")"
  done
done
