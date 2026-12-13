rm -f /tmp/fr.out
for i in 1 2 3; do sh /scratch/bench-a/cmp.sh franken 128 1 "bench?ms=20" 2>&1 | grep -E "RESULT|EXTRA" | tr "\n" " " | sed "s/^/franken128 r$i /" >> /tmp/fr.out; echo >> /tmp/fr.out; done
for i in 1 2 3; do sh /scratch/bench-a/cmp.sh franken-async 4 32 "bench?ms=20" 2>&1 | grep -E "RESULT|EXTRA" | tr "\n" " " | sed "s/^/frankenasync4x32 r$i /" >> /tmp/fr.out; echo >> /tmp/fr.out; done
echo DONE >> /tmp/fr.out
