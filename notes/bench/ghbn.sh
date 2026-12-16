n=${1:-24}
B=/build/base-rel/sapi/cli/php; O=/build/ghbn-rel/sapi/cli/php; F=/build/final-nts-rel/sapi/cli/php
for i in $(seq 1 $n); do for w in base ours old; do case $w in base) P=$B;; ours) P=$O;; old) P=$F;; esac
 [ $((i%2)) = 0 ] && true
 v=$(taskset -c 6,7 $P -n -r '$t=hrtime(true); for($i=0;$i<1000000;$i++) gethostbyname("127.0.0.1"); echo round((hrtime(true)-$t)/1e9,4);')
 echo "$w $i $v"; done; done
