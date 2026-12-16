# Task B: worker.threads on /build/final-zts-rel. rows: label|mode|children|fibers|threads
out=/tmp/thr.txt; rm -f $out
export FPMBIN=/build/final-zts-rel/sapi/fpm/php-fpm WORKER=/tmp/sf/app/worker-thr.php
rows="classic16|classic|16|1|1
worker16|worker|16|1|1
classic64|classic|64|1|1
worker64|worker|64|1|1
classic128|classic|128|1|1
worker128|worker|128|1|1
async4x1x32|fpm-threads|4|32|1
thr4x4x1|fpm-threads|4|1|4
thr4x4x8|fpm-threads|4|8|4
thr2x8x8|fpm-threads|2|8|8
thr1x16x8|fpm-threads|1|8|16
thr1x64x8|fpm-threads|1|8|64
thr1x128x1|fpm-threads|1|1|128"
for r in 1 2 3; do
  echo "$rows" | while IFS='|' read lab mode n k t; do
    res=$(THREADS=$t sh /scratch/bench-a/cmp.sh $mode $n $k 'bench?ms=20' 2>&1 | grep -E 'RESULT|EXTRA|probe' | tr '\n' ' ')
    echo "$lab r$r $res" >> $out
  done
done
echo DONE >> $out
