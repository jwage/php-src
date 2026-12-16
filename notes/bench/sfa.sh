# Task A3: classic mode, 14 static children, base vs ours, 5 alternating rounds
out=/tmp/sfa.txt; rm -f $out
for r in 1 2 3 4 5; do
  if [ $((r%2)) = 1 ]; then set -- base ours; else set -- ours base; fi
  for w in "$@"; do
    [ $w = base ] && B=/build/base-rel/sapi/fpm/php-fpm || B=/build/final-nts-rel/sapi/fpm/php-fpm
    echo "$w r$r $(FPMBIN=$B sh /scratch/bench-a/cmp.sh classic 14 1 'bench?ms=20' 2>&1 | grep -E 'RESULT|probe')" >> $out
  done
done
echo DONE >> $out
